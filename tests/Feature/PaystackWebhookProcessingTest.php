<?php

namespace Tests\Feature;

use App\Contracts\Collections\CollectionAccountProvider;
use App\Contracts\Payments\PaymentGateway;
use App\Jobs\ProcessPaystackWebhookEvent;
use App\Models\CollectionAccount;
use App\Models\ProviderWebhookEvent;
use App\Models\SalaryPayment;
use App\Models\User;
use App\Services\Ledger\LedgerPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class PaystackWebhookProcessingTest extends TestCase
{
    use RefreshDatabase;

    public function test_identity_webhook_confirms_identity_and_queues_dva_assignment_separately(): void
    {
        $account = $this->pendingAccount();
        $account->update(['identity_validation_status' => 'submitted', 'status' => 'pending_identity_validation']);
        $event = $this->event('customeridentification.success', [
            'customer_id' => 12345,
            'customer_code' => 'CUS_test123',
        ]);

        $gateway = Mockery::mock(PaymentGateway::class);
        $collections = Mockery::mock(CollectionAccountProvider::class);
        $collections->shouldNotReceive('fetchCustomer');
        $collections->shouldNotReceive('assignDedicatedAccount');

        (new ProcessPaystackWebhookEvent($event->id))->handle($gateway, app(LedgerPostingService::class), $collections);

        $account->refresh();
        $this->assertSame('verified', $account->identity_validation_status);
        $this->assertSame('webhook', $account->identity_confirmation_source);
        $this->assertNotNull($account->identity_confirmed_at);
        $this->assertSame('pending_assignment', $account->status);
        $this->assertNull($account->account_number);
        $this->assertDatabaseHas('outbox_messages', [
            'deduplication_key' => 'paystack-dva-assign:'.$account->id,
            'message_type' => 'paystack_dva.assign',
        ]);
        $this->assertSame('processed', $event->fresh()->processing_status);
    }

    public function test_identity_failure_marks_the_collection_account_failed(): void
    {
        $account = $this->pendingAccount();
        $event = $this->event('customeridentification.failed', [
            'customer_id' => 12345,
            'customer_code' => 'CUS_test123',
        ]);

        $gateway = Mockery::mock(PaymentGateway::class);
        $collections = Mockery::mock(CollectionAccountProvider::class);
        $collections->shouldNotReceive('assignDedicatedAccount');

        (new ProcessPaystackWebhookEvent($event->id))->handle($gateway, app(LedgerPostingService::class), $collections);

        $this->assertSame('failed', $account->fresh()->status);
        $this->assertSame('failed', $account->fresh()->identity_validation_status);
        $this->assertSame('processed', $event->fresh()->processing_status);
    }

    public function test_dva_assignment_success_activates_and_persists_the_encrypted_collection_account(): void
    {
        $account = $this->pendingAccount();
        $account->update([
            'identity_validation_status' => 'verified',
            'identity_confirmation_source' => 'webhook',
            'identity_confirmed_at' => now(),
            'status' => 'assignment_in_progress',
        ]);

        $event = $this->event('dedicatedaccount.assign.success', [
            'customer' => ['id' => 12345, 'customer_code' => 'CUS_test123'],
            'dedicated_account' => [
                'id' => 987,
                'account_name' => 'PaySplit Test User',
                'account_number' => '9930000737',
                'currency' => 'NGN',
                'assigned' => true,
                'active' => true,
                'bank' => ['name' => 'Test Bank', 'slug' => 'test-bank'],
                'assignment' => ['assigned_at' => now()->toIso8601String()],
            ],
        ]);

        $gateway = Mockery::mock(PaymentGateway::class);
        $gateway->shouldNotReceive('verifyTransaction');
        $collections = Mockery::mock(CollectionAccountProvider::class);
        $collections->shouldReceive('fetchCustomer')->once()->with('CUS_test123')->andReturn([
            'status' => true,
            'data' => [
                'id' => 12345,
                'customer_code' => 'CUS_test123',
                'domain' => 'test',
                'identified' => true,
                'dedicated_account' => [
                    'id' => 987,
                    'account_name' => 'PaySplit Test User',
                    'account_number' => '9930000737',
                    'currency' => 'NGN',
                    'assigned' => true,
                    'active' => true,
                    'bank' => ['name' => 'Test Bank', 'slug' => 'test-bank'],
                ],
            ],
        ]);

        (new ProcessPaystackWebhookEvent($event->id))->handle($gateway, app(LedgerPostingService::class), $collections);

        $account->refresh();
        $this->assertSame('active', $account->status);
        $this->assertNotNull($account->dva_verified_at);
        $this->assertSame('9930000737', $account->account_number);
        $this->assertSame(hash_hmac('sha256', '9930000737', (string) config('app.key')), $account->account_number_hash);
        $this->assertSame('processed', $event->fresh()->processing_status);
    }

    public function test_dva_assignment_failure_marks_the_local_account_failed(): void
    {
        $account = $this->pendingAccount();
        $event = $this->event('dedicatedaccount.assign.failed', [
            'customer_id' => 12345,
            'customer_code' => 'CUS_test123',
            'reason' => 'Provider could not assign the test account.',
        ]);

        $gateway = Mockery::mock(PaymentGateway::class);
        $gateway->shouldNotReceive('verifyTransaction');

        (new ProcessPaystackWebhookEvent($event->id))->handle($gateway, app(LedgerPostingService::class), app(CollectionAccountProvider::class));

        $this->assertSame('failed', $account->fresh()->status);
        $this->assertSame('processed', $event->fresh()->processing_status);
    }

    public function test_verified_dva_charge_creates_one_salary_payment_and_is_idempotent(): void
    {
        $account = $this->activeAccount();
        $event = $this->event('charge.success', $this->chargePayload());

        $gateway = Mockery::mock(PaymentGateway::class);
        $gateway->shouldReceive('verifyTransaction')->once()->with('ps-dva-100')
            ->andReturn($this->verifiedTransaction());

        $job = new ProcessPaystackWebhookEvent($event->id);
        $job->handle($gateway, app(LedgerPostingService::class), app(CollectionAccountProvider::class));
        $job->handle($gateway, app(LedgerPostingService::class), app(CollectionAccountProvider::class));

        $payment = SalaryPayment::query()->sole();

        $this->assertSame($account->user_id, $payment->user_id);
        $this->assertSame($account->id, $payment->collection_account_id);
        $this->assertSame('100000', (string) $payment->amount_minor_units);
        $this->assertSame('NGN', $payment->currency);
        $this->assertSame('confirmed', $payment->status);
        $this->assertSame('processed', $event->fresh()->processing_status);
    }

    public function test_amount_or_currency_mismatch_never_creates_a_salary_payment(): void
    {
        $this->activeAccount();
        $event = $this->event('charge.success', $this->chargePayload());

        $gateway = Mockery::mock(PaymentGateway::class);
        $gateway->shouldReceive('verifyTransaction')->once()->with('ps-dva-100')
            ->andReturn([
                'status' => true,
                'data' => [
                    'id' => 7001,
                    'reference' => 'ps-dva-100',
                    'amount' => 99000,
                    'currency' => 'NGN',
                    'status' => 'success',
                    'customer' => ['id' => 12345],
                ],
            ]);

        (new ProcessPaystackWebhookEvent($event->id))->handle($gateway, app(LedgerPostingService::class), app(CollectionAccountProvider::class));

        $this->assertDatabaseCount('salary_payments', 0);
        $this->assertSame('rejected', $event->fresh()->processing_status);
    }

    public function test_charge_for_an_unknown_collection_account_is_retained_as_unmatched(): void
    {
        $event = $this->event('charge.success', $this->chargePayload());

        $gateway = Mockery::mock(PaymentGateway::class);
        $gateway->shouldNotReceive('verifyTransaction');

        (new ProcessPaystackWebhookEvent($event->id))->handle($gateway, app(LedgerPostingService::class), app(CollectionAccountProvider::class));

        $this->assertDatabaseCount('salary_payments', 0);
        $this->assertSame('unmatched', $event->fresh()->processing_status);
    }

    private function pendingAccount(): CollectionAccount
    {
        return CollectionAccount::query()->create([
            'user_id' => User::factory()->create()->id,
            'provider' => 'paystack',
            'provider_customer_id' => 12345,
            'provider_customer_code' => 'CUS_test123',
            'currency' => 'NGN',
            'status' => 'pending',
        ]);
    }

    private function activeAccount(): CollectionAccount
    {
        $account = $this->pendingAccount();
        $account->update([
            'provider_dedicated_account_id' => '987',
            'account_number' => '9930000737',
            'account_name' => 'PaySplit Test User',
            'bank_name' => 'Test Bank',
            'bank_slug' => 'test-bank',
            'status' => 'active',
            'assigned_at' => now(),
        ]);

        return $account->fresh();
    }

    private function event(string $type, array $payload): ProviderWebhookEvent
    {
        return ProviderWebhookEvent::query()->create([
            'provider' => 'paystack',
            'event_key' => hash('sha256', $type.json_encode($payload)),
            'event_type' => $type,
            'resource_reference' => $payload['reference'] ?? null,
            'resource_id' => isset($payload['id']) ? (string) $payload['id'] : null,
            'payload_hash' => hash('sha256', json_encode($payload)),
            'payload' => $payload,
            'processing_status' => 'received',
            'received_at' => now(),
        ]);
    }

    private function chargePayload(): array
    {
        return [
            'id' => 7001,
            'reference' => 'ps-dva-100',
            'amount' => 100000,
            'currency' => 'NGN',
            'customer' => ['id' => 12345, 'customer_code' => 'CUS_test123'],
            'authorization' => [
                'channel' => 'dedicated_nuban',
                'receiver_bank_account_number' => '9930000737',
            ],
        ];
    }

    private function verifiedTransaction(): array
    {
        return [
            'status' => true,
            'data' => [
                'id' => 7001,
                'reference' => 'ps-dva-100',
                'amount' => 100000,
                'currency' => 'NGN',
                'status' => 'success',
                'paid_at' => now()->toIso8601String(),
                'customer' => ['id' => 12345],
            ],
        ];
    }
}
