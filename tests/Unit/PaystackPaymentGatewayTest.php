<?php

namespace Tests\Unit;

use App\Services\Payments\PaystackPaymentGateway;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaystackPaymentGatewayTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.paystack.secret_key' => 'sk_test_unit',
            'services.paystack.webhook_secret' => 'whsec_unit_test_secret',
            'services.paystack.base_url' => 'https://api.paystack.co',
        ]);
    }

    public function test_it_initializes_a_transaction_with_minor_units_and_server_credentials(): void
    {
        Http::fake([
            'api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'data' => ['authorization_url' => 'https://checkout.paystack.test', 'reference' => 'ps-test-123'],
            ]),
        ]);

        $result = app(PaystackPaymentGateway::class)->initializeTransaction(
            'customer@example.test',
            125050,
            'NGN',
            'ps-test-123',
            ['purpose' => 'sandbox-test'],
        );

        $this->assertTrue($result['status']);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.paystack.co/transaction/initialize'
            && $request->hasHeader('Authorization', 'Bearer sk_test_unit')
            && $request['amount'] === 125050
            && $request['currency'] === 'NGN'
            && $request['reference'] === 'ps-test-123');
    }

    public function test_it_rejects_invalid_amounts_before_calling_paystack(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        app(PaystackPaymentGateway::class)->initializeTransaction(
            'customer@example.test',
            0,
            'NGN',
            'ps-test-123',
        );
    }

    public function test_it_verifies_a_transaction_by_reference(): void
    {
        Http::fake([
            'api.paystack.co/transaction/verify/ps-test-123' => Http::response([
                'status' => true,
                'data' => ['reference' => 'ps-test-123', 'status' => 'success', 'amount' => 125050],
            ]),
        ]);

        $result = app(PaystackPaymentGateway::class)->verifyTransaction('ps-test-123');

        $this->assertSame('success', $result['data']['status']);
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/transaction/verify/ps-test-123'));
    }

    public function test_it_verifies_timestamped_webhook_signatures_using_raw_body(): void
    {
        $body = '{"event":"charge.success","data":{"id":123,"reference":"ps-test-123"}}';
        $timestamp = now()->timestamp;
        $signature = hash_hmac('sha512', $timestamp.'.'.$body, 'whsec_unit_test_secret');

        $this->assertTrue(app(PaystackPaymentGateway::class)->verifyWebhookSignature($body, [
            'paystack-signature' => "t={$timestamp},v1=whk_test:{$signature}",
        ]));
    }

    public function test_it_rejects_stale_or_invalid_webhook_signatures(): void
    {
        $body = '{"event":"charge.success"}';
        $timestamp = now()->subMinutes(10)->timestamp;
        $signature = hash_hmac('sha512', $timestamp.'.'.$body, 'whsec_unit_test_secret');

        $this->assertFalse(app(PaystackPaymentGateway::class)->verifyWebhookSignature($body, [
            'paystack-signature' => "t={$timestamp},v1=whk_test:{$signature}",
        ]));
        $this->assertFalse(app(PaystackPaymentGateway::class)->verifyWebhookSignature($body, [
            'paystack-signature' => 't=not-a-time,v1=bad',
        ]));
    }

    public function test_it_checks_every_timestamped_signature_during_secret_rotation(): void
    {
        $body = '{"event":"charge.success"}';
        $timestamp = now()->timestamp;
        $validSignature = hash_hmac('sha512', $timestamp.'.'.$body, 'whsec_unit_test_secret');
        $invalidSignature = str_repeat('0', 128);

        $this->assertTrue(app(PaystackPaymentGateway::class)->verifyWebhookSignature($body, [
            'paystack-signature' => "t={$timestamp},v1=whk_old:{$invalidSignature},v1=whk_new:{$validSignature}",
        ]));
    }

    public function test_it_rejects_duplicate_timestamps_and_v1_values_without_key_ids(): void
    {
        $body = '{"event":"charge.success"}';
        $timestamp = now()->timestamp;
        $signature = hash_hmac('sha512', $timestamp.'.'.$body, 'whsec_unit_test_secret');

        $this->assertFalse(app(PaystackPaymentGateway::class)->verifyWebhookSignature($body, [
            'paystack-signature' => "t={$timestamp},t={$timestamp},v1=whk_test:{$signature}",
        ]));

        $this->assertFalse(app(PaystackPaymentGateway::class)->verifyWebhookSignature($body, [
            'paystack-signature' => "t={$timestamp},v1={$signature}",
        ]));
    }

    public function test_it_never_falls_back_to_legacy_signature_when_new_header_is_present(): void
    {
        $body = '{"event":"charge.success"}';
        $legacySignature = hash_hmac('sha512', $body, 'sk_test_unit');

        $this->assertFalse(app(PaystackPaymentGateway::class)->verifyWebhookSignature($body, [
            'paystack-signature' => 't=not-a-time,v1=whk_test:'.str_repeat('0', 128),
            'x-paystack-signature' => $legacySignature,
        ]));
    }

    public function test_it_supports_the_legacy_paystack_signature_header(): void
    {
        $body = '{"event":"charge.success"}';
        $signature = hash_hmac('sha512', $body, 'sk_test_unit');

        $this->assertTrue(app(PaystackPaymentGateway::class)->verifyWebhookSignature($body, [
            'x-paystack-signature' => $signature,
        ]));
    }
}
