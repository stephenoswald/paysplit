<?php

namespace App\Jobs;

use App\Contracts\Collections\CollectionAccountProvider;
use App\Contracts\Payments\PaymentGateway;
use App\Models\CollectionAccount;
use App\Models\CollectionOnboardingAttempt;
use App\Models\OutboxMessage;
use App\Models\PayoutTransfer;
use App\Models\ProviderWebhookEvent;
use App\Models\SalaryPayment;
use App\Services\Ledger\LedgerPostingService;
use App\Services\Notifications\FinancialNotificationService;
use App\Services\Payments\PayoutLifecycleService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

class ProcessPaystackWebhookEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public array $backoff = [10, 30, 60, 180];

    public function __construct(public readonly int $eventId)
    {
        $this->onQueue('payments');
    }

    public function handle(
        PaymentGateway $gateway,
        LedgerPostingService $ledger,
        CollectionAccountProvider $collections,
        ?PayoutLifecycleService $payouts = null,
    ): void {
        $event = ProviderWebhookEvent::query()->find($this->eventId);

        if ($event === null || in_array($event->processing_status, ['processed', 'ignored', 'unmatched', 'rejected'], true)) {
            return;
        }

        if (! is_array($event->payload)) {
            $event->update([
                'processing_status' => 'failed',
                'processing_error' => 'Webhook payload is unavailable for processing.',
            ]);

            return;
        }

        $event->update(['processing_status' => 'processing', 'processing_error' => null]);

        try {
            switch ($event->event_type) {
                case 'customeridentification.success':
                    $this->processIdentitySuccess($event, $collections);
                    break;
                case 'customeridentification.failed':
                    $this->processIdentityFailure($event);
                    break;
                case 'dedicatedaccount.assign.success':
                    $this->processAssignmentSuccess($event, $collections);
                    break;
                case 'dedicatedaccount.assign.failed':
                    $this->processAssignmentFailure($event);
                    break;
                case 'transfer.success':
                    $this->processTransferOutcome($event, $payouts ?? app(PayoutLifecycleService::class), 'success');
                    break;
                case 'transfer.failed':
                    $this->processTransferOutcome($event, $payouts ?? app(PayoutLifecycleService::class), 'failed');
                    break;
                case 'transfer.reversed':
                    $this->processTransferOutcome($event, $payouts ?? app(PayoutLifecycleService::class), 'reversed');
                    break;
                case 'charge.success':
                    $this->processChargeSuccess($event, $gateway, $ledger);
                    break;
                default:
                    $this->markIgnored($event);
                    break;
            }
        } catch (Throwable $exception) {
            $event->update([
                'processing_status' => 'failed',
                'processing_error' => 'Webhook processing failed and will be retried or reconciled.',
            ]);

            throw $exception;
        }
    }

    private function processIdentitySuccess(ProviderWebhookEvent $event, CollectionAccountProvider $collections): void
    {
        $data = $event->payload;
        $customer = is_array($data['customer'] ?? null) ? $data['customer'] : [];
        $collectionAccount = $this->findCollectionAccount(
            $data['customer_code'] ?? $customer['customer_code'] ?? null,
            $data['customer_id'] ?? $customer['id'] ?? null,
        );

        if ($collectionAccount === null) {
            $this->markUnmatched($event, 'Customer identity success did not match a local collection account.');

            return;
        }

        $confirmedAt = now();
        $collectionAccount->forceFill([
            'identity_validation_status' => 'verified',
            'identity_confirmation_source' => 'webhook',
            'identity_confirmed_at' => $confirmedAt,
            'last_reconciled_at' => $confirmedAt,
            'provider_customer_id' => is_numeric($data['customer_id'] ?? $customer['id'] ?? null)
                ? (int) ($data['customer_id'] ?? $customer['id'])
                : $collectionAccount->provider_customer_id,
            'status' => $collectionAccount->status === 'active' ? 'active' : 'pending_assignment',
        ])->save();

        if ($collectionAccount->status !== 'active') {
            OutboxMessage::query()->firstOrCreate(
                ['deduplication_key' => 'paystack-dva-assign:'.$collectionAccount->id],
                [
                    'message_type' => 'paystack_dva.assign',
                    'payload' => ['collection_account_id' => $collectionAccount->id],
                    'available_at' => now(),
                ],
            );
            CollectionOnboardingAttempt::query()
                ->where('collection_account_id', $collectionAccount->id)
                ->whereNotIn('status', ['completed', 'failed'])
                ->update(['status' => 'pending_assignment', 'failure_code' => null]);
        }

        $event->update(['processing_status' => 'processed', 'processed_at' => now()]);
    }

    private function processIdentityFailure(ProviderWebhookEvent $event): void
    {
        $data = $event->payload;
        $customer = is_array($data['customer'] ?? null) ? $data['customer'] : [];
        $collectionAccount = $this->findCollectionAccount(
            $data['customer_code'] ?? $customer['customer_code'] ?? null,
            $data['customer_id'] ?? $customer['id'] ?? null,
        );

        if ($collectionAccount === null) {
            $this->markUnmatched($event, 'Customer identity failure did not match a local collection account.');

            return;
        }

        $collectionAccount->update(['identity_validation_status' => 'failed', 'status' => 'failed']);
        CollectionOnboardingAttempt::query()
            ->where('collection_account_id', $collectionAccount->id)
            ->whereNotIn('status', ['completed', 'failed'])
            ->update(['status' => 'failed', 'failure_code' => 'identity_validation_failed']);
        $event->update(['processing_status' => 'processed', 'processed_at' => now()]);
    }

    private function processAssignmentSuccess(ProviderWebhookEvent $event, CollectionAccountProvider $collections): void
    {
        $data = $event->payload;
        $customer = is_array($data['customer'] ?? null) ? $data['customer'] : [];
        $payloadDva = is_array($data['dedicated_account'] ?? null) ? $data['dedicated_account'] : $data;
        $customerCode = $data['customer_code'] ?? $customer['customer_code'] ?? null;
        $customerId = $data['customer_id'] ?? $customer['id'] ?? null;
        $accountNumber = $payloadDva['account_number'] ?? null;
        $collectionAccount = $this->findCollectionAccount($customerCode, $customerId);

        if ($collectionAccount === null || $collectionAccount->identity_validation_status !== 'verified'
            || ! is_string($accountNumber) || ! preg_match('/^\d{10}$/', $accountNumber)) {
            $this->markUnmatched($event, 'DVA assignment event did not match an identity-verified collection account.');

            return;
        }

        $response = $collections->fetchCustomer($collectionAccount->provider_customer_code);
        $providerCustomer = $response['data'] ?? [];
        $providerDva = $providerCustomer['dedicated_account'] ?? null;

        if (($response['status'] ?? false) !== true
            || ($providerCustomer['customer_code'] ?? null) !== $collectionAccount->provider_customer_code
            || ($providerCustomer['domain'] ?? null) !== 'test'
            || ($providerCustomer['identified'] ?? false) !== true
            || ! is_array($providerDva)
            || ($providerDva['assigned'] ?? false) !== true
            || ($providerDva['active'] ?? false) !== true
            || ! hash_equals($accountNumber, (string) ($providerDva['account_number'] ?? ''))
            || strtoupper((string) ($providerDva['currency'] ?? '')) !== 'NGN') {
            throw new \RuntimeException('Paystack Fetch Customer did not confirm the DVA assignment webhook.');
        }

        $bank = is_array($providerDva['bank'] ?? null) ? $providerDva['bank'] : [];
        DB::transaction(function () use ($collectionAccount, $providerCustomer, $providerDva, $bank, $customerId, $event): void {
            $collectionAccount->forceFill([
                'provider_customer_id' => is_numeric($providerCustomer['id'] ?? $customerId)
                    ? (int) ($providerCustomer['id'] ?? $customerId)
                    : $collectionAccount->provider_customer_id,
                'provider_dedicated_account_id' => isset($providerDva['id']) ? (string) $providerDva['id'] : null,
                'account_number' => (string) $providerDva['account_number'],
                'account_name' => $providerDva['account_name'] ?? null,
                'bank_name' => $bank['name'] ?? null,
                'bank_slug' => $bank['slug'] ?? null,
                'currency' => 'NGN',
                'status' => 'active',
                'assigned_at' => $collectionAccount->assigned_at ?? now(),
                'assignment_started_at' => null,
                'dva_verified_at' => now(),
            ])->save();

            CollectionOnboardingAttempt::query()
                ->where('collection_account_id', $collectionAccount->id)
                ->where('status', 'pending_assignment')
                ->update(['status' => 'completed', 'completed_at' => now(), 'failure_code' => null]);
            $event->update(['processing_status' => 'processed', 'processed_at' => now()]);
        });
    }

    private function processAssignmentFailure(ProviderWebhookEvent $event): void
    {
        $data = $event->payload;
        $collectionAccount = $this->findCollectionAccount(
            $data['customer_code'] ?? null,
            $data['customer_id'] ?? null,
        );

        if ($collectionAccount === null) {
            $this->markUnmatched($event, 'DVA assignment failure did not match a local collection account.');

            return;
        }

        DB::transaction(function () use ($collectionAccount, $event): void {
            $collectionAccount->update(['status' => 'failed']);
            CollectionOnboardingAttempt::query()
                ->where('collection_account_id', $collectionAccount->id)
                ->where('status', 'pending_assignment')
                ->update(['status' => 'failed', 'failure_code' => 'dva_assignment_failed']);
            $event->update(['processing_status' => 'processed', 'processed_at' => now()]);
        });
    }

    private function processTransferOutcome(
        ProviderWebhookEvent $event,
        PayoutLifecycleService $payouts,
        string $status,
    ): void {
        $data = $event->payload;
        $reference = $data['reference'] ?? null;

        if (! is_string($reference) || $reference === '') {
            $this->markUnmatched($event, 'Transfer outcome did not include a provider reference.');

            return;
        }

        $transfer = PayoutTransfer::query()->where('provider_reference', $reference)->first();

        if ($transfer === null) {
            $this->markUnmatched($event, 'Transfer outcome did not match a local payout transfer.');

            return;
        }

        $payouts->applyProviderStatus($transfer, $data, $status);
        $event->update(['processing_status' => 'processed', 'processed_at' => now()]);
    }

    private function processChargeSuccess(ProviderWebhookEvent $event, PaymentGateway $gateway, LedgerPostingService $ledger): void
    {
        $data = $event->payload;
        $authorization = is_array($data['authorization'] ?? null) ? $data['authorization'] : [];
        $customer = is_array($data['customer'] ?? null) ? $data['customer'] : [];
        $customerCode = $data['customer_code'] ?? $customer['customer_code'] ?? null;
        $customerId = $data['customer_id'] ?? $customer['id'] ?? null;
        $accountNumber = $authorization['receiver_bank_account_number'] ?? null;
        $reference = $data['reference'] ?? null;
        $transactionId = $data['id'] ?? null;
        $amount = $data['amount'] ?? null;
        $currency = strtoupper((string) ($data['currency'] ?? ''));

        if (($authorization['channel'] ?? null) !== 'dedicated_nuban') {
            $this->markIgnored($event);

            return;
        }

        if (! is_string($reference) || $reference === '' || ! is_numeric($transactionId)
            || ! is_int($amount) || $amount < 1 || $currency !== 'NGN') {
            $this->markUnmatched($event, 'DVA charge event is missing required transaction fields.');

            return;
        }

        $collectionAccount = $this->findCollectionAccount($customerCode, $customerId, $accountNumber);

        if ($collectionAccount === null || $collectionAccount->status !== 'active') {
            $this->markUnmatched($event, 'DVA charge event did not match an active PaySplit collection account.');

            return;
        }

        $verification = $gateway->verifyTransaction($reference);
        $verified = $verification['data'] ?? [];

        if (($verification['status'] ?? false) !== true
            || ($verified['status'] ?? null) !== 'success'
            || ! hash_equals($reference, (string) ($verified['reference'] ?? ''))
            || (int) ($verified['amount'] ?? 0) !== $amount
            || strtoupper((string) ($verified['currency'] ?? '')) !== $currency
            || (isset($verified['id']) && (string) $verified['id'] !== (string) $transactionId)) {
            $this->markRejected($event, 'Provider verification did not match the signed webhook transaction.');

            return;
        }

        $verifiedCustomerId = data_get($verified, 'customer.id') ?? $verified['customer_id'] ?? null;

        if ($verifiedCustomerId !== null && $collectionAccount->provider_customer_id !== null
            && (string) $verifiedCustomerId !== (string) $collectionAccount->provider_customer_id) {
            $this->markRejected($event, 'Verified transaction customer does not match the collection account owner.');

            return;
        }

        $paidAt = $verified['paid_at'] ?? $verified['created_at'] ?? $data['paid_at'] ?? now();

        DB::transaction(function () use ($collectionAccount, $event, $transactionId, $reference, $amount, $currency, $authorization, $paidAt, $data, $ledger): void {
            $existing = SalaryPayment::query()
                ->where('provider', 'paystack')
                ->where(function ($query) use ($transactionId, $reference): void {
                    $query->where('provider_transaction_id', (string) $transactionId)
                        ->orWhere('provider_reference', $reference);
                })
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                $matches = $existing->user_id === $collectionAccount->user_id
                    && $existing->collection_account_id === $collectionAccount->id
                    && $existing->amount_minor_units === $amount
                    && $existing->currency === $currency;

                if (! $matches) {
                    $this->markRejected($event, 'A provider reference already exists with different payment details.');

                    return;
                }

                OutboxMessage::query()->firstOrCreate(['deduplication_key' => 'salary-split:'.$existing->id], ['message_type' => 'salary_split.execute', 'payload' => ['salary_payment_id' => $existing->id], 'available_at' => now()]);
                $ledger->postSalaryPayment($existing);
                app(FinancialNotificationService::class)->salaryConfirmed($existing);
                $event->update(['processing_status' => 'processed', 'processed_at' => now()]);

                return;
            }

            $payment = SalaryPayment::query()->create([
                'user_id' => $collectionAccount->user_id,
                'collection_account_id' => $collectionAccount->id,
                'provider' => 'paystack',
                'provider_transaction_id' => (string) $transactionId,
                'provider_reference' => $reference,
                'amount_minor_units' => $amount,
                'currency' => $currency,
                'status' => 'confirmed',
                'channel' => $authorization['channel'] ?? null,
                'provider_payload_hash' => hash('sha256', json_encode($data, JSON_THROW_ON_ERROR)),
                'paid_at' => Carbon::parse($paidAt),
                'confirmed_at' => now(),
            ]);
            $ledger->postSalaryPayment($payment);
            app(FinancialNotificationService::class)->salaryConfirmed($payment);
            OutboxMessage::query()->firstOrCreate(['deduplication_key' => 'salary-split:'.$payment->id], ['message_type' => 'salary_split.execute', 'payload' => ['salary_payment_id' => $payment->id], 'available_at' => now()]);

            $event->update(['processing_status' => 'processed', 'processed_at' => now()]);
        });
    }

    private function findCollectionAccount(
        mixed $customerCode,
        mixed $customerId,
        mixed $accountNumber = null,
    ): ?CollectionAccount {
        $accountHash = is_string($accountNumber) && preg_match('/^\d{10}$/', $accountNumber)
            ? hash_hmac('sha256', $accountNumber, (string) config('app.key'))
            : null;
        $hasCustomerCode = is_string($customerCode) && $customerCode !== '';
        $hasCustomerId = is_numeric($customerId);
        $hasAccountNumber = $accountHash !== null;

        if (! $hasCustomerCode && ! $hasCustomerId && ! $hasAccountNumber) {
            return null;
        }

        $query = CollectionAccount::query()->where('provider', 'paystack');

        if ($hasCustomerCode) {
            $query->where('provider_customer_code', $customerCode);
        }

        if ($hasCustomerId) {
            $query->where('provider_customer_id', (int) $customerId);
        }

        if ($hasAccountNumber) {
            $query->where('account_number_hash', $accountHash);
        }

        return $query->first();
    }

    private function markIgnored(ProviderWebhookEvent $event): void
    {
        $event->update(['processing_status' => 'ignored', 'processed_at' => now()]);
    }

    private function markUnmatched(ProviderWebhookEvent $event, string $reason): void
    {
        $event->update([
            'processing_status' => 'unmatched',
            'processing_error' => $reason,
            'processed_at' => now(),
        ]);
    }

    private function markRejected(ProviderWebhookEvent $event, string $reason): void
    {
        $event->update([
            'processing_status' => 'rejected',
            'processing_error' => $reason,
            'processed_at' => now(),
        ]);
    }
}
