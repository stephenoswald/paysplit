<?php

namespace Tests\Feature;

use App\Models\CollectionOnboardingAttempt;
use App\Models\OutboxMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CollectionAccountOnboardingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.paystack.secret_key' => 'sk_test_onboarding',
            'services.paystack.base_url' => 'https://api.paystack.co',
        ]);
    }

    public function test_onboarding_uses_provider_fetch_as_recovery_and_only_confirms_identity_from_fetch(): void
    {
        $identified = false;
        Http::fake([
            'api.paystack.co/customer/CUS_onboarding123/identification' => Http::response([
                'status' => true,
                'message' => 'Customer identification submitted',
            ]),
            'api.paystack.co/customer' => Http::response([
                'status' => true,
                'data' => [
                    'id' => 901,
                    'customer_code' => 'CUS_onboarding123',
                    'email' => 'onboarding@example.test',
                    'domain' => 'test',
                    'identified' => false,
                ],
            ]),
            'api.paystack.co/customer/*' => function (Request $request) use (&$identified) {
                $path = rawurldecode((string) parse_url($request->url(), PHP_URL_PATH));

                if (str_ends_with($path, '/onboarding@example.test')) {
                    return Http::response(['status' => false, 'message' => 'Customer not found'], 404);
                }

                return Http::response([
                    'status' => true,
                    'data' => [
                        'id' => 901,
                        'customer_code' => 'CUS_onboarding123',
                        'email' => 'onboarding@example.test',
                        'domain' => 'test',
                        'identified' => $identified,
                    ],
                ]);
            },
        ]);

        $user = User::factory()->create([
            'email' => 'onboarding@example.test',
            'email_verified_at' => now(),
        ]);
        $payload = $this->identityPayload();

        $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', 'onboarding-request-0001')
            ->postJson('/api/v1/collection-account/onboarding', $payload)
            ->assertAccepted()
            ->assertJsonPath('data.status', 'pending_identity_validation')
            ->assertJsonPath('data.collection_account_status', 'pending_identity_validation');

        $attempt = CollectionOnboardingAttempt::query()->sole();
        $account = $attempt->collectionAccount;
        $this->assertSame('submitted', $account->identity_validation_status);
        $this->assertNull($account->identity_confirmation_source);
        $this->assertDatabaseCount('outbox_messages', 0);

        $this->withHeader('Idempotency-Key', 'onboarding-request-0001')
            ->postJson('/api/v1/collection-account/onboarding', $payload)
            ->assertAccepted()
            ->assertJsonPath('data.status', 'pending_identity_validation');

        Http::assertSentCount(4);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/customer/CUS_onboarding123/identification'));

        $identified = true;
        $this->withHeader('Idempotency-Key', 'onboarding-request-0001')
            ->postJson('/api/v1/collection-account/onboarding', $payload)
            ->assertAccepted()
            ->assertJsonPath('data.status', 'pending_assignment')
            ->assertJsonPath('data.collection_account_status', 'pending_assignment');

        $this->assertSame('customer_fetch', $account->fresh()->identity_confirmation_source);
        $this->assertNotNull($account->fresh()->identity_confirmed_at);
        $this->assertDatabaseCount('outbox_messages', 1);
        $this->assertSame('paystack_dva.assign', OutboxMessage::query()->sole()->message_type);
        Http::assertSentCount(5);
    }

    public function test_customer_can_read_test_mode_identity_disclosure_before_consenting(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/collection-account/onboarding/notice')
            ->assertOk()
            ->assertJsonPath('data.mode', 'test')
            ->assertJsonPath('data.consent_required', true)
            ->assertJsonPath('data.version', 'test-identity-notice-v1')
            ->assertJsonPath('data.shared_fields.5', 'bvn');
    }

    public function test_unknown_customer_creation_is_reconciled_by_email_before_retrying_creation(): void
    {
        $emailLookups = 0;
        $customerCreates = 0;
        Http::fake(function (Request $request) use (&$emailLookups, &$customerCreates) {
            $path = rawurldecode((string) parse_url($request->url(), PHP_URL_PATH));

            if ($request->method() === 'GET' && str_ends_with($path, '/recovery@example.test')) {
                $emailLookups++;

                if ($emailLookups === 1) {
                    return Http::response(['status' => false, 'message' => 'Customer not found'], 404);
                }

                return Http::response([
                    'status' => true,
                    'data' => [
                        'id' => 902,
                        'customer_code' => 'CUS_recovered123',
                        'email' => 'recovery@example.test',
                        'domain' => 'test',
                        'identified' => false,
                    ],
                ]);
            }

            if ($request->method() === 'POST' && $path === '/customer') {
                $customerCreates++;

                throw new ConnectionException('Connection timed out.');
            }

            if ($request->method() === 'POST' && str_ends_with($path, '/identification')) {
                return Http::response(['status' => true, 'message' => 'Identification submitted']);
            }

            return Http::response(['status' => false, 'message' => 'Unexpected request'], 500);
        });

        $user = User::factory()->create([
            'email' => 'recovery@example.test',
            'email_verified_at' => now(),
        ]);
        $payload = $this->identityPayload();

        $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', 'onboarding-recovery-0001')
            ->postJson('/api/v1/collection-account/onboarding', $payload)
            ->assertAccepted()
            ->assertJsonPath('data.status', 'customer_creation_unknown')
            ->assertJsonPath('data.collection_account_uuid', null);

        $this->assertDatabaseCount('collection_accounts', 0);

        $this->withHeader('Idempotency-Key', 'onboarding-recovery-0001')
            ->postJson('/api/v1/collection-account/onboarding', $payload)
            ->assertAccepted()
            ->assertJsonPath('data.status', 'pending_identity_validation');

        $this->assertSame(1, $customerCreates);
        $this->assertSame(2, $emailLookups);
        $this->assertSame('CUS_recovered123', CollectionOnboardingAttempt::query()->sole()->provider_customer_code);
    }

    public function test_same_idempotency_key_cannot_be_reused_with_changed_identity_data(): void
    {
        Http::fake([
            'api.paystack.co/customer/*' => Http::response([
                'status' => true,
                'data' => [
                    'id' => 903,
                    'customer_code' => 'CUS_existing123',
                    'email' => 'existing@example.test',
                    'domain' => 'test',
                    'identified' => false,
                ],
            ]),
            'api.paystack.co/customer/CUS_existing123/identification' => Http::response([
                'status' => true,
                'message' => 'Customer identification submitted',
            ]),
        ]);

        $user = User::factory()->create([
            'email' => 'existing@example.test',
            'email_verified_at' => now(),
        ]);
        $payload = $this->identityPayload();

        $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', 'onboarding-idempotency-0001')
            ->postJson('/api/v1/collection-account/onboarding', $payload)
            ->assertAccepted();

        $payload['bvn'] = '33333333333';
        $this->withHeader('Idempotency-Key', 'onboarding-idempotency-0001')
            ->postJson('/api/v1/collection-account/onboarding', $payload)
            ->assertUnprocessable();

        Http::assertSentCount(2);
    }

    public function test_live_key_and_missing_consent_are_rejected_before_provider_calls(): void
    {
        config(['services.paystack.secret_key' => 'sk_live_never_used']);
        Http::fake();

        $user = User::factory()->create(['email_verified_at' => now()]);
        $payload = $this->identityPayload();
        unset($payload['consent']);

        $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', 'onboarding-live-check-0001')
            ->postJson('/api/v1/collection-account/onboarding', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['consent']);

        $payload['consent'] = true;
        $this->withHeader('Idempotency-Key', 'onboarding-live-check-0001')
            ->postJson('/api/v1/collection-account/onboarding', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['onboarding']);

        Http::assertNothingSent();
        $this->assertDatabaseCount('collection_onboarding_attempts', 0);
    }

    /** @return array<string, mixed> */
    private function identityPayload(): array
    {
        return [
            'first_name' => 'Test',
            'last_name' => 'Customer',
            'phone' => '+2348100000000',
            'account_number' => '0111111111',
            'bvn' => '22222222222',
            'bank_code' => '007',
            'consent' => true,
        ];
    }
}
