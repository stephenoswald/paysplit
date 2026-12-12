<?php

namespace Database\Factories;

use App\Models\Beneficiary;
use App\Models\PayoutTransfer;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<PayoutTransfer> */
class PayoutTransferFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'beneficiary_id' => Beneficiary::factory(),
            'beneficiary_account_hash' => str_repeat('a', 64),
            'beneficiary_bank_code' => '044',
            'idempotency_key' => Str::uuid()->toString(),
            'provider_reference' => 'paysplit-'.Str::lower(Str::random(20)),
            'amount_minor_units' => 50000,
            'currency' => 'NGN',
            'status' => 'pending',
        ];
    }
}
