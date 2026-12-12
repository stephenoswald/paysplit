<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\Wallet;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Wallet>
 */
class WalletFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake()->words(2, true),
            'category' => fake()->randomElement(['savings', 'rent', 'bills', 'emergency', 'education', 'other']),
            'description' => fake()->optional()->sentence(),
            'target_amount_minor' => fake()->optional()->numberBetween(100000, 100000000),
            'currency_code' => 'NGN',
        ];
    }
}
