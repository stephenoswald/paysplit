<?php

namespace App\Console\Commands;

use App\Contracts\Collections\CollectionAccountProvider;
use App\Models\CollectionAccount;
use App\Models\CollectionOnboardingAttempt;
use App\Models\OutboxMessage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class ReconcilePaystackCustomerIdentity extends Command
{
    protected $signature = 'paystack:customer:reconcile-identity {collectionAccountId : Local collection account ID}';

    protected $description = 'Reconcile a pending Paystack customer identity from Fetch Customer in local Test mode.';

    public function handle(CollectionAccountProvider $provider): int
    {
        if (! app()->environment(['local', 'testing']) || ! str_starts_with((string) config('services.paystack.secret_key'), 'sk_test_')) {
            $this->components->error('Refusing to run: identity reconciliation requires non-production Test mode.');

            return self::FAILURE;
        }

        $account = CollectionAccount::query()
            ->where('provider', 'paystack')
            ->find($this->argument('collectionAccountId'));

        if ($account === null) {
            $this->components->error('Collection account was not found.');

            return self::FAILURE;
        }

        if ($account->identity_validation_status === 'verified') {
            $this->components->info('Identity is already confirmed; no provider response was changed.');

            return self::SUCCESS;
        }

        if ($account->identity_validation_status !== 'submitted') {
            $this->components->error('Only a submitted identity validation can be reconciled.');

            return self::FAILURE;
        }

        try {
            $response = $provider->fetchCustomer($account->provider_customer_code);
            $customer = $response['data'] ?? [];

            if (($response['status'] ?? false) !== true
                || ($customer['customer_code'] ?? null) !== $account->provider_customer_code
                || ($customer['domain'] ?? null) !== 'test') {
                throw new RuntimeException('Paystack customer response did not match the local customer.');
            }

            if (($customer['identified'] ?? false) !== true) {
                $account->forceFill(['last_reconciled_at' => now()])->save();
                $this->components->warn('Paystack has not confirmed the customer identity. The collection account remains pending.');

                return self::SUCCESS;
            }

            DB::transaction(function () use ($account, $customer): void {
                $locked = CollectionAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
                $confirmedAt = now();
                $locked->forceFill([
                    'provider_customer_id' => is_numeric($customer['id'] ?? null)
                        ? (int) $customer['id']
                        : $locked->provider_customer_id,
                    'identity_validation_status' => 'verified',
                    'identity_confirmation_source' => 'customer_fetch',
                    'identity_confirmed_at' => $confirmedAt,
                    'last_reconciled_at' => $confirmedAt,
                    'status' => $locked->status === 'active' ? 'active' : 'pending_assignment',
                ])->save();

                if ($locked->status !== 'active') {
                    OutboxMessage::query()->firstOrCreate(
                        ['deduplication_key' => 'paystack-dva-assign:'.$locked->id],
                        [
                            'message_type' => 'paystack_dva.assign',
                            'payload' => ['collection_account_id' => $locked->id],
                            'available_at' => now(),
                        ],
                    );
                    CollectionOnboardingAttempt::query()
                        ->where('collection_account_id', $locked->id)
                        ->whereNotIn('status', ['completed', 'failed'])
                        ->update(['status' => 'pending_assignment', 'failure_code' => null]);
                }
            });
            $this->components->success('Paystack Fetch Customer confirmed identity. DVA assignment was queued separately.');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            report($exception);
            $this->components->error('Paystack identity reconciliation failed; local identity status was not verified.');

            return self::FAILURE;
        }
    }
}
