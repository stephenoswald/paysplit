<?php

namespace Tests\Feature;

use App\Jobs\ExecuteSalarySplitJob;
use App\Jobs\ProcessPayoutTransfer;
use App\Jobs\ProcessPaystackWebhookEvent;
use App\Models\OutboxMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class OutboxDispatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_dispatches_due_messages_and_releases_the_claim_after_dispatch(): void
    {
        Queue::fake();

        $webhook = $this->message('paystack_webhook.process', 'webhook:101', ['event_id' => 101]);
        $split = $this->message('salary_split.execute', 'salary:202', ['salary_payment_id' => 202]);
        $payout = $this->message('payout_transfer.process', 'payout:303', ['payout_transfer_id' => 303]);

        $this->artisan('outbox:dispatch')->assertSuccessful();

        foreach ([$webhook, $split, $payout] as $message) {
            $message->refresh();
            $this->assertNotNull($message->dispatched_at);
            $this->assertNull($message->claimed_at);
            $this->assertNull($message->claim_token);
            $this->assertSame(1, $message->attempts);
        }

        Queue::assertPushed(ProcessPaystackWebhookEvent::class, 1);
        Queue::assertPushed(ExecuteSalarySplitJob::class, 1);
        Queue::assertPushed(ProcessPayoutTransfer::class, 1);
    }

    public function test_it_does_not_dispatch_a_fresh_claim_or_future_message(): void
    {
        Queue::fake();

        $claimed = $this->message('salary_split.execute', 'claimed:salary', ['salary_payment_id' => 202]);
        $claimed->forceFill(['claimed_at' => now(), 'claim_token' => (string) Str::uuid()])->save();

        $future = $this->message('paystack_webhook.process', 'future:webhook', ['event_id' => 101]);
        $future->forceFill(['available_at' => now()->addHour()])->save();

        $this->artisan('outbox:dispatch')->assertSuccessful();

        $this->assertNull($claimed->fresh()->dispatched_at);
        Queue::assertNothingPushed();
    }

    public function test_it_recovers_an_expired_claim_without_losing_the_message(): void
    {
        Queue::fake();

        $message = $this->message('salary_split.execute', 'expired:salary', ['salary_payment_id' => 202]);
        $message->forceFill([
            'claimed_at' => now()->subMinutes(6),
            'claim_token' => (string) Str::uuid(),
        ])->save();

        $this->artisan('outbox:dispatch')->assertSuccessful();

        $this->assertNotNull($message->fresh()->dispatched_at);
        Queue::assertPushed(ExecuteSalarySplitJob::class, 1);
    }

    public function test_it_schedules_failed_dispatch_for_retry_and_clears_its_claim(): void
    {
        Queue::fake();

        $message = $this->message('unsupported.message', 'unsupported:1', []);

        $this->artisan('outbox:dispatch')->assertSuccessful();

        $message->refresh();
        $this->assertNull($message->dispatched_at);
        $this->assertNull($message->claimed_at);
        $this->assertNull($message->claim_token);
        $this->assertSame(1, $message->attempts);
        $this->assertNotNull($message->last_error);
        $this->assertTrue($message->available_at->isFuture());
        Queue::assertNothingPushed();
    }

    private function message(string $type, string $key, array $payload): OutboxMessage
    {
        return OutboxMessage::query()->create([
            'message_type' => $type,
            'deduplication_key' => $key,
            'payload' => $payload,
            'available_at' => now()->subMinute(),
        ]);
    }
}
