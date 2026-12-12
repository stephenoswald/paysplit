<?php

namespace App\Services\Collections;

use App\Contracts\Collections\CollectionAccountProvider;
use App\Models\CollectionAccount;
use App\Models\CollectionOnboardingAttempt;
use App\Models\OutboxMessage;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class CollectionAccountOnboardingService
{
    /**
     * @param  array{first_name:string,last_name:string,phone:string,account_number:string,bvn:string,bank_code:string}  $identity
     * @return array{attempt: CollectionOnboardingAttempt, account: ?CollectionAccount}
     */
    public function begin(
        User $user,
        string $idempotencyKey,
        array $identity,
        CollectionAccountProvider $provider,
    ): array {
        $this->assertTestMode();
        $this->validateIdentity($identity);
        $payloadHash = hash_hmac('sha256', json_encode($identity, JSON_THROW_ON_ERROR), (string) config('app.key'));

        try {
            $attempt = DB::transaction(function () use ($user, $idempotencyKey, $payloadHash): CollectionOnboardingAttempt {
                User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

                $existing = CollectionOnboardingAttempt::query()
                    ->where('user_id', $user->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    if (! hash_equals($existing->identity_payload_hash, $payloadHash)) {
                        throw ValidationException::withMessages([
                            'idempotency_key' => 'This key was already used with different identity details.',
                        ]);
                    }

                    return $existing;
                }

                $activeAttempt = CollectionOnboardingAttempt::query()
                    ->where('user_id', $user->id)
                    ->whereNotIn('status', ['failed', 'completed'])
                    ->latest('id')
                    ->lockForUpdate()
                    ->first();

                if ($activeAttempt !== null) {
                    if (hash_equals($activeAttempt->identity_payload_hash, $payloadHash)) {
                        return $activeAttempt;
                    }

                    throw ValidationException::withMessages([
                        'onboarding' => 'An identity verification request is already in progress.',
                    ]);
                }

                return CollectionOnboardingAttempt::query()->create([
                    'user_id' => $user->id,
                    'idempotency_key' => $idempotencyKey,
                    'identity_payload_hash' => $payloadHash,
                    'status' => 'pending_customer_creation',
                    'identity_consent_at' => now(),
                    'identity_notice_version' => (string) config('services.paystack.identity_notice_version', 'test-identity-notice-v1'),
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            $attempt = CollectionOnboardingAttempt::query()
                ->where('user_id', $user->id)
                ->where('idempotency_key', $idempotencyKey)
                ->firstOrFail();

            if (! hash_equals($attempt->identity_payload_hash, $payloadHash)) {
                throw ValidationException::withMessages([
                    'idempotency_key' => 'This key was already used with different identity details.',
                ]);
            }
        }

        if (in_array($attempt->status, ['failed', 'completed', 'pending_assignment'], true)) {
            return ['attempt' => $attempt, 'account' => $attempt->collectionAccount];
        }

        try {
            $customer = $this->resolveCustomer($user, $identity, $attempt, $provider);
        } catch (ConnectionException) {
            $attempt->forceFill([
                'status' => $attempt->provider_customer_code === null
                    ? 'customer_creation_unknown'
                    : 'identity_submission_unknown',
                'failure_code' => $attempt->provider_customer_code === null
                    ? 'customer_outcome_unknown'
                    : 'identity_outcome_unknown',
            ])->save();

            return ['attempt' => $attempt->fresh(), 'account' => $attempt->collectionAccount];
        } catch (Throwable) {
            $attempt->forceFill([
                'status' => 'failed',
                'failure_code' => 'provider_operation_failed',
            ])->save();

            if ($attempt->collectionAccount !== null) {
                $attempt->collectionAccount->update(['status' => 'failed']);
            }

            throw ValidationException::withMessages([
                'onboarding' => 'Paystack could not complete the Test-mode onboarding request. Try again with a new idempotency key.',
            ]);
        }

        $account = $this->persistCustomer($user, $attempt, $customer);

        if (($customer['identified'] ?? false) === true) {
            $this->confirmIdentity($attempt, $account);

            return ['attempt' => $attempt->fresh(), 'account' => $account->fresh()];
        }

        if ($attempt->identity_submission_started_at !== null) {
            $attempt->forceFill([
                'status' => $attempt->status === 'identity_submission_unknown'
                    ? 'identity_submission_unknown'
                    : 'pending_identity_validation',
            ])->save();

            return ['attempt' => $attempt->fresh(), 'account' => $account->fresh()];
        }

        $attempt->forceFill([
            'status' => 'identity_submission_unknown',
            'identity_submission_started_at' => now(),
            'failure_code' => null,
        ])->save();
        $account->forceFill([
            'status' => 'pending_identity_validation',
            'identity_validation_status' => 'submitted',
        ])->save();

        try {
            $provider->validateCustomerIdentification((string) $customer['customer_code'], [
                'country' => 'NG',
                'type' => 'bank_account',
                'account_number' => $identity['account_number'],
                'bvn' => $identity['bvn'],
                'bank_code' => $identity['bank_code'],
                'first_name' => $identity['first_name'],
                'last_name' => $identity['last_name'],
            ]);
        } catch (ConnectionException) {
            $attempt->forceFill(['failure_code' => 'identity_outcome_unknown'])->save();

            return ['attempt' => $attempt->fresh(), 'account' => $account->fresh()];
        } catch (Throwable) {
            $attempt->forceFill([
                'status' => 'failed',
                'failure_code' => 'identity_submission_failed',
            ])->save();
            $account->update([
                'identity_validation_status' => 'failed',
                'status' => 'failed',
            ]);

            throw ValidationException::withMessages([
                'onboarding' => 'Paystack did not accept the Test-mode identity request.',
            ]);
        }

        $attempt->forceFill([
            'status' => 'pending_identity_validation',
            'failure_code' => null,
        ])->save();

        return ['attempt' => $attempt->fresh(), 'account' => $account->fresh()];
    }

    private function assertTestMode(): void
    {
        if (app()->environment('production')
            || ! str_starts_with((string) config('services.paystack.secret_key'), 'sk_test_')) {
            throw ValidationException::withMessages([
                'onboarding' => 'Collection-account onboarding is available only in Paystack Test mode.',
            ]);
        }
    }

    /** @param array<string, string> $identity */
    private function validateIdentity(array $identity): void
    {
        Validator::make($identity, [
            'first_name' => ['required', 'string', 'max:60'],
            'last_name' => ['required', 'string', 'max:60'],
            'phone' => ['required', 'regex:/^\+[1-9][0-9]{7,14}$/'],
            'account_number' => ['required', 'regex:/^\d{10}$/'],
            'bvn' => ['required', 'regex:/^\d{11}$/'],
            'bank_code' => ['required', 'regex:/^[0-9]{2,8}$/'],
        ])->validate();
    }

    /**
     * @param  array<string, string>  $identity
     * @return array<string, mixed>
     */
    private function resolveCustomer(
        User $user,
        array $identity,
        CollectionOnboardingAttempt $attempt,
        CollectionAccountProvider $provider,
    ): array {
        try {
            $response = $provider->fetchCustomer($attempt->provider_customer_code ?? $user->email);
            $customer = $response['data'] ?? [];

            if (($response['status'] ?? false) !== true) {
                throw new RuntimeException('Paystack customer lookup was unsuccessful.');
            }

            if (strtolower((string) ($customer['email'] ?? '')) !== strtolower($user->email)) {
                throw new RuntimeException('Paystack customer email did not match the authenticated user.');
            }

            if (($customer['domain'] ?? null) !== 'test'
                || ! is_string($customer['customer_code'] ?? null)
                || ! preg_match('/^CUS_[A-Za-z0-9]+$/', $customer['customer_code'])) {
                throw new RuntimeException('Paystack customer lookup did not confirm the Test-mode customer identity.');
            }

            return $customer;
        } catch (RequestException $exception) {
            if ($attempt->provider_customer_code !== null || $exception->response->status() !== 404) {
                throw $exception;
            }
        }

        $response = $provider->createCustomer([
            'email' => $user->email,
            'first_name' => $identity['first_name'],
            'last_name' => $identity['last_name'],
            'phone' => $identity['phone'],
        ]);
        $customer = $response['data'] ?? [];
        $code = $customer['customer_code'] ?? null;

        if (($response['status'] ?? false) !== true
            || ! is_string($code)
            || ! preg_match('/^CUS_[A-Za-z0-9]+$/', $code)
            || strtolower((string) ($customer['email'] ?? '')) !== strtolower($user->email)
            || ($customer['domain'] ?? null) !== 'test') {
            throw new RuntimeException('Paystack customer creation did not confirm the expected Test-mode customer.');
        }

        return $customer;
    }

    /**
     * @param  array<string, mixed>  $customer
     */
    private function persistCustomer(
        User $user,
        CollectionOnboardingAttempt $attempt,
        array $customer,
    ): CollectionAccount {
        $code = (string) $customer['customer_code'];
        $account = DB::transaction(function () use ($user, $attempt, $customer, $code): CollectionAccount {
            $account = CollectionAccount::query()->firstOrCreate(
                ['provider' => 'paystack', 'provider_customer_code' => $code],
                [
                    'user_id' => $user->id,
                    'provider_customer_id' => is_numeric($customer['id'] ?? null) ? (int) $customer['id'] : null,
                    'currency' => 'NGN',
                    'status' => 'pending_identity_validation',
                    'identity_validation_status' => 'pending',
                ],
            );

            if ($account->user_id !== $user->id) {
                throw new RuntimeException('Paystack customer is already linked to another local user.');
            }

            $attempt->forceFill([
                'collection_account_id' => $account->id,
                'provider_customer_code' => $code,
                'provider_customer_id' => is_numeric($customer['id'] ?? null) ? (int) $customer['id'] : null,
                'status' => $attempt->identity_submission_started_at === null
                    ? 'pending_identity_validation'
                    : $attempt->status,
            ])->save();

            return $account;
        });

        return $account;
    }

    private function confirmIdentity(
        CollectionOnboardingAttempt $attempt,
        CollectionAccount $account,
    ): void {
        DB::transaction(function () use ($attempt, $account): void {
            $locked = CollectionAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            $confirmedAt = now();
            $locked->forceFill([
                'identity_validation_status' => 'verified',
                'identity_confirmation_source' => 'customer_fetch',
                'identity_confirmed_at' => $confirmedAt,
                'last_reconciled_at' => $confirmedAt,
                'status' => $locked->status === 'active' ? 'active' : 'pending_assignment',
            ])->save();

            OutboxMessage::query()->firstOrCreate(
                ['deduplication_key' => 'paystack-dva-assign:'.$locked->id],
                [
                    'message_type' => 'paystack_dva.assign',
                    'payload' => ['collection_account_id' => $locked->id],
                    'available_at' => now(),
                ],
            );

            $attempt->forceFill([
                'status' => 'pending_assignment',
                'completed_at' => $confirmedAt,
                'failure_code' => null,
            ])->save();
        });
    }
}
