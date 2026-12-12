<?php

namespace Tests\Feature;

use App\Models\SplitRule;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WalletManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_verified_user_can_create_wallet_and_target_is_stored_as_minor_units(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/wallets', [
            'name' => 'Emergency savings',
            'category' => 'savings',
            'description' => 'Unexpected costs',
            'target_amount' => '1250.75',
        ]);

        $response->assertCreated();
        $wallet = Wallet::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame(125075, $wallet->target_amount_minor);
        $this->assertSame('NGN', $wallet->currency_code);
    }

    public function test_user_cannot_view_another_users_wallet(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $wallet = Wallet::factory()->for($owner)->create();

        $this->actingAs($otherUser, 'sanctum')
            ->getJson('/api/v1/wallets/'.$wallet->uuid)
            ->assertNotFound();
    }

    public function test_archiving_wallet_pauses_its_split_rule(): void
    {
        $user = User::factory()->create();
        $wallet = Wallet::factory()->for($user)->create();
        $rule = SplitRule::factory()->forWallet($wallet)->create();

        $this->actingAs($user, 'sanctum')
            ->deleteJson('/api/v1/wallets/'.$wallet->uuid)
            ->assertOk();

        $this->assertSoftDeleted('wallets', ['id' => $wallet->id]);
        $this->assertDatabaseHas('split_rules', [
            'id' => $rule->id,
            'status' => 'paused',
        ]);
    }

    public function test_wallet_rejects_zero_target_amount(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/wallets', [
                'name' => 'Savings',
                'category' => 'savings',
                'target_amount' => '0.00',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('target_amount');

        $this->assertDatabaseCount('wallets', 0);
    }
}
