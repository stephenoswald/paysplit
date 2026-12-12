<?php

namespace Tests\Feature;

use App\Models\Beneficiary;
use App\Models\SplitRule;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SplitRuleManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_fixed_split_rule_stores_integer_minor_units_and_wallet_owner(): void
    {
        $user = User::factory()->create();
        $wallet = Wallet::factory()->for($user)->create();

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/split-rules', [
            'name' => 'Monthly savings',
            'wallet_uuid' => $wallet->uuid,
            'allocation_type' => 'fixed',
            'amount' => '123.45',
            'priority' => 2,
        ]);

        $response->assertCreated();
        $rule = SplitRule::query()->firstOrFail();
        $this->assertSame($user->id, $rule->user_id);
        $this->assertSame($wallet->id, $rule->wallet_id);
        $this->assertNull($rule->beneficiary_id);
        $this->assertSame(12345, $rule->amount_minor_units);
        $this->assertNull($rule->percentage_basis_points);
    }

    public function test_percentage_rule_is_stored_as_integer_basis_points(): void
    {
        $user = User::factory()->create();
        $beneficiary = Beneficiary::factory()->for($user)->create();

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/split-rules', [
            'name' => 'Family support',
            'beneficiary_uuid' => $beneficiary->uuid,
            'allocation_type' => 'percentage',
            'percentage' => '12.50',
            'priority' => 3,
        ]);

        $response->assertCreated();
        $rule = SplitRule::query()->firstOrFail();
        $this->assertSame(1250, $rule->percentage_basis_points);
        $this->assertNull($rule->amount_minor_units);
    }

    public function test_a_destination_cannot_have_more_than_one_split_rule(): void
    {
        $user = User::factory()->create();
        $wallet = Wallet::factory()->for($user)->create();
        SplitRule::factory()->forWallet($wallet)->create();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/split-rules', [
                'name' => 'Duplicate rule',
                'wallet_uuid' => $wallet->uuid,
                'allocation_type' => 'fixed',
                'amount' => '100.00',
                'priority' => 1,
            ])
            ->assertUnprocessable();

        $this->assertDatabaseCount('split_rules', 1);
    }

    public function test_split_rule_requires_exactly_one_destination(): void
    {
        $user = User::factory()->create();
        $wallet = Wallet::factory()->for($user)->create();
        $beneficiary = Beneficiary::factory()->for($user)->create();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/split-rules', [
                'name' => 'Ambiguous rule',
                'wallet_uuid' => $wallet->uuid,
                'beneficiary_uuid' => $beneficiary->uuid,
                'allocation_type' => 'fixed',
                'amount' => '100.00',
                'priority' => 1,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('wallet_uuid');

        $this->assertDatabaseCount('split_rules', 0);
    }

    public function test_user_cannot_create_rule_for_another_users_wallet(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $wallet = Wallet::factory()->for($owner)->create();

        $this->actingAs($otherUser, 'sanctum')
            ->postJson('/api/v1/split-rules', [
                'name' => 'Foreign rule',
                'wallet_uuid' => $wallet->uuid,
                'allocation_type' => 'fixed',
                'amount' => '100.00',
                'priority' => 1,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('wallet_uuid');

        $this->assertDatabaseCount('split_rules', 0);
    }

    public function test_user_cannot_edit_another_users_split_rule(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $wallet = Wallet::factory()->for($owner)->create();
        $rule = SplitRule::factory()->forWallet($wallet)->create();

        $this->actingAs($otherUser, 'sanctum')
            ->getJson('/api/v1/split-rules/'.$rule->uuid)
            ->assertNotFound();
    }

    public function test_split_rule_can_be_paused_without_deleting_configuration(): void
    {
        $user = User::factory()->create();
        $wallet = Wallet::factory()->for($user)->create();
        $rule = SplitRule::factory()->forWallet($wallet)->create();

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/split-rules/'.$rule->uuid, [
                'name' => $rule->name,
                'allocation_type' => 'fixed',
                'amount' => '100.00',
                'priority' => 1,
                'status' => 'paused',
            ])
            ->assertOk();

        $this->assertDatabaseHas('split_rules', [
            'id' => $rule->id,
            'status' => 'paused',
            'amount_minor_units' => 10000,
        ]);
    }

    public function test_split_rule_priority_is_limited_to_the_prd_range_of_one_to_ten(): void
    {
        $user = User::factory()->create();
        $wallet = Wallet::factory()->for($user)->create();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/split-rules', [
                'name' => 'Invalid priority',
                'wallet_uuid' => $wallet->uuid,
                'allocation_type' => 'fixed',
                'amount' => '100.00',
                'priority' => 11,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('priority');

        $this->assertDatabaseCount('split_rules', 0);
    }
}
