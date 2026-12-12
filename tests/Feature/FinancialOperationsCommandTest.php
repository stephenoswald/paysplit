<?php

namespace Tests\Feature;

use App\Models\OutboxMessage;
use App\Models\ProviderWebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinancialOperationsCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_summary_reports_configured_threshold_violations(): void
    {
        config(['operations.alert_thresholds.failed_or_unmatched_webhooks' => 0]);
        $this->webhook('unmatched');

        $this->artisan('financial:inspect')
            ->expectsOutputToContain('failed_or_unmatched_webhooks=1 exceeds 0')
            ->assertExitCode(1);
    }

    public function test_outbox_replay_requires_confirmation_and_refuses_a_fresh_claim(): void
    {
        $message = OutboxMessage::query()->create([
            'message_type' => 'salary_split.execute',
            'deduplication_key' => 'financial-ops-test',
            'payload' => ['salary_payment_id' => 10],
            'attempts' => 1,
            'available_at' => now(),
            'claimed_at' => now(),
            'claim_token' => '0f0b8392-fdca-4c8b-9a00-78d59aa6fd35',
        ]);

        $this->artisan('financial:inspect', ['kind' => 'outbox', 'id' => $message->id, '--replay' => true])
            ->assertExitCode(2);
        $this->artisan('financial:inspect', [
            'kind' => 'outbox',
            'id' => $message->id,
            '--replay' => true,
            '--confirm' => true,
        ])->assertExitCode(1);

        $message->forceFill(['claimed_at' => now()->subMinutes(6)])->save();

        $this->artisan('financial:inspect', [
            'kind' => 'outbox',
            'id' => $message->id,
            '--replay' => true,
            '--confirm' => true,
        ])->assertExitCode(0);

        $this->assertNull($message->fresh()->dispatched_at);
        $this->assertNull($message->fresh()->claimed_at);
        $this->assertSame('Manually replayed by an authorized console operator.', $message->fresh()->last_error);
    }

    public function test_webhook_replay_only_accepts_failed_or_unmatched_paystack_events_with_payload(): void
    {
        $event = $this->webhook('unmatched');

        $this->artisan('financial:inspect', [
            'kind' => 'webhook',
            'id' => $event->id,
            '--replay' => true,
            '--confirm' => true,
        ])->assertExitCode(0);

        $this->assertSame('received', $event->fresh()->processing_status);
        $this->assertDatabaseCount('outbox_messages', 1);
        $outbox = OutboxMessage::query()->sole();
        $this->assertSame('paystack_webhook.process', $outbox->message_type);
        $this->assertSame(['event_id' => $event->id], $outbox->payload);
        $this->assertStringStartsWith('paystack-webhook-replay:'.$event->id.':', $outbox->deduplication_key);
    }

    public function test_processed_webhook_cannot_be_replayed(): void
    {
        $event = $this->webhook('processed');

        $this->artisan('financial:inspect', [
            'kind' => 'webhook',
            'id' => $event->id,
            '--replay' => true,
            '--confirm' => true,
        ])->assertExitCode(1);

        $this->assertSame('processed', $event->fresh()->processing_status);
        $this->assertDatabaseCount('outbox_messages', 0);
    }

    private function webhook(string $status): ProviderWebhookEvent
    {
        return ProviderWebhookEvent::query()->create([
            'provider' => 'paystack',
            'event_key' => hash('sha256', $status.microtime(true)),
            'event_type' => 'charge.success',
            'resource_reference' => 'ops-reference',
            'payload_hash' => hash('sha256', 'ops-payload'),
            'payload' => ['reference' => 'ops-reference'],
            'processing_status' => $status,
            'received_at' => now(),
        ]);
    }
}
