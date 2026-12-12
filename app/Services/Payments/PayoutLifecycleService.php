<?php

namespace App\Services\Payments;

use App\Models\Beneficiary;
use App\Models\LedgerAccount;
use App\Models\OutboxMessage;
use App\Models\PayoutTransfer;
use App\Models\User;
use App\Services\Ledger\LedgerPostingService;
use App\Services\Notifications\FinancialNotificationService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class PayoutLifecycleService
{
    public function __construct(private readonly LedgerPostingService $ledger) {}

    /** @return array{transfer: PayoutTransfer, created: bool} */
    public function requestPayout(User $user, Beneficiary $beneficiary, int $amountMinor, string $idempotencyKey): array
    {
        if (app()->environment('production')
            || ! str_starts_with((string) config('services.paystack.secret_key'), 'sk_test_')) {
            throw ValidationException::withMessages([
                'payout' => 'Payout requests are available only with Paystack Test mode until release approval.',
            ]);
        }

        try {
            return DB::transaction(function () use ($user, $beneficiary, $amountMinor, $idempotencyKey): array {
                $existing = PayoutTransfer::query()
                    ->where('user_id', $user->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    $this->assertSameIdempotentRequest($existing, $beneficiary, $amountMinor);

                    return ['transfer' => $existing, 'created' => false];
                }

                if ($beneficiary->user_id !== $user->id || $beneficiary->status !== 'active') {
                    throw ValidationException::withMessages([
                        'beneficiary' => 'Choose an active beneficiary that belongs to your account.',
                    ]);
                }

                if ($beneficiary->verification_status !== 'verified'
                    || $beneficiary->bank_account_verified_at === null
                    || $beneficiary->bank_code === null) {
                    throw ValidationException::withMessages([
                        'beneficiary' => 'Verify this beneficiary bank account before requesting a payout.',
                    ]);
                }

                if ($beneficiary->paystack_recipient_code === null
                    || $beneficiary->recipient_created_at === null) {
                    throw ValidationException::withMessages([
                        'beneficiary' => 'The verified beneficiary has not been registered with Paystack yet.',
                    ]);
                }

                $ledgerAccount = LedgerAccount::query()
                    ->where('account_key', 'beneficiary:'.$beneficiary->id.':payable:NGN')
                    ->lockForUpdate()
                    ->first();

                $balance = $ledgerAccount === null ? 0 : $this->ledger->balanceMinor($ledgerAccount);
                $reserved = (int) PayoutTransfer::query()
                    ->where('beneficiary_id', $beneficiary->id)
                    ->where(function ($query): void {
                        $query->whereIn('status', ['pending', 'unknown'])
                            ->orWhere(function ($processing): void {
                                $processing->where('status', 'processing')
                                    ->whereNull('in_flight_posted_at');
                            });
                    })
                    ->sum('amount_minor_units');

                if ($amountMinor < 1 || $amountMinor > $balance - $reserved) {
                    throw ValidationException::withMessages([
                        'amount' => 'The payout amount exceeds the available beneficiary payable balance.',
                    ]);
                }

                $transfer = PayoutTransfer::query()->create([
                    'user_id' => $user->id,
                    'beneficiary_id' => $beneficiary->id,
                    'beneficiary_account_hash' => hash_hmac('sha256', (string) $beneficiary->account_number, (string) config('app.key')),
                    'beneficiary_bank_code' => $beneficiary->bank_code,
                    'idempotency_key' => $idempotencyKey,
                    'provider_reference' => 'paysplit-'.Str::lower(Str::random(24)),
                    'amount_minor_units' => $amountMinor,
                    'currency' => 'NGN',
                    'status' => 'pending',
                    'recipient_code' => $beneficiary->paystack_recipient_code,
                ]);

                OutboxMessage::query()->firstOrCreate(
                    ['deduplication_key' => 'payout-transfer:'.$transfer->id],
                    [
                        'message_type' => 'payout_transfer.process',
                        'payload' => ['payout_transfer_id' => $transfer->id],
                        'available_at' => now(),
                    ],
                );

                return ['transfer' => $transfer, 'created' => true];
            });
        } catch (UniqueConstraintViolationException) {
            $existing = PayoutTransfer::query()
                ->where('user_id', $user->id)
                ->where('idempotency_key', $idempotencyKey)
                ->firstOrFail();
            $this->assertSameIdempotentRequest($existing, $beneficiary, $amountMinor);

            return ['transfer' => $existing, 'created' => false];
        }
    }

    /** @param array<string, mixed> $data */
    public function applyProviderStatus(PayoutTransfer $transfer, array $data, string $status): PayoutTransfer
    {
        $status = strtolower($status);

        if (! in_array($status, ['pending', 'processing', 'success', 'failed', 'reversed', 'otp', 'received', 'queued'], true)) {
            throw new RuntimeException('Paystack returned an unsupported payout status.');
        }

        if (($data['domain'] ?? null) !== 'test'
            || ! hash_equals($transfer->provider_reference, (string) ($data['reference'] ?? ''))
            || (int) ($data['amount'] ?? 0) !== $transfer->amount_minor_units
            || strtoupper((string) ($data['currency'] ?? '')) !== $transfer->currency) {
            throw new RuntimeException('Paystack payout response did not match this Test-mode transfer.');
        }

        return DB::transaction(function () use ($transfer, $data, $status): PayoutTransfer {
            $locked = PayoutTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === 'reversed' || ($locked->status === 'succeeded' && $status === 'failed')) {
                return $locked;
            }

            if ($locked->provider_transfer_code !== null
                && isset($data['transfer_code'])
                && ! hash_equals($locked->provider_transfer_code, (string) $data['transfer_code'])) {
                throw new RuntimeException('Paystack payout response contained a different transfer code.');
            }

            if ($locked->provider_transfer_id !== null
                && is_numeric($data['id'] ?? null)
                && ! hash_equals($locked->provider_transfer_id, (string) $data['id'])) {
                throw new RuntimeException('Paystack payout response contained a different transfer ID.');
            }

            $fields = [
                'provider_status' => $status,
                'provider_transfer_code' => is_string($data['transfer_code'] ?? null)
                    ? $data['transfer_code']
                    : $locked->provider_transfer_code,
                'provider_transfer_id' => is_numeric($data['id'] ?? null)
                    ? (string) $data['id']
                    : $locked->provider_transfer_id,
                'last_checked_at' => now(),
            ];

            if ($status === 'success') {
                $this->ledger->postPayoutSettlement($locked);
                $fields['status'] = 'succeeded';
                $fields['provider_processed_at'] = isset($data['transferred_at'])
                    ? now()->parse($data['transferred_at'])
                    : now();
                $fields['processing_started_at'] = null;
                $fields['failure_code'] = null;
                $fields['failure_reason'] = null;
            } elseif ($status === 'failed') {
                $this->ledger->releasePayoutInFlight($locked);
                $fields['status'] = 'failed';
                $fields['processing_started_at'] = null;
                $fields['failure_code'] = 'provider_failed';
                $fields['failure_reason'] = 'Paystack reported that the transfer failed.';
            } elseif ($status === 'reversed') {
                $this->ledger->reversePayoutSettlement($locked);
                $fields['status'] = 'reversed';
                $fields['processing_started_at'] = null;
                $fields['provider_processed_at'] = now();
                $fields['failure_code'] = 'provider_reversed';
                $fields['failure_reason'] = 'Paystack reported that the transfer was reversed.';
            } else {
                $this->ledger->postPayoutInFlight($locked);
                $fields['status'] = 'processing';
                $fields['processing_started_at'] = null;
            }

            $locked->forceFill($fields)->save();
            app(FinancialNotificationService::class)
                ->payoutStatusChanged($locked, $locked->status);

            return $locked;
        });
    }

    private function assertSameIdempotentRequest(PayoutTransfer $existing, Beneficiary $beneficiary, int $amountMinor): void
    {
        if ($existing->beneficiary_id !== $beneficiary->id || $existing->amount_minor_units !== $amountMinor) {
            abort(409, 'The idempotency key was already used for a different payout request.');
        }
    }
}
