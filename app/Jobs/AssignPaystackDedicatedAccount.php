<?php

namespace App\Jobs;

use App\Contracts\Collections\CollectionAccountProvider;
use App\Models\CollectionAccount;
use App\Models\CollectionOnboardingAttempt;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;
use Throwable;

class AssignPaystackDedicatedAccount implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public array $backoff = [130, 260, 600, 1200];

    public function __construct(public readonly int $collectionAccountId)
    {
        $this->onQueue('payments');
    }

    public function handle(CollectionAccountProvider $provider): void
    {
        $account = CollectionAccount::query()->find($this->collectionAccountId);

        if ($account === null || $account->identity_validation_status !== 'verified'
            || $account->status === 'active') {
            return;
        }

        $leaseExpired = $account->status === 'assignment_in_progress'
            && $account->assignment_started_at?->lt(now()->subMinutes(2));

        if ($account->status !== 'pending_assignment' && ! $leaseExpired) {
            return;
        }

        $claimed = CollectionAccount::query()
            ->whereKey($account->id)
            ->where('identity_validation_status', 'verified')
            ->where(function ($query): void {
                $query->where('status', 'pending_assignment')
                    ->orWhere(function ($stale): void {
                        $stale->where('status', 'assignment_in_progress')
                            ->where('assignment_started_at', '<', now()->subMinutes(2));
                    });
            })
            ->update(['status' => 'assignment_in_progress', 'assignment_started_at' => now()]);

        if ($claimed !== 1) {
            return;
        }

        $account->refresh();

        try {
            $customer = $this->fetchVerifiedCustomer($provider, $account);
            $dva = $customer['dedicated_account'] ?? null;

            if (! $this->isAssignedDva($dva)) {
                $provider->assignDedicatedAccount($account->provider_customer_code, 'test-bank');
                $customer = $this->fetchVerifiedCustomer($provider, $account);
                $dva = $customer['dedicated_account'] ?? null;
            }

            if (! $this->isAssignedDva($dva)) {
                throw new RuntimeException('Paystack has not confirmed an active assigned DVA for this customer.');
            }

            $bank = $dva['bank'] ?? [];
            $account->forceFill([
                'provider_customer_id' => is_numeric($customer['id'] ?? null)
                    ? (int) $customer['id']
                    : $account->provider_customer_id,
                'provider_dedicated_account_id' => isset($dva['id']) ? (string) $dva['id'] : null,
                'account_number' => (string) $dva['account_number'],
                'account_name' => $dva['account_name'] ?? null,
                'bank_name' => $bank['name'] ?? null,
                'bank_slug' => $bank['slug'] ?? null,
                'currency' => 'NGN',
                'status' => 'active',
                'assigned_at' => $account->assigned_at ?? now(),
                'assignment_started_at' => null,
                'dva_verified_at' => now(),
            ])->save();
            CollectionOnboardingAttempt::query()
                ->where('collection_account_id', $account->id)
                ->where('status', 'pending_assignment')
                ->update(['status' => 'completed', 'completed_at' => now(), 'failure_code' => null]);
        } catch (RequestException $exception) {
            if ($exception->response->status() === 403) {
                $account->forceFill([
                    'status' => 'failed',
                    'assignment_started_at' => null,
                ])->save();
                CollectionOnboardingAttempt::query()
                    ->where('collection_account_id', $account->id)
                    ->where('status', 'pending_assignment')
                    ->update(['status' => 'failed', 'failure_code' => 'dva_not_available']);

                return;
            }

            // Keep the claim during the lease. A retry re-fetches Paystack first,
            // which recovers uncertain requests without blindly issuing another DVA.
            throw $exception;
        } catch (Throwable $exception) {
            throw $exception;
        }
    }

    /** @return array<string, mixed> */
    private function fetchVerifiedCustomer(CollectionAccountProvider $provider, CollectionAccount $account): array
    {
        $response = $provider->fetchCustomer($account->provider_customer_code);
        $customer = $response['data'] ?? [];

        if (($response['status'] ?? false) !== true
            || ($customer['customer_code'] ?? null) !== $account->provider_customer_code
            || ($customer['domain'] ?? null) !== 'test'
            || ($customer['identified'] ?? false) !== true) {
            throw new RuntimeException('Paystack has not confirmed this customer identity.');
        }

        return $customer;
    }

    private function isAssignedDva(mixed $dva): bool
    {
        return is_array($dva)
            && ($dva['assigned'] ?? false) === true
            && ($dva['active'] ?? false) === true
            && preg_match('/^\d{10}$/', (string) ($dva['account_number'] ?? '')) === 1
            && strtoupper((string) ($dva['currency'] ?? '')) === 'NGN';
    }
}
