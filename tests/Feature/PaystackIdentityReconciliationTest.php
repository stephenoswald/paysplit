<?php

namespace Tests\Feature;

use App\Contracts\Collections\CollectionAccountProvider;
use App\Jobs\AssignPaystackDedicatedAccount;
use App\Models\CollectionAccount;
use App\Models\OutboxMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class PaystackIdentityReconciliationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.paystack.secret_key' => 'sk_test_reconciliation']);
    }

    public function test_fetch_customer_fallback_records_verified_source_and_queues_assignment(): void
    {
        Queue::fake();
        $account = $this->account();
        $provider = Mockery::mock(CollectionAccountProvider::class);
        $provider->shouldReceive('fetchCustomer')->once()->with('CUS_localtest')->andReturn([
            'status' => true,
            'data' => ['id' => 123, 'customer_code' => 'CUS_localtest', 'domain' => 'test', 'identified' => true],
        ]);

        $this->app->instance(CollectionAccountProvider::class, $provider);

        $this->artisan('paystack:customer:reconcile-identity', ['collectionAccountId' => $account->id])
            ->assertExitCode(0);

        $account->refresh();
        $this->assertSame('verified', $account->identity_validation_status);
        $this->assertSame('customer_fetch', $account->identity_confirmation_source);
        $this->assertNotNull($account->identity_confirmed_at);
        $this->assertNotNull($account->last_reconciled_at);
        $this->assertSame('pending_assignment', $account->status);
        $this->assertNull($account->account_number);
        $assignment = OutboxMessage::query()->where('message_type', 'paystack_dva.assign')->first();
        $this->assertNotNull($assignment);
        $this->assertSame((string) $account->id, (string) $assignment->payload['collection_account_id']);
    }

    public function test_fetch_customer_without_identified_true_does_not_confirm_identity(): void
    {
        $account = $this->account();
        $provider = Mockery::mock(CollectionAccountProvider::class);
        $provider->shouldReceive('fetchCustomer')->once()->andReturn([
            'status' => true,
            'data' => ['id' => 123, 'customer_code' => 'CUS_localtest', 'domain' => 'test', 'identified' => false],
        ]);
        $this->app->instance(CollectionAccountProvider::class, $provider);

        $this->artisan('paystack:customer:reconcile-identity', ['collectionAccountId' => $account->id])
            ->assertExitCode(0);

        $account->refresh();
        $this->assertSame('submitted', $account->identity_validation_status);
        $this->assertNull($account->identity_confirmation_source);
        $this->assertNull($account->identity_confirmed_at);
        $this->assertSame('pending_identity_validation', $account->status);
        $this->assertNotNull($account->last_reconciled_at);
    }

    public function test_assignment_reuses_provider_dva_and_is_idempotent(): void
    {
        $account = $this->account();
        $account->update(['identity_validation_status' => 'verified', 'status' => 'pending_assignment']);
        $provider = Mockery::mock(CollectionAccountProvider::class);
        $provider->shouldReceive('fetchCustomer')->once()->with('CUS_localtest')->andReturn($this->identifiedCustomer($this->dva()));
        $provider->shouldNotReceive('assignDedicatedAccount');

        $job = new AssignPaystackDedicatedAccount($account->id);
        $job->handle($provider);
        $job->handle($provider);

        $account->refresh();
        $this->assertSame('active', $account->status);
        $this->assertSame('9930000737', $account->account_number);
        $this->assertNotNull($account->dva_verified_at);
        $this->assertNull($account->assignment_started_at);
    }

    public function test_assignment_posts_once_then_requires_fetch_customer_confirmation(): void
    {
        $account = $this->account();
        $account->update(['identity_validation_status' => 'verified', 'status' => 'pending_assignment']);
        $provider = Mockery::mock(CollectionAccountProvider::class);
        $provider->shouldReceive('fetchCustomer')->twice()->with('CUS_localtest')->andReturn(
            $this->identifiedCustomer(null),
            $this->identifiedCustomer($this->dva()),
        );
        $provider->shouldReceive('assignDedicatedAccount')->once()->with('CUS_localtest', 'test-bank')
            ->andReturn(['status' => true, 'data' => $this->dva()]);

        (new AssignPaystackDedicatedAccount($account->id))->handle($provider);

        $this->assertSame('active', $account->fresh()->status);
        $this->assertSame('9930000737', $account->fresh()->account_number);
    }

    public function test_recent_assignment_claim_prevents_a_second_concurrent_attempt(): void
    {
        $account = $this->account();
        $account->update([
            'identity_validation_status' => 'verified',
            'status' => 'assignment_in_progress',
            'assignment_started_at' => now(),
        ]);
        $provider = Mockery::mock(CollectionAccountProvider::class);
        $provider->shouldNotReceive('fetchCustomer');
        $provider->shouldNotReceive('assignDedicatedAccount');

        (new AssignPaystackDedicatedAccount($account->id))->handle($provider);

        $this->assertSame('assignment_in_progress', $account->fresh()->status);
    }

    public function test_paystack_business_eligibility_403_marks_assignment_failed_without_activation(): void
    {
        $account = $this->account();
        $account->update(['identity_validation_status' => 'verified', 'status' => 'pending_assignment']);
        config([
            'services.paystack.base_url' => 'https://api.paystack.co',
            'services.paystack.secret_key' => 'sk_test_reconciliation',
        ]);
        Http::fake([
            'api.paystack.co/customer/CUS_localtest' => Http::response([
                'status' => true,
                'data' => [
                    'customer_code' => 'CUS_localtest',
                    'domain' => 'test',
                    'identified' => true,
                    'dedicated_account' => null,
                ],
            ]),
            'api.paystack.co/dedicated_account' => Http::response([
                'status' => false,
                'message' => 'Dedicated NUBAN is not available for your business',
            ], 403),
        ]);

        (new AssignPaystackDedicatedAccount($account->id))->handle(app(CollectionAccountProvider::class));

        $account->refresh();
        $this->assertSame('failed', $account->status);
        $this->assertNull($account->assignment_started_at);
        $this->assertNull($account->account_number);
    }

    public function test_assignment_stays_unactivated_without_provider_identity_confirmation(): void
    {
        $account = $this->account();
        $account->update(['identity_validation_status' => 'verified', 'status' => 'pending_assignment']);
        $provider = Mockery::mock(CollectionAccountProvider::class);
        $provider->shouldReceive('fetchCustomer')->once()->andReturn([
            'status' => true,
            'data' => ['customer_code' => 'CUS_localtest', 'domain' => 'test', 'identified' => false],
        ]);
        $provider->shouldNotReceive('assignDedicatedAccount');

        try {
            (new AssignPaystackDedicatedAccount($account->id))->handle($provider);
            $this->fail('An unconfirmed Paystack identity must block DVA assignment.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Paystack has not confirmed this customer identity.', $exception->getMessage());
        }

        $this->assertSame('assignment_in_progress', $account->fresh()->status);
        $this->assertNull($account->fresh()->account_number);
    }

    private function account(): CollectionAccount
    {
        return CollectionAccount::query()->create([
            'user_id' => User::factory()->create()->id,
            'provider' => 'paystack',
            'provider_customer_id' => 123,
            'provider_customer_code' => 'CUS_localtest',
            'currency' => 'NGN',
            'status' => 'pending_identity_validation',
            'identity_validation_status' => 'submitted',
        ]);
    }

    private function identifiedCustomer(?array $dva): array
    {
        return [
            'status' => true,
            'data' => [
                'id' => 123,
                'customer_code' => 'CUS_localtest',
                'domain' => 'test',
                'identified' => true,
                'dedicated_account' => $dva,
            ],
        ];
    }

    private function dva(): array
    {
        return [
            'id' => 987,
            'account_number' => '9930000737',
            'account_name' => 'TEST CUSTOMER',
            'currency' => 'NGN',
            'assigned' => true,
            'active' => true,
            'bank' => ['name' => 'Test Bank', 'slug' => 'test-bank'],
        ];
    }
}
