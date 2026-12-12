<?php

namespace Tests\Feature;

use App\Models\Beneficiary;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BeneficiaryResolutionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.paystack.secret_key' => 'sk_test_beneficiaries',
            'services.paystack.base_url' => 'https://api.paystack.co',
        ]);
    }

    public function test_it_verifies_bank_details_before_creating_a_test_recipient(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'api.paystack.co/bank/resolve*' => Http::response([
                'status' => true,
                'data' => ['account_number' => '1000000001', 'account_name' => 'Verified Test Recipient'],
            ]),
            'api.paystack.co/transferrecipient' => Http::response([
                'status' => true,
                'data' => [
                    'recipient_code' => 'RCP_verified123',
                    'domain' => 'test',
                    'details' => ['account_number' => '1000000001', 'bank_code' => '057'],
                ],
            ]),
        ]);

        $user = User::factory()->create(['email_verified_at' => now()]);
        $beneficiary = Beneficiary::factory()->for($user)->create([
            'bank_code' => '057',
            'account_number' => '1000000001',
            'account_number_last4' => '0001',
            'account_name' => null,
            'verification_status' => 'not_verified',
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/beneficiaries/'.$beneficiary->uuid.'/resolve')
            ->assertOk()
            ->assertJsonPath('data.account_number', '••••0001')
            ->assertJsonPath('data.account_name', 'Verified Test Recipient')
            ->assertJsonPath('data.verification_status', 'verified');

        $this->assertSame('RCP_verified123', $beneficiary->fresh()->paystack_recipient_code);
        $this->assertNotNull($beneficiary->fresh()->bank_account_verified_at);
        $this->assertNotNull($beneficiary->fresh()->recipient_created_at);

        Http::assertSentInOrder([
            fn ($request): bool => str_contains($request->url(), '/bank/resolve')
                && $request['account_number'] === '1000000001'
                && $request['bank_code'] === '057',
            fn ($request): bool => str_contains($request->url(), '/transferrecipient')
                && $request['account_number'] === '1000000001'
                && $request['bank_code'] === '057',
        ]);
    }

    public function test_it_does_not_send_an_unowned_or_invalid_beneficiary_to_paystack(): void
    {
        Http::preventStrayRequests();

        $owner = User::factory()->create(['email_verified_at' => now()]);
        $other = User::factory()->create(['email_verified_at' => now()]);
        $beneficiary = Beneficiary::factory()->for($owner)->create(['bank_code' => '057']);

        $this->actingAs($other, 'sanctum')
            ->postJson('/api/v1/beneficiaries/'.$beneficiary->uuid.'/resolve')
            ->assertNotFound();

        $invalid = Beneficiary::factory()->for($other)->create([
            'bank_code' => null,
            'account_number' => 'not-a-nuban',
        ]);

        $this->postJson('/api/v1/beneficiaries/'.$invalid->uuid.'/resolve')
            ->assertUnprocessable();
    }
}
