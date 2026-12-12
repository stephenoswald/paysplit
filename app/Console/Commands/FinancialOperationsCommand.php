<?php

namespace App\Console\Commands;

use App\Models\OutboxMessage;
use App\Models\ProviderWebhookEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

class FinancialOperationsCommand extends Command
{
    protected $signature = 'financial:inspect
        {kind=summary : summary, outbox, or webhook}
        {id? : Optional record ID for a focused inspection}
        {--replay : Replay an eligible record when an ID is supplied}
        {--confirm : Required confirmation for replay}';

    protected $description = 'Inspect financial queue records and explicitly replay eligible work';

    public function handle(): int
    {
        $kind = (string) $this->argument('kind');
        $id = $this->argument('id');

        if (! in_array($kind, ['summary', 'outbox', 'webhook'], true)) {
            $this->error('Kind must be summary, outbox, or webhook.');

            return self::INVALID;
        }

        if ($this->option('replay')) {
            if (! $id || ! $this->option('confirm') || $kind === 'summary') {
                $this->error('Replay requires kind, ID, --replay, and --confirm.');

                return self::INVALID;
            }

            return $kind === 'outbox'
                ? $this->replayOutbox((int) $id)
                : $this->replayWebhook((int) $id);
        }

        if ($id) {
            return $kind === 'outbox'
                ? $this->inspectOutbox((int) $id)
                : ($kind === 'webhook' ? $this->inspectWebhook((int) $id) : self::INVALID);
        }

        return $kind === 'outbox'
            ? $this->listOutbox()
            : ($kind === 'webhook' ? $this->listWebhooks() : $this->summary());
    }

    private function summary(): int
    {
        $staleBefore = now()->subMinutes(10);
        $staleClaimsBefore = now()->subMinutes(5);

        $metrics = [
            'due_outbox' => OutboxMessage::query()->whereNull('dispatched_at')->where('available_at', '<=', now())->count(),
            'stale_outbox_claims' => OutboxMessage::query()->whereNotNull('claimed_at')->where('claimed_at', '<=', $staleClaimsBefore)->count(),
            'failed_or_unmatched_webhooks' => ProviderWebhookEvent::query()->whereIn('processing_status', ['failed', 'unmatched'])->count(),
            'stale_webhooks' => ProviderWebhookEvent::query()->where('processing_status', 'processing')->where('updated_at', '<=', $staleBefore)->count(),
            'queued_jobs' => Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0,
            'failed_jobs' => Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0,
        ];

        $this->table(['Metric', 'Count'], collect($metrics)->map(fn ($count, $metric): array => [$metric, $count])->values());
        $limits = (array) config('operations.alert_thresholds', []);
        $alerts = [];

        foreach ($metrics as $metric => $count) {
            $limit = (int) ($limits[$metric] ?? PHP_INT_MAX);

            if ($count > $limit) {
                $alerts[] = "{$metric}={$count} exceeds {$limit}";
            }
        }

        if ($alerts !== []) {
            $message = 'Financial operations threshold exceeded: '.implode('; ', $alerts);
            report(new RuntimeException($message));
            $this->error($message);

            return self::FAILURE;
        }

        $this->info('All configured financial operations thresholds are within limits.');

        return self::SUCCESS;
    }

    private function listOutbox(): int
    {
        $rows = OutboxMessage::query()->latest('id')->limit(100)->get([
            'id', 'message_type', 'attempts', 'available_at', 'claimed_at', 'dispatched_at', 'last_error',
        ]);

        $this->table(
            ['ID', 'Type', 'Attempts', 'Available', 'Claimed', 'Dispatched', 'Last error'],
            $rows->map(fn (OutboxMessage $row): array => [
                $row->id,
                $row->message_type,
                $row->attempts,
                $row->available_at?->toISOString(),
                $row->claimed_at?->toISOString(),
                $row->dispatched_at?->toISOString(),
                $row->last_error,
            ])->all(),
        );

        return self::SUCCESS;
    }

    private function listWebhooks(): int
    {
        $rows = ProviderWebhookEvent::query()->latest('id')->limit(100)->get([
            'id', 'provider', 'event_type', 'resource_reference', 'processing_status', 'received_at', 'processed_at', 'processing_error',
        ]);

        $this->table(
            ['ID', 'Provider', 'Event', 'Reference', 'Status', 'Received', 'Processed', 'Error'],
            $rows->map(fn (ProviderWebhookEvent $row): array => [
                $row->id,
                $row->provider,
                $row->event_type,
                $row->resource_reference,
                $row->processing_status,
                $row->received_at?->toISOString(),
                $row->processed_at?->toISOString(),
                $row->processing_error,
            ])->all(),
        );

        return self::SUCCESS;
    }

    private function inspectOutbox(int $id): int
    {
        $row = OutboxMessage::query()->find($id);

        if (! $row) {
            $this->error('Outbox record not found.');

            return self::FAILURE;
        }

        $this->table(['Field', 'Value'], [
            ['id', $row->id],
            ['message_type', $row->message_type],
            ['deduplication_key', $row->deduplication_key],
            ['attempts', $row->attempts],
            ['available_at', $row->available_at?->toISOString()],
            ['claimed_at', $row->claimed_at?->toISOString()],
            ['dispatched_at', $row->dispatched_at?->toISOString()],
            ['last_error', $row->last_error],
        ]);

        return self::SUCCESS;
    }

    private function inspectWebhook(int $id): int
    {
        $row = ProviderWebhookEvent::query()->find($id);

        if (! $row) {
            $this->error('Webhook record not found.');

            return self::FAILURE;
        }

        $this->table(['Field', 'Value'], [
            ['id', $row->id],
            ['provider', $row->provider],
            ['event_type', $row->event_type],
            ['resource_reference', $row->resource_reference],
            ['processing_status', $row->processing_status],
            ['received_at', $row->received_at?->toISOString()],
            ['processed_at', $row->processed_at?->toISOString()],
            ['processing_error', $row->processing_error],
        ]);
        $this->line('Encrypted event payload is deliberately omitted.');

        return self::SUCCESS;
    }

    private function replayOutbox(int $id): int
    {
        $replayed = DB::transaction(function () use ($id): bool {
            $row = OutboxMessage::query()->whereKey($id)->lockForUpdate()->first();

            if (! $row || ($row->claimed_at && $row->claimed_at->gt(now()->subMinutes(5)))) {
                return false;
            }

            $row->forceFill([
                'available_at' => now(),
                'dispatched_at' => null,
                'claimed_at' => null,
                'claim_token' => null,
                'last_error' => 'Manually replayed by an authorized console operator.',
            ])->save();

            return true;
        });

        if (! $replayed) {
            $this->error('Outbox record was not found or still has an active claim.');

            return self::FAILURE;
        }

        $this->warn('Outbox record reset for dispatch. Downstream handlers must remain idempotent.');

        return self::SUCCESS;
    }

    private function replayWebhook(int $id): int
    {
        $replayed = DB::transaction(function () use ($id): bool {
            $row = ProviderWebhookEvent::query()->whereKey($id)->lockForUpdate()->first();

            if (! $row || $row->provider !== 'paystack'
                || ! in_array($row->processing_status, ['failed', 'unmatched'], true)
                || ! is_array($row->payload)) {
                return false;
            }

            $row->forceFill([
                'processing_status' => 'received',
                'processing_error' => null,
                'processed_at' => null,
            ])->save();

            $key = 'paystack-webhook-replay:'.$row->id.':'.Str::uuid();
            OutboxMessage::query()->create([
                'message_type' => 'paystack_webhook.process',
                'deduplication_key' => $key,
                'payload' => ['event_id' => $row->id],
                'available_at' => now(),
            ]);

            return true;
        });

        if (! $replayed) {
            $this->error('Webhook record is ineligible. Only failed or unmatched Paystack records with retained payloads can be replayed.');

            return self::FAILURE;
        }

        $this->warn('Webhook event queued for replay; review the recorded provider data before replaying.');

        return self::SUCCESS;
    }
}
