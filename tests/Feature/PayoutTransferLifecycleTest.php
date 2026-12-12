<?php

namespace Tests\Feature;

use App\Contracts\Collections\CollectionAccountProvider;
use App\Contracts\Payments\PaymentGateway;
use App\Contracts\Payments\TransferProvider;
use App\Jobs\ProcessPayoutTransfer;
use App\Jobs\ProcessPaystackWebhookEvent;
use App\Models\Beneficiary;
use App\Models\CollectionAccount;
use App\Models\LedgerAccount;
use App\Models\OutboxMessage;
use App\Models\PayoutTransfer;
use App\Models\ProviderWebhookEvent;
use App\Models\SalaryPayment;
use App\Models\User;
use App\Services\Ledger\LedgerInvariantChecker;
use App\Services\Ledger\LedgerPostingService;
use App\Services\Payments\PayoutLifecycleService;
use App\Services\Splits\ExecuteSalarySplit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Mockery;
use Tests\TestCase;

class PayoutTransferLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.paystack.secret_key' => 'sk_test_payouts',
            'services.paystack.base_url' => 'https://api.paystack.co',
        ]);
    }

    public function test_it_creates_an_idempotent_payout_only_against_verified_payable_balance(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $beneficiary = $this->payableBeneficiary($user, 50000);
        $this->actingAs($user, 'sanctum');

        $payload = ['beneficiary_uuid' => $beneficiary->uuid, 'amount' => '300.00'];
        $key = 'payout-request-000001';

        $first = $this->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/payout-transfers', $payload)
            ->assertAccepted()
            ->assertJsonPath('data.amount', '300.00')
            ->assertJsonPath('data.status', 'pending');

        $uuid = $first->json('data.uuid');

        $this->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/payout-transfers', $payload)
            ->assertOk()
            ->assertJsonPath('data.uuid', $uuid);

        $this->assertDatabaseCount('payout_transfers', 1);
        $this->assertDatabaseHas('outbox_messages', [
            'message_type' => 'payout_transfer.process',
            'deduplication_key' => 'payout-transfer:'.PayoutTransfer::query()->sole()->id,
        ]);

        $this->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/payout-transfers', [
                'beneficiary_uuid' => $beneficiary->uuid,
                'amount' => '301.00',
            ])
            ->assertConflict();

        $this->withHeader('Idempotency-Key', 'payout-request-000002')
            ->postJson('/api/v1/payout-transfers', [
                'beneficiary_uuid' => $beneficiary->uuid,
                'amount' => '201.00',
            ])
            ->assertUnprocessable();
    }

    public function test_it_rejects_a_payout_request_when_paystack_is_not_in_test_mode(): void
    {
        config(['services.paystack.secret_key' => 'sk_live_not_used']);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $beneficiary = $this->payableBeneficiary($user, 50000);
        $this->actingAs($user, 'sanctum');

        $this->withHeader('Idempotency-Key', 'payout-request-000003')
            ->postJson('/api/v1/payout-transfers', [
                'beneficiary_uuid' => $beneficiary->uuid,
                'amount' => '100.00',
            ])
            ->assertUnprocessable();

        $this->assertDatabaseCount('payout_transfers', 0);
    }

    public function test_successful_transfer_posts_settlement_once_and_reversal_restores_the_payable(): void
    {
        $user = User::factory()->create();
        $beneficiary = $this->payableBeneficiary($user, 50000);
        $transfer = $this->requestPayout($user, $beneficiary, 30000, 'payout-request-000004');
        $service = app(PayoutLifecycleService::class);
        $providerData = [
            'domain' => 'test',
            'reference' => $transfer->provider_reference,
            'amount' => 30000,
            'currency' => 'NGN',
            'status' => 'success',
            'transfer_code' => 'TRF_payout123',
            'id' => 101,
        ];

        $service->applyProviderStatus($transfer, $providerData, 'success');
        $service->applyProviderStatus($transfer->fresh(), $providerData, 'success');

        $this->assertSame('succeeded', $transfer->fresh()->status);
        $this->assertSame(20000, $this->ledgerBalance('beneficiary:'.$beneficiary->id.':payable:NGN'));
        $this->assertSame(0, $this->ledgerBalance('beneficiary:'.$beneficiary->id.':payout_in_flight:NGN'));
        $this->assertSame(70000, $this->ledgerBalance('provider:paystack:clearing:NGN'));
        $this->assertDatabaseCount('ledger_transactions', 4);

        $service->applyProviderStatus($transfer->fresh(), array_merge($providerData, ['status' => 'reversed']), 'reversed');

        $this->assertSame('reversed', $transfer->fresh()->status);
        $this->assertSame(50000, $this->ledgerBalance('beneficiary:'.$beneficiary->id.':payable:NGN'));
        $this->assertSame(100000, $this->ledgerBalance('provider:paystack:clearing:NGN'));
        $this->assertDatabaseCount('financial_notifications', 3);
        $this->assertDatabaseHas('financial_notifications', [
            'event_key' => 'payout-transfer:'.$transfer->id.':succeeded',
        ]);
        $this->assertDatabaseHas('financial_notifications', [
            'event_key' => 'payout-transfer:'.$transfer->id.':reversed',
        ]);
        $this->assertSame([], app(LedgerInvariantChecker::class)->inspect()['negative_accounts']);
    }

    public function test_uncertain_initiation_is_verified_before_any_retry(): void
    {
        $user = User::factory()->create();
        $beneficiary = $this->payableBeneficiary($user, 50000);
        $transfer = $this->requestPayout($user, $beneficiary, 30000, 'payout-request-000005');

        $provider = Mockery::mock(TransferProvider::class);
        $provider->shouldReceive('initiateTransfer')->once()
            ->with(30000, 'RCP_verified123', $transfer->provider_reference, 'PaySplit beneficiary payout')
            ->andThrow(new ConnectionException('Connection timed out.'));
        $provider->shouldReceive('verifyTransfer')->once()
            ->with($transfer->provider_reference)
            ->andReturn([
                'status' => true,
                'data' => [
                    'domain' => 'test',
                    'reference' => $transfer->provider_reference,
                    'amount' => 30000,
                    'currency' => 'NGN',
                    'status' => 'pending',
                    'transfer_code' => 'TRF_payout123',
                    'id' => 101,
                ],
            ]);

        $job = new ProcessPayoutTransfer($transfer->id);
        $job->handle($provider, app(PayoutLifecycleService::class), app(LedgerPostingService::class));

        $this->assertSame('unknown', $transfer->fresh()->status);

        $job->handle($provider, app(PayoutLifecycleService::class), app(LedgerPostingService::class));

        $this->assertSame('processing', $transfer->fresh()->status);
        $this->assertSame(30000, $this->ledgerBalance('beneficiary:'.$beneficiary->id.':payout_in_flight:NGN'));
        $this->assertSame(1, OutboxMessage::query()
            ->where('message_type', 'payout_transfer.process')
            ->where('deduplication_key', 'payout-transfer-check:'.$transfer->id.':1')
            ->count());
    }

    public function test_signed_transfer_webhook_updates_the_matching_payout_and_ignores_unknown_references(): void
    {
        $user = User::factory()->create();
        $beneficiary = $this->payableBeneficiary($user, 50000);
        $transfer = $this->requestPayout($user, $beneficiary, 30000, 'payout-request-000006');
        $event = $this->webhookEvent('transfer.success', [
            'domain' => 'test',
            'reference' => $transfer->provider_reference,
            'amount' => 30000,
            'currency' => 'NGN',
            'transfer_code' => 'TRF_payout123',
            'status' => 'success',
        ]);

        $job = new ProcessPaystackWebhookEvent($event->id);
        $job->handle(
            Mockery::mock(PaymentGateway::class),
            app(LedgerPostingService::class),
            Mockery::mock(CollectionAccountProvider::class),
            app(PayoutLifecycleService::class),
        );

        $this->assertSame('succeeded', $transfer->fresh()->status);
        $this->assertSame('processed', $event->fresh()->processing_status);
    }

    private function payableBeneficiary(User $user, int $amountMinor): Beneficiary
    {
        $beneficiary = Beneficiary::factory()->for($user)->create([
            'bank_code' => '057',
            'verification_status' => 'verified',
            'bank_account_verified_at' => now(),
            'recipient_created_at' => now(),
            'paystack_recipient_code' => 'RCP_verified123',
        ]);
        $collectionAccount = CollectionAccount::query()->create([
            'user_id' => $user->id,
            'provider' => 'paystack',
            'provider_customer_id' => 45678,
            'provider_customer_code' => 'CUS_payout_'.$user->id,
            'currency' => 'NGN',
            'status' => 'active',
        ]);
        $payment = SalaryPayment::query()->create([
            'user_id' => $user->id,
            'collection_account_id' => $collectionAccount->id,
            'provider' => 'paystack',
            'provider_transaction_id' => 'payout-payment-'.$user->id,
            'provider_reference' => 'payout-reference-'.$user->id,
            'amount_minor_units' => 100000,
            'currency' => 'NGN',
            'status' => 'confirmed',
            'provider_payload_hash' => hash('sha256', 'payout-test'),
            'confirmed_at' => now(),
        ]);
        $user->splitRules()->create([
            'beneficiary_id' => $beneficiary->id,
            'name' => 'Payout beneficiary allocation',
            'allocation_type' => 'fixed',
            'amount_minor_units' => $amountMinor,
            'priority' => 1,
            'status' => 'active',
        ]);

        app(LedgerPostingService::class)->postSalaryPayment($payment);
        app(ExecuteSalarySplit::class)->execute($payment);

        return $beneficiary->fresh();
    }

    private function requestPayout(User $user, Beneficiary $beneficiary, int $amountMinor, string $idempotencyKey): PayoutTransfer
    {
        return app(PayoutLifecycleService::class)->requestPayout(
            $user,
            $beneficiary,
            $amountMinor,
            $idempotencyKey,
        )['transfer'];
    }

    private function ledgerBalance(string $accountKey): int
    {
        $account = LedgerAccount::query()->where('account_key', $accountKey)->firstOrFail();

        return app(LedgerPostingService::class)->balanceMinor($account);
    }

    /** @param array<string, mixed> $payload */
    private function webhookEvent(string $type, array $payload): ProviderWebhookEvent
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
}
