<?php

namespace Tests\Feature;

use App\Models\Beneficiary;
use App\Models\SplitRule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BeneficiaryManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_beneficiary_account_number_is_encrypted_and_only_last_four_are_returned(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/beneficiaries', [
            'name' => 'Rent recipient',
            'category' => 'rent',
            'bank_name' => 'Example Bank',
            'bank_code' => '001',
            'account_number' => '1234567890',
            'account_name' => 'Test Recipient',
            'narration' => 'Monthly rent',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.account_number', '••••7890')
            ->assertJsonMissing(['account_number' => '1234567890']);

        $beneficiary = Beneficiary::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertDatabaseMissing('beneficiaries', [
            'id' => $beneficiary->id,
            'account_number' => '1234567890',
        ]);
        $this->assertSame('1234567890', $beneficiary->account_number);
        $this->assertSame('••••7890', $beneficiary->masked_account_number);
        $this->assertSame('not_verified', $beneficiary->verification_status);
    }

    public function test_user_cannot_view_another_users_beneficiary(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $beneficiary = Beneficiary::factory()->for($owner)->create();

        $this->actingAs($otherUser, 'sanctum')
            ->getJson('/api/v1/beneficiaries/'.$beneficiary->uuid)
            ->assertNotFound();
    }

    public function test_archiving_beneficiary_pauses_its_split_rule(): void
    {
        $user = User::factory()->create();
        $beneficiary = Beneficiary::factory()->for($user)->create();
        $rule = SplitRule::factory()->forBeneficiary($beneficiary)->create();

        $this->actingAs($user, 'sanctum')
            ->deleteJson('/api/v1/beneficiaries/'.$beneficiary->uuid)
            ->assertOk();

        $this->assertSoftDeleted('beneficiaries', ['id' => $beneficiary->id]);
        $this->assertDatabaseHas('split_rules', [
            'id' => $rule->id,
            'status' => 'paused',
        ]);
    }

    public function test_beneficiary_rejects_invalid_account_number(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/beneficiaries', [
                'name' => 'Invalid recipient',
                'category' => 'other',
                'bank_name' => 'Example Bank',
                'account_number' => '123-456',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('account_number');

        $this->assertDatabaseCount('beneficiaries', 0);
    }
}
