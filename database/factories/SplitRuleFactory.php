<?php

namespace Database\Factories;

use App\Models\Beneficiary;
use App\Models\SplitRule;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SplitRule>
 */
class SplitRuleFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'beneficiary_id' => Beneficiary::factory(),
            'wallet_id' => null,
            'name' => fake()->words(2, true),
            'allocation_type' => 'fixed',
            'amount_minor_units' => 500000,
            'percentage_basis_points' => null,
            'priority' => fake()->numberBetween(1, 10),
            'status' => 'active',
        ];
    }

    public function forWallet(Wallet $wallet): static
    {
        return $this->state(fn (): array => [
            'user_id' => $wallet->user_id,
            'wallet_id' => $wallet->id,
            'beneficiary_id' => null,
        ]);
    }

    public function forBeneficiary(Beneficiary $beneficiary): static
    {
        return $this->state(fn (): array => [
            'user_id' => $beneficiary->user_id,
            'wallet_id' => null,
            'beneficiary_id' => $beneficiary->id,
        ]);
    }
}
