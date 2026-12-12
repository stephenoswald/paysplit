<?php

namespace App\Services\Payments;

use App\Contracts\Payments\TransferProvider;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

class PaystackTransferProvider implements TransferProvider
{
    public function resolveBankAccount(string $accountNumber, string $bankCode): array
    {
        $this->assertAccountNumber($accountNumber);
        $this->assertBankCode($bankCode);

        $response = $this->successfulResponse(
            $this->request()->get('/bank/resolve', [
                'account_number' => $accountNumber,
                'bank_code' => $bankCode,
            ])->throw()->json(),
            'bank account resolution',
        );

        if (! hash_equals($accountNumber, (string) ($response['data']['account_number'] ?? ''))
            || ! is_string($response['data']['account_name'] ?? null)
            || trim($response['data']['account_name']) === '') {
            throw new RuntimeException('Paystack returned bank details that do not match the requested account.');
        }

        return $response;
    }

    public function createRecipient(array $recipient): array
    {
        foreach (['name', 'account_number', 'bank_code'] as $field) {
            if (! isset($recipient[$field]) || ! is_string($recipient[$field]) || trim($recipient[$field]) === '') {
                throw new InvalidArgumentException("Recipient {$field} is required.");
            }
        }

        $this->assertAccountNumber($recipient['account_number']);
        $this->assertBankCode($recipient['bank_code']);

        $currency = strtoupper((string) ($recipient['currency'] ?? 'NGN'));
        if ($currency !== 'NGN') {
            throw new InvalidArgumentException('Only NGN transfer recipients are supported in v1.');
        }

        $response = $this->successfulResponse(
            $this->request()->post('/transferrecipient', [
                'type' => 'nuban',
                'name' => trim($recipient['name']),
                'account_number' => $recipient['account_number'],
                'bank_code' => $recipient['bank_code'],
                'currency' => $currency,
            ])->throw()->json(),
            'transfer recipient creation',
        );

        if (! preg_match('/^RCP_[A-Za-z0-9]+$/', (string) ($response['data']['recipient_code'] ?? ''))) {
            throw new RuntimeException('Paystack returned an invalid transfer recipient code.');
        }

        $details = is_array($response['data']['details'] ?? null) ? $response['data']['details'] : [];
        if (($response['data']['domain'] ?? null) !== 'test'
            || ! hash_equals($recipient['account_number'], (string) ($details['account_number'] ?? ''))
            || ! hash_equals($recipient['bank_code'], (string) ($details['bank_code'] ?? ''))) {
            throw new RuntimeException('Paystack did not confirm the recipient account, bank or Test-mode domain.');
        }

        return $response;
    }

    public function initiateTransfer(int $amountMinor, string $recipientCode, string $reference, string $reason): array
    {
        if ($amountMinor < 1) {
            throw new InvalidArgumentException('Transfer amount must be a positive integer in kobo.');
        }

        if (! preg_match('/^RCP_[A-Za-z0-9]+$/', $recipientCode)) {
            throw new InvalidArgumentException('A valid Paystack recipient code is required.');
        }

        if (! preg_match('/^[a-z0-9_-]{16,50}$/', $reference)) {
            throw new InvalidArgumentException('Transfer reference must be 16–50 lowercase letters, digits, underscores or hyphens.');
        }

        if (trim($reason) === '' || mb_strlen($reason) > 100) {
            throw new InvalidArgumentException('A transfer reason of 1–100 characters is required.');
        }

        $response = $this->successfulResponse(
            $this->request()->post('/transfer', [
                'source' => 'balance',
                'amount' => $amountMinor,
                'recipient' => $recipientCode,
                'reference' => $reference,
                'reason' => trim($reason),
                'currency' => 'NGN',
            ])->throw()->json(),
            'transfer initiation',
        );

        if (! hash_equals($reference, (string) ($response['data']['reference'] ?? ''))) {
            throw new RuntimeException('Paystack returned a different transfer reference.');
        }

        return $response;
    }

    public function verifyTransfer(string $reference): array
    {
        if (! preg_match('/^[a-z0-9_-]{16,50}$/', $reference)) {
            throw new InvalidArgumentException('A valid Paystack transfer reference is required.');
        }

        $response = $this->successfulResponse(
            $this->request()->get('/transfer/verify/'.rawurlencode($reference))->throw()->json(),
            'transfer verification',
        );

        if (! hash_equals($reference, (string) ($response['data']['reference'] ?? ''))) {
            throw new RuntimeException('Paystack returned verification details for a different transfer.');
        }

        return $response;
    }

    private function request(): PendingRequest
    {
        $secret = (string) config('services.paystack.secret_key');

        if ($secret === '') {
            throw new RuntimeException('Paystack secret key is not configured.');
        }

        if (app()->environment('production')) {
            throw new RuntimeException('Paystack transfers are sandbox-only until legal, provider and operational release gates are approved.');
        }

        if (! str_starts_with($secret, 'sk_test_')) {
            throw new RuntimeException('Non-production environments must use a Paystack test secret key.');
        }

        return Http::baseUrl(rtrim((string) config('services.paystack.base_url'), '/'))
            ->acceptJson()
            ->asJson()
            ->withToken($secret)
            ->connectTimeout(10)
            ->timeout(30);
    }

    private function assertAccountNumber(string $accountNumber): void
    {
        if (! preg_match('/^[0-9]{10}$/', $accountNumber)) {
            throw new InvalidArgumentException('A valid ten-digit Nigerian bank account number is required.');
        }
    }

    private function assertBankCode(string $bankCode): void
    {
        if (! preg_match('/^[A-Za-z0-9_-]{2,20}$/', $bankCode)) {
            throw new InvalidArgumentException('A valid bank code is required.');
        }
    }

    /** @return array<string, mixed> */
    private function successfulResponse(mixed $response, string $operation): array
    {
        if (! is_array($response) || ($response['status'] ?? false) !== true || ! is_array($response['data'] ?? null)) {
            throw new RuntimeException("Paystack returned an unsuccessful {$operation} response.");
        }

        return $response;
    }
}
