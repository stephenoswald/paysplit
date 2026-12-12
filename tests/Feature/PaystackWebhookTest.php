<?php

namespace Tests\Feature;

use App\Models\OutboxMessage;
use App\Models\ProviderWebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PaystackWebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_signed_webhook_is_encrypted_and_queued_for_processing(): void
    {
        Queue::fake();

        config([
            'services.paystack.secret_key' => 'sk_test_webhook',
            'services.paystack.webhook_secret' => 'whsec_webhook_test_secret',
        ]);

        $body = json_encode([
            'event' => 'charge.success',
            'data' => [
                'id' => 98765,
                'reference' => 'ps-test-webhook-1',
                'amount' => 250000,
                'currency' => 'NGN',
                'authorization' => [
                    'channel' => 'dedicated_nuban',
                    'receiver_bank_account_number' => '9930000737',
                    'sender_name' => 'Do not persist this name',
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $timestamp = now()->timestamp;
        $signature = hash_hmac('sha512', $timestamp.'.'.$body, 'whsec_webhook_test_secret');

        $response = $this->call(
            'POST',
            '/api/v1/webhooks/paystack',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_PAYSTACK_SIGNATURE' => "t={$timestamp},v1=whk_test:{$signature}"],
            $body,
        );

        $response->assertOk()
            ->assertJson(['received' => true, 'duplicate' => false, 'processing_status' => 'received']);

        $event = ProviderWebhookEvent::query()->firstOrFail();

        $this->assertSame('ps-test-webhook-1', $event->payload['reference']);
        $this->assertArrayNotHasKey('sender_name', $event->payload['authorization']);
        $this->assertStringNotContainsString('ps-test-webhook-1', (string) $event->getRawOriginal('payload'));

        $this->assertDatabaseHas('provider_webhook_events', [
            'provider' => 'paystack',
            'event_type' => 'charge.success',
            'resource_reference' => 'ps-test-webhook-1',
            'processing_status' => 'received',
        ]);
        $this->assertSame(1, ProviderWebhookEvent::query()->count());
        $this->assertSame(1, OutboxMessage::query()->where('message_type', 'paystack_webhook.process')->count());
    }

    public function test_duplicate_webhook_is_idempotently_recorded_and_queued_once(): void
    {
        Queue::fake();

        config([
            'services.paystack.secret_key' => 'sk_test_webhook',
            'services.paystack.webhook_secret' => 'whsec_webhook_test_secret',
        ]);

        $body = '{"event":"charge.success","data":{"id":98766,"reference":"ps-test-webhook-2"}}';
        $timestamp = now()->timestamp;
        $signature = hash_hmac('sha512', $timestamp.'.'.$body, 'whsec_webhook_test_secret');
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_PAYSTACK_SIGNATURE' => "t={$timestamp},v1=whk_test:{$signature}"];

        $this->call('POST', '/api/v1/webhooks/paystack', [], [], [], $headers, $body)->assertOk();
        $timestamp = now()->addSecond()->timestamp;
        $signature = hash_hmac('sha512', $timestamp.'.'.$body, 'whsec_webhook_test_secret');
        $headers['HTTP_PAYSTACK_SIGNATURE'] = "t={$timestamp},v1=whk_test:{$signature}";

        $this->call('POST', '/api/v1/webhooks/paystack', [], [], [], $headers, $body)
            ->assertOk()
            ->assertJson(['received' => true, 'duplicate' => true]);

        $this->assertSame(1, ProviderWebhookEvent::query()->count());
        $this->assertSame(1, OutboxMessage::query()->where('message_type', 'paystack_webhook.process')->count());
    }

    public function test_unsigned_webhook_is_rejected(): void
    {
        Queue::fake();
        config(['services.paystack.webhook_secret' => 'whsec_webhook_test_secret']);

        $this->postJson('/api/v1/webhooks/paystack', [
            'event' => 'charge.success',
            'data' => ['id' => 123],
        ])->assertUnauthorized();

        $this->assertSame(0, ProviderWebhookEvent::query()->count());
        $this->assertSame(0, OutboxMessage::query()->count());
    }

    public function test_signed_ping_event_is_acknowledged_without_database_record_or_job(): void
    {
        Queue::fake();
        config(['services.paystack.webhook_secret' => 'whsec_webhook_test_secret']);

        $body = '{"event":"ping"}';
        $timestamp = now()->timestamp;
        $signature = hash_hmac('sha512', $timestamp.'.'.$body, 'whsec_webhook_test_secret');

        $this->call(
            'POST',
            '/api/v1/webhooks/paystack',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_PAYSTACK_SIGNATURE' => "t={$timestamp},v1=whk_test:{$signature}"],
            $body,
        )->assertOk()->assertJson(['received' => true, 'event' => 'ping']);

        $this->assertSame(0, ProviderWebhookEvent::query()->count());
        $this->assertSame(0, OutboxMessage::query()->count());
    }
}
