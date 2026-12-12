<?php

namespace App\Console\Commands;

use App\Jobs\AssignPaystackDedicatedAccount;
use App\Jobs\ExecuteSalarySplitJob;
use App\Jobs\ProcessPayoutTransfer;
use App\Jobs\ProcessPaystackWebhookEvent;
use App\Models\OutboxMessage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class DispatchOutboxMessages extends Command
{
    protected $signature = 'outbox:dispatch {--limit=100}';

    protected $description = 'Claim and dispatch due durable application outbox messages';

    public function handle(): int
    {
        $limit = max(1, min(500, (int) $this->option('limit')));
        $leaseExpiredAt = now()->subMinutes(5);

        $claims = DB::transaction(function () use ($limit, $leaseExpiredAt): array {
            $messages = OutboxMessage::query()
                ->whereNull('dispatched_at')
                ->where('available_at', '<=', now())
                ->where(function ($query) use ($leaseExpiredAt): void {
                    $query->whereNull('claimed_at')
                        ->orWhere('claimed_at', '<=', $leaseExpiredAt);
                })
                ->orderBy('id')
                ->limit($limit)
                ->lockForUpdate()
                ->get();

            $claims = [];

            foreach ($messages as $message) {
                $token = (string) Str::uuid();
                $message->forceFill([
                    'claimed_at' => now(),
                    'claim_token' => $token,
                ])->save();

                $claims[] = ['id' => $message->id, 'token' => $token];
            }

            return $claims;
        });

        $dispatched = 0;

        foreach ($claims as $claim) {
            $message = OutboxMessage::query()
                ->whereKey($claim['id'])
                ->where('claim_token', $claim['token'])
                ->first();

            if ($message === null) {
                continue;
            }

            try {
                $payload = $message->payload;

                match ($message->message_type) {
                    'paystack_webhook.process' => ProcessPaystackWebhookEvent::dispatch((int) $payload['event_id']),
                    'paystack_dva.assign' => AssignPaystackDedicatedAccount::dispatch((int) $payload['collection_account_id']),
                    'payout_transfer.process' => ProcessPayoutTransfer::dispatch((int) $payload['payout_transfer_id']),
                    'salary_split.execute' => ExecuteSalarySplitJob::dispatch((int) $payload['salary_payment_id']),
                    default => throw new \UnexpectedValueException('Unsupported outbox message type.'),
                };

                $message->newQuery()
                    ->whereKey($message->id)
                    ->where('claim_token', $claim['token'])
                    ->update([
                        'attempts' => $message->attempts + 1,
                        'dispatched_at' => now(),
                        'claimed_at' => null,
                        'claim_token' => null,
                        'last_error' => null,
                        'updated_at' => now(),
                    ]);

                $dispatched++;
            } catch (Throwable $exception) {
                $message->newQuery()
                    ->whereKey($message->id)
                    ->where('claim_token', $claim['token'])
                    ->update([
                        'attempts' => $message->attempts + 1,
                        'available_at' => now()->addSeconds(min(3600, 10 * (2 ** min(8, $message->attempts)))),
                        'claimed_at' => null,
                        'claim_token' => null,
                        'last_error' => 'Outbox dispatch failed: '.class_basename($exception),
                        'updated_at' => now(),
                    ]);

                report($exception);
            }
        }

        $this->info("Dispatched {$dispatched} outbox message(s).");

        return self::SUCCESS;
    }
}
