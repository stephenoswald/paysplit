<?php

namespace App\Services\Verification;

use App\Contracts\Verification\VerificationProvider;
use App\Enums\VerificationStatus;
use App\Models\User;
use Illuminate\Support\Str;
use RuntimeException;

class MockVerificationProvider implements VerificationProvider
{
    public function __construct()
    {
        if (app()->environment('production')) {
            throw new RuntimeException('The mock KYC provider is prohibited in production.');
        }
    }

    public function startVerification(User $user): array
    {
        return [
            'provider' => 'mock',
            'reference' => 'mock_'.Str::uuid(),
            'status' => VerificationStatus::Pending->value,
            'simulated' => true,
            'message' => 'Simulated verification only. This is not a real identity check.',
        ];
    }

    public function getVerificationStatus(string $reference): array
    {
        if (! str_starts_with($reference, 'mock_')) {
            throw new RuntimeException('The mock provider only accepts its own simulated references.');
        }

        $outcome = (string) config('services.kyc.mock_outcome', 'pending');

        return [
            'provider' => 'mock',
            'reference' => $reference,
            'status' => VerificationStatus::fromMockOutcome($outcome)->value,
            'simulated' => true,
            'message' => 'Simulated outcome only. It must never satisfy production KYC eligibility.',
        ];
    }
}
