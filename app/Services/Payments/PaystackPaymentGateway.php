<?php

namespace App\Services\Payments;

use App\Contracts\Payments\PaymentGateway;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class PaystackPaymentGateway implements PaymentGateway
{
    public function initializeTransaction(
        string $email,
        int $amountMinor,
        string $currency,
        string $reference,
        array $metadata = [],
        ?string $callbackUrl = null,
    ): array {
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('A valid customer email is required.');
        }

        if ($amountMinor < 1) {
            throw new InvalidArgumentException('Transaction amount must be a positive integer in minor units.');
        }

        if (! preg_match('/^[A-Za-z0-9.=\-]+$/', $reference)) {
            throw new InvalidArgumentException('Transaction reference contains unsupported characters.');
        }

        $payload = [
            'email' => $email,
            'amount' => $amountMinor,
            'currency' => Str::upper($currency),
            'reference' => $reference,
            'metadata' => $metadata,
        ];

        if ($callbackUrl !== null) {
            if (! filter_var($callbackUrl, FILTER_VALIDATE_URL) || ! in_array(parse_url($callbackUrl, PHP_URL_SCHEME), ['https', 'http'], true)) {
                throw new InvalidArgumentException('Callback URL must be a valid HTTP or HTTPS URL.');
            }

            $payload['callback_url'] = $callbackUrl;
        }

        $response = $this->request()->post('/transaction/initialize', $payload)->throw()->json();

        if (! is_array($response) || ($response['status'] ?? false) !== true
            || ! is_array($response['data'] ?? null)
            || ! hash_equals($reference, (string) ($response['data']['reference'] ?? ''))
            || ! filter_var($response['data']['authorization_url'] ?? null, FILTER_VALIDATE_URL)) {
            throw new RuntimeException('Paystack returned an invalid transaction initialization response.');
        }

        return $response;
    }

    public function verifyTransaction(string $reference): array
    {
        if ($reference === '' || strlen($reference) > 100) {
            throw new InvalidArgumentException('A valid transaction reference is required.');
        }

        $response = $this->request()->get('/transaction/verify/'.rawurlencode($reference))->throw()->json();

        if (! is_array($response) || ! is_array($response['data'] ?? null)
            || ! hash_equals($reference, (string) ($response['data']['reference'] ?? ''))) {
            throw new RuntimeException('Paystack returned a verification response for a different transaction.');
        }

        return $response;
    }

    public function verifyWebhookSignature(string $rawBody, array $headers): bool
    {
        $signingSecret = (string) config('services.paystack.webhook_secret');
        $apiSecret = (string) config('services.paystack.secret_key');
        $signatureHeader = $headers['paystack-signature'] ?? null;

        if (is_string($signatureHeader) && trim($signatureHeader) !== '') {
            if ($signingSecret === '') {
                return false;
            }

            $timestamp = null;
            $timestampSeen = false;
            $signatures = [];

            foreach (explode(',', $signatureHeader) as $part) {
                $pair = explode('=', trim($part), 2);

                if (count($pair) !== 2) {
                    continue;
                }

                $key = trim($pair[0]);
                $value = trim($pair[1]);

                if ($key === 't') {
                    if ($timestampSeen || ! ctype_digit($value)) {
                        return false;
                    }

                    $timestampSeen = true;
                    $timestamp = (int) $value;
                } elseif ($key === 'v1') {
                    $signatureParts = explode(':', $value, 2);

                    if (count($signatureParts) === 2
                        && preg_match('/^whk_[A-Za-z0-9_-]+$/D', $signatureParts[0])
                        && preg_match('/^[a-f0-9]{128}$/D', $signatureParts[1])) {
                        $signatures[] = $signatureParts[1];
                    }
                }
            }

            if ($timestamp === null || $signatures === [] || abs(now()->timestamp - $timestamp) > 300) {
                return false;
            }

            $expected = hash_hmac('sha512', $timestamp.'.'.$rawBody, $signingSecret);

            foreach ($signatures as $signature) {
                if (hash_equals($expected, $signature)) {
                    return true;
                }
            }

            return false;
        }

        // Legacy verification is allowed only while Paystack has not sent the new header.
        $legacySignature = $headers['x-paystack-signature'] ?? null;

        if (is_string($legacySignature)
            && preg_match('/^[a-f0-9]{128}$/D', $legacySignature)
            && $apiSecret !== '') {
            return hash_equals(hash_hmac('sha512', $rawBody, $apiSecret), $legacySignature);
        }

        return false;
    }

    private function request(): PendingRequest
    {
        $secret = (string) config('services.paystack.secret_key');

        if ($secret === '') {
            throw new RuntimeException('Paystack secret key is not configured.');
        }

        if (app()->environment('production')) {
            throw new RuntimeException('Paystack payment operations are sandbox-only until production approval and financial controls are implemented.');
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
}
