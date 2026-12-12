<?php

namespace Database\Factories;

use App\Models\Beneficiary;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Beneficiary>
 */
class BeneficiaryFactory extends Factory
{
    public function definition(): array
    {
        $accountNumber = (string) fake()->numerify('##########');

        return [
            'user_id' => User::factory(),
            'name' => fake()->name(),
            'category' => fake()->randomElement(['family', 'rent', 'bills', 'school', 'other']),
            'bank_name' => fake()->randomElement(['Access Bank', 'GTBank', 'First Bank', 'Zenith Bank']),
            'bank_code' => null,
            'account_number' => $accountNumber,
            'account_number_last4' => substr($accountNumber, -4),
            'account_name' => fake()->name(),
            'narration' => fake()->optional()->sentence(4),
            'verification_status' => 'not_verified',
            'status' => 'active',
        ];
    }
}
