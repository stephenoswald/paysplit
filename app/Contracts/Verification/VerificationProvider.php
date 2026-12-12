<?php

namespace App\Contracts\Verification;

use App\Models\User;

interface VerificationProvider
{
    /** @return array<string, mixed> */
    public function startVerification(User $user): array;

    /** @return array<string, mixed> */
    public function getVerificationStatus(string $reference): array;
}
