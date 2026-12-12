<?php

namespace App\Contracts\Payments;

interface PaymentGateway
{
    /**
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    public function initializeTransaction(
        string $email,
        int $amountMinor,
        string $currency,
        string $reference,
        array $metadata = [],
        ?string $callbackUrl = null,
    ): array;

    /** @return array<string, mixed> */
    public function verifyTransaction(string $reference): array;

    /** @param array<string, string|null> $headers */
    public function verifyWebhookSignature(string $rawBody, array $headers): bool;
}
