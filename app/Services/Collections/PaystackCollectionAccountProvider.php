<?php

namespace App\Services\Collections;

use App\Contracts\Collections\CollectionAccountProvider;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

class PaystackCollectionAccountProvider implements CollectionAccountProvider
{
    public function createCustomer(array $customer): array
    {
        foreach (['email', 'first_name', 'last_name', 'phone'] as $field) {
            if (! isset($customer[$field]) || ! is_string($customer[$field]) || trim($customer[$field]) === '') {
                throw new InvalidArgumentException("Customer {$field} is required.");
            }
        }

        if (! filter_var($customer['email'], FILTER_VALIDATE_EMAIL)
            || ! preg_match('/^\+[1-9][0-9]{7,14}$/', $customer['phone'])) {
            throw new InvalidArgumentException('Customer email or E.164 phone number is invalid.');
        }

        return $this->successfulResponse(
            $this->request()->post('/customer', [
                'email' => $customer['email'],
                'first_name' => $customer['first_name'],
                'last_name' => $customer['last_name'],
                'phone' => $customer['phone'],
            ])->throw()->json(),
            'customer creation',
        );
    }

    public function validateCustomerIdentification(string $customerCode, array $identification): array
    {
        if (! preg_match('/^CUS_[A-Za-z0-9]+$/', $customerCode)) {
            throw new InvalidArgumentException('A valid Paystack customer code is required.');
        }

        foreach (['country', 'type', 'account_number', 'bvn', 'bank_code', 'first_name', 'last_name'] as $field) {
            if (! isset($identification[$field]) || ! is_string($identification[$field]) || trim($identification[$field]) === '') {
                throw new InvalidArgumentException("Customer identification {$field} is required.");
            }
        }

        if ($identification['country'] !== 'NG' || $identification['type'] !== 'bank_account'
            || ! preg_match('/^\d{10}$/', $identification['account_number'])
            || ! preg_match('/^\d{11}$/', $identification['bvn'])) {
            throw new InvalidArgumentException('Nigerian bank-account identification details are invalid.');
        }

        return $this->successfulResponse(
            $this->request()->post('/customer/'.rawurlencode($customerCode).'/identification', $identification)->throw()->json(),
            'customer identification',
        );
    }

    public function assignDedicatedAccount(string $customerCode, string $preferredBank = 'test-bank'): array
    {
        if (! preg_match('/^CUS_[A-Za-z0-9]+$/', $customerCode)) {
            throw new InvalidArgumentException('A valid Paystack customer code is required.');
        }

        if ($preferredBank !== 'test-bank') {
            throw new InvalidArgumentException('This integration currently permits only Paystack test-bank DVA assignment.');
        }

        return $this->successfulResponse(
            $this->request()->post('/dedicated_account', [
                'customer' => $customerCode,
                'preferred_bank' => 'test-bank',
            ])->throw()->json(),
            'dedicated account assignment',
        );
    }

    public function fetchCustomer(string $customerCodeOrEmail): array
    {
        if (! preg_match('/^CUS_[A-Za-z0-9]+$/', $customerCodeOrEmail)
            && ! filter_var($customerCodeOrEmail, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('A valid Paystack customer code or email is required.');
        }

        return $this->successfulResponse(
            $this->request()->get('/customer/'.rawurlencode($customerCodeOrEmail))->throw()->json(),
            'customer lookup',
        );
    }

    public function requeryDedicatedAccount(string $accountNumber, string $providerSlug, string $date): array
    {
        if (! preg_match('/^[0-9]{10}$/', $accountNumber)) {
            throw new InvalidArgumentException('A valid ten-digit Nigerian virtual account number is required.');
        }

        if (! preg_match('/^[a-z0-9-]+$/', $providerSlug)) {
            throw new InvalidArgumentException('A valid provider slug is required.');
        }

        $parsedDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (! $parsedDate || $parsedDate->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('Requery date must use YYYY-MM-DD.');
        }

        return $this->successfulResponse(
            $this->request()->get('/dedicated_account/requery', [
                'account_number' => $accountNumber,
                'provider_slug' => $providerSlug,
                'date' => $date,
            ])->throw()->json(),
            'dedicated account requery',
        );
    }

    private function request(): PendingRequest
    {
        $secret = (string) config('services.paystack.secret_key');

        if ($secret === '') {
            throw new RuntimeException('Paystack secret key is not configured.');
        }

        if (app()->environment('production')) {
            throw new RuntimeException('Paystack collection-account operations are sandbox-only until business eligibility and production controls are approved.');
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

    /** @return array<string, mixed> */
    private function successfulResponse(mixed $response, string $operation): array
    {
        if (! is_array($response) || ($response['status'] ?? false) !== true) {
            throw new RuntimeException("Paystack returned an unsuccessful {$operation} response.");
        }

        return $response;
    }
}
