<?php

namespace App\Contracts\Payments;

interface TransferProvider
{
    /** @return array<string, mixed> */
    public function resolveBankAccount(string $accountNumber, string $bankCode): array;

    /** @param array{name:string,account_number:string,bank_code:string,currency?:string} $recipient */
    public function createRecipient(array $recipient): array;

    /** @return array<string, mixed> */
    public function initiateTransfer(int $amountMinor, string $recipientCode, string $reference, string $reason): array;

    /** @return array<string, mixed> */
    public function verifyTransfer(string $reference): array;
}
