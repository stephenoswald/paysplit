<?php

namespace App\Jobs;

use App\Contracts\Payments\TransferProvider;
use App\Models\Beneficiary;
use App\Models\OutboxMessage;
use App\Models\PayoutTransfer;
use App\Services\Ledger\LedgerPostingService;
use App\Services\Payments\PayoutLifecycleService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class ProcessPayoutTransfer implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public array $backoff = [30, 60, 120, 300];

    public function __construct(public readonly int $payoutTransferId)
    {
        $this->onQueue('payments');
    }

    public function handle(
        TransferProvider $provider,
        PayoutLifecycleService $payouts,
        LedgerPostingService $ledger,
    ): void {
        $claim = DB::transaction(function (): ?array {
            $transfer = PayoutTransfer::query()->whereKey($this->payoutTransferId)->lockForUpdate()->first();

            if ($transfer === null || in_array($transfer->status, ['succeeded', 'failed', 'reversed'], true)) {
                return null;
            }

            $leaseIsActive = $transfer->status === 'processing'
                && $transfer->processing_started_at !== null
                && $transfer->processing_started_at->gt(now()->subMinutes(2));

            if ($leaseIsActive) {
                return null;
            }

            $mustVerify = $transfer->attempts > 0 || in_array($transfer->status, ['unknown', 'processing'], true);
            $transfer->forceFill([
                'status' => 'processing',
                'processing_started_at' => now(),
                'attempts' => $transfer->attempts + 1,
            ])->save();

            return ['transfer' => $transfer->fresh(['beneficiary']), 'must_verify' => $mustVerify];
        });

        if ($claim === null) {
            return;
        }

        /** @var PayoutTransfer $transfer */
        $transfer = $claim['transfer'];
        /** @var Beneficiary|null $beneficiary */
        $beneficiary = $transfer->beneficiary;

        if (! $this->beneficiarySnapshotIsValid($transfer, $beneficiary)) {
            $this->markFailed($transfer, 'beneficiary_changed', 'Beneficiary bank details changed after the payout was requested.');

            return;
        }

        if ($claim['must_verify']) {
            try {
                $verified = $provider->verifyTransfer($transfer->provider_reference);
                $providerData = $this->validatedProviderData($transfer, $verified);
                $providerStatus = strtolower((string) ($providerData['status'] ?? ''));

                $payouts->applyProviderStatus($transfer, $providerData, $providerStatus);

                if (in_array($providerStatus, ['success', 'failed', 'reversed'], true)) {
                    return;
                }

                $this->scheduleCheck($transfer->fresh());

                return;
            } catch (RequestException $exception) {
                if ($exception->response->status() !== 404) {
                    $this->markUnknown($transfer);

                    return;
                }
            } catch (Throwable) {
                $this->markUnknown($transfer);

                return;
            }
        }

        try {
            $response = $provider->initiateTransfer(
                $transfer->amount_minor_units,
                (string) $transfer->recipient_code,
                $transfer->provider_reference,
                'PaySplit beneficiary payout',
            );
            $providerData = $this->validatedProviderData($transfer, $response);
            $providerStatus = strtolower((string) ($providerData['status'] ?? ''));

            if ($providerStatus === 'success') {
                $verification = $provider->verifyTransfer($transfer->provider_reference);
                $providerData = $this->validatedProviderData($transfer, $verification);
                $providerStatus = strtolower((string) ($providerData['status'] ?? ''));
            }

            $payouts->applyProviderStatus($transfer, $providerData, $providerStatus);

            if (! in_array($providerStatus, ['success', 'failed', 'reversed'], true)) {
                $this->scheduleCheck($transfer->fresh());
            }
        } catch (RequestException $exception) {
            $status = $exception->response->status();

            if ($status >= 400 && $status < 500 && ! in_array($status, [408, 429], true)) {
                $this->markFailed($transfer, 'provider_rejected', 'Paystack rejected the transfer request.');
            } else {
                $this->markUnknown($transfer);
            }
        } catch (Throwable) {
            $this->markUnknown($transfer);
        }
    }

    /** @param array<string, mixed> $response
     * @return array<string, mixed>
     */
    private function validatedProviderData(PayoutTransfer $transfer, array $response): array
    {
        $data = $response['data'] ?? [];

        if (($response['status'] ?? false) !== true || ! is_array($data)
            || ($data['domain'] ?? null) !== 'test'
            || ! hash_equals($transfer->provider_reference, (string) ($data['reference'] ?? ''))
            || (int) ($data['amount'] ?? 0) !== $transfer->amount_minor_units
            || strtoupper((string) ($data['currency'] ?? '')) !== $transfer->currency
            || ! is_string($data['status'] ?? null)) {
            throw new RuntimeException('Paystack transfer response did not match the requested Test-mode payout.');
        }

        return $data;
    }

    private function beneficiarySnapshotIsValid(PayoutTransfer $transfer, ?Beneficiary $beneficiary): bool
    {
        if ($beneficiary === null || $beneficiary->status !== 'active'
            || $beneficiary->verification_status !== 'verified'
            || $beneficiary->bank_account_verified_at === null
            || $beneficiary->recipient_created_at === null
            || $beneficiary->paystack_recipient_code === null
            || $beneficiary->paystack_recipient_code !== $transfer->recipient_code
            || $beneficiary->bank_code !== $transfer->beneficiary_bank_code) {
            return false;
        }

        return hash_equals(
            $transfer->beneficiary_account_hash,
            hash_hmac('sha256', (string) $beneficiary->account_number, (string) config('app.key')),
        );
    }

    private function markFailed(PayoutTransfer $transfer, string $code, string $reason): void
    {
        DB::transaction(function () use ($transfer, $code, $reason): void {
            $locked = PayoutTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === 'succeeded' || $locked->status === 'reversed') {
                return;
            }

            $locked->forceFill([
                'status' => 'failed',
                'processing_started_at' => null,
                'failure_code' => $code,
                'failure_reason' => $reason,
                'last_checked_at' => now(),
            ])->save();
        });
    }

    private function markUnknown(PayoutTransfer $transfer): void
    {
        DB::transaction(function () use ($transfer): void {
            $locked = PayoutTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, ['succeeded', 'failed', 'reversed'], true)) {
                $locked->forceFill([
                    'status' => 'unknown',
                    'processing_started_at' => null,
                    'last_checked_at' => now(),
                ])->save();
            }
        });

        $this->scheduleCheck($transfer->fresh());
    }

    private function scheduleCheck(PayoutTransfer $transfer): void
    {
        if (in_array($transfer->status, ['succeeded', 'failed', 'reversed'], true)) {
            return;
        }

        OutboxMessage::query()->firstOrCreate(
            ['deduplication_key' => 'payout-transfer-check:'.$transfer->id.':'.$transfer->attempts],
            [
                'message_type' => 'payout_transfer.process',
                'payload' => ['payout_transfer_id' => $transfer->id],
                'available_at' => now()->addSeconds(30),
            ],
        );
    }
}
