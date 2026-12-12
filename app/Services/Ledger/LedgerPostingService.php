<?php

namespace App\Services\Ledger;

use App\Models\Beneficiary;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Models\PayoutTransfer;
use App\Models\SalaryPayment;
use App\Models\SplitAllocation;
use App\Models\SplitExecution;
use App\Models\Wallet;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class LedgerPostingService
{
    public function postSalaryPayment(SalaryPayment $payment): LedgerTransaction
    {
        try {
            return DB::transaction(function () use ($payment): LedgerTransaction {
                $existing = LedgerTransaction::query()
                    ->where('source_type', 'salary_payment')
                    ->where('source_id', $payment->id)
                    ->first();

                if ($existing !== null) {
                    return $existing;
                }

                $this->assertPositiveAmount($payment->amount_minor_units);
                $this->assertSupportedCurrency($payment->currency);

                $clearing = $this->account(
                    key: 'provider:paystack:clearing:'.$payment->currency,
                    code: 'provider_clearing',
                    type: 'asset',
                    currency: $payment->currency,
                    provider: 'paystack',
                );

                $salary = $this->account(
                    key: 'user:'.$payment->user_id.':salary_collection:'.$payment->currency,
                    code: 'salary_collection',
                    type: 'liability',
                    currency: $payment->currency,
                    userId: $payment->user_id,
                );

                $this->lockAccounts([$clearing, $salary]);

                $transaction = LedgerTransaction::query()->create([
                    'source_type' => 'salary_payment',
                    'source_id' => $payment->id,
                    'reference' => 'salary-'.$payment->uuid,
                    'currency' => $payment->currency,
                    'amount_minor_units' => $payment->amount_minor_units,
                    'description' => 'Confirmed salary payment received through Paystack.',
                    'status' => 'posted',
                    'posted_at' => now(),
                ]);

                $this->entry($transaction, $clearing, 1, 'debit', $payment->amount_minor_units);
                $this->entry($transaction, $salary, 2, 'credit', $payment->amount_minor_units);
                $this->assertBalanced($transaction);

                return $transaction;
            });
        } catch (UniqueConstraintViolationException) {
            return LedgerTransaction::query()
                ->where('source_type', 'salary_payment')
                ->where('source_id', $payment->id)
                ->firstOrFail();
        }
    }

    public function postSplitExecution(SplitExecution $execution): ?LedgerTransaction
    {
        $allocations = $execution->allocations()
            ->where('status', 'allocated')
            ->orderBy('id')
            ->get();

        if ($allocations->isEmpty()) {
            return null;
        }

        try {
            return DB::transaction(function () use ($execution, $allocations): LedgerTransaction {
                $existing = LedgerTransaction::query()
                    ->where('source_type', 'split_execution')
                    ->where('source_id', $execution->id)
                    ->first();

                if ($existing !== null) {
                    return $existing;
                }

                $total = (int) $allocations->sum('allocated_amount_minor');
                $this->assertPositiveAmount($total);
                $this->assertSupportedCurrency('NGN');

                $salary = $this->account(
                    key: 'user:'.$execution->user_id.':salary_collection:NGN',
                    code: 'salary_collection',
                    type: 'liability',
                    currency: 'NGN',
                    userId: $execution->user_id,
                );

                $destinationAccounts = [];
                foreach ($allocations as $allocation) {
                    $destinationAccounts[$allocation->id] = $this->destinationAccount($execution, $allocation);
                }

                $this->lockAccounts([$salary, ...array_values($destinationAccounts)]);

                if ($this->balanceMinor($salary) < $total) {
                    throw new RuntimeException('Salary collection ledger balance is insufficient for this split execution.');
                }

                $transaction = LedgerTransaction::query()->create([
                    'source_type' => 'split_execution',
                    'source_id' => $execution->id,
                    'reference' => 'split-'.$execution->uuid,
                    'currency' => 'NGN',
                    'amount_minor_units' => $total,
                    'description' => 'Salary split allocations posted to destination liabilities.',
                    'status' => 'posted',
                    'posted_at' => now(),
                ]);

                $line = 1;
                foreach ($allocations as $allocation) {
                    $amount = (int) $allocation->allocated_amount_minor;
                    $this->entry($transaction, $salary, $line++, 'debit', $amount);
                    $this->entry($transaction, $destinationAccounts[$allocation->id], $line++, 'credit', $amount);
                }

                $this->assertBalanced($transaction);

                return $transaction;
            });
        } catch (UniqueConstraintViolationException) {
            return LedgerTransaction::query()
                ->where('source_type', 'split_execution')
                ->where('source_id', $execution->id)
                ->firstOrFail();
        }
    }

    public function postPayoutInFlight(PayoutTransfer $transfer): ?LedgerTransaction
    {
        return DB::transaction(function () use ($transfer): ?LedgerTransaction {
            $existing = LedgerTransaction::query()
                ->where('source_type', 'payout_transfer_in_flight')
                ->where('source_id', $transfer->id)
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $beneficiary = $this->payoutBeneficiaryAccount($transfer);
            $inFlight = $this->account(
                key: 'beneficiary:'.$transfer->beneficiary_id.':payout_in_flight:NGN',
                code: 'beneficiary_payout_in_flight',
                type: 'liability',
                currency: 'NGN',
                userId: $transfer->user_id,
                beneficiaryId: $transfer->beneficiary_id,
            );

            $this->lockAccounts([$beneficiary, $inFlight]);

            if ($this->balanceMinor($beneficiary) < $transfer->amount_minor_units) {
                throw new RuntimeException('Beneficiary payable balance is insufficient for the payout.');
            }

            $transaction = $this->createPayoutLedgerTransaction(
                $transfer,
                'payout_transfer_in_flight',
                'payout-flight-'.$transfer->uuid,
                'Beneficiary payable moved to payout in flight.',
            );

            $this->entry($transaction, $beneficiary, 1, 'debit', $transfer->amount_minor_units);
            $this->entry($transaction, $inFlight, 2, 'credit', $transfer->amount_minor_units);
            $this->assertBalanced($transaction);

            $transfer->forceFill(['in_flight_posted_at' => now()])->save();

            return $transaction;
        });
    }

    public function postPayoutSettlement(PayoutTransfer $transfer): LedgerTransaction
    {
        $this->postPayoutInFlight($transfer);

        return DB::transaction(function () use ($transfer): LedgerTransaction {
            $existing = LedgerTransaction::query()
                ->where('source_type', 'payout_transfer_settlement')
                ->where('source_id', $transfer->id)
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $inFlight = $this->account(
                key: 'beneficiary:'.$transfer->beneficiary_id.':payout_in_flight:NGN',
                code: 'beneficiary_payout_in_flight',
                type: 'liability',
                currency: 'NGN',
                userId: $transfer->user_id,
                beneficiaryId: $transfer->beneficiary_id,
            );
            $clearing = $this->account(
                key: 'provider:paystack:clearing:NGN',
                code: 'provider_clearing',
                type: 'asset',
                currency: 'NGN',
                provider: 'paystack',
            );

            $this->lockAccounts([$inFlight, $clearing]);

            $transaction = $this->createPayoutLedgerTransaction(
                $transfer,
                'payout_transfer_settlement',
                'payout-settle-'.$transfer->uuid,
                'Confirmed Paystack beneficiary payout settled.',
            );

            $this->entry($transaction, $inFlight, 1, 'debit', $transfer->amount_minor_units);
            $this->entry($transaction, $clearing, 2, 'credit', $transfer->amount_minor_units);
            $this->assertBalanced($transaction);

            return $transaction;
        });
    }

    public function releasePayoutInFlight(PayoutTransfer $transfer): ?LedgerTransaction
    {
        return DB::transaction(function () use ($transfer): ?LedgerTransaction {
            $existing = LedgerTransaction::query()
                ->where('source_type', 'payout_transfer_release')
                ->where('source_id', $transfer->id)
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $inFlightTransaction = LedgerTransaction::query()
                ->where('source_type', 'payout_transfer_in_flight')
                ->where('source_id', $transfer->id)
                ->first();

            if ($inFlightTransaction === null) {
                return null;
            }

            $inFlight = $this->account(
                key: 'beneficiary:'.$transfer->beneficiary_id.':payout_in_flight:NGN',
                code: 'beneficiary_payout_in_flight',
                type: 'liability',
                currency: 'NGN',
                userId: $transfer->user_id,
                beneficiaryId: $transfer->beneficiary_id,
            );
            $beneficiary = $this->payoutBeneficiaryAccount($transfer);

            $this->lockAccounts([$inFlight, $beneficiary]);

            $transaction = $this->createPayoutLedgerTransaction(
                $transfer,
                'payout_transfer_release',
                'payout-release-'.$transfer->uuid,
                'Failed payout returned to beneficiary payable.',
            );

            $this->entry($transaction, $inFlight, 1, 'debit', $transfer->amount_minor_units);
            $this->entry($transaction, $beneficiary, 2, 'credit', $transfer->amount_minor_units);
            $this->assertBalanced($transaction);

            return $transaction;
        });
    }

    public function reversePayoutSettlement(PayoutTransfer $transfer): ?LedgerTransaction
    {
        return DB::transaction(function () use ($transfer): ?LedgerTransaction {
            $existing = LedgerTransaction::query()
                ->where('source_type', 'payout_transfer_reversal')
                ->where('source_id', $transfer->id)
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $settlement = LedgerTransaction::query()
                ->where('source_type', 'payout_transfer_settlement')
                ->where('source_id', $transfer->id)
                ->first();

            if ($settlement === null) {
                return $this->releasePayoutInFlight($transfer);
            }

            $clearing = $this->account(
                key: 'provider:paystack:clearing:NGN',
                code: 'provider_clearing',
                type: 'asset',
                currency: 'NGN',
                provider: 'paystack',
            );
            $beneficiary = $this->payoutBeneficiaryAccount($transfer);

            $this->lockAccounts([$clearing, $beneficiary]);

            $transaction = $this->createPayoutLedgerTransaction(
                $transfer,
                'payout_transfer_reversal',
                'payout-reverse-'.$transfer->uuid,
                'Reversed Paystack payout returned to beneficiary payable.',
            );

            $this->entry($transaction, $clearing, 1, 'debit', $transfer->amount_minor_units);
            $this->entry($transaction, $beneficiary, 2, 'credit', $transfer->amount_minor_units);
            $this->assertBalanced($transaction);

            return $transaction;
        });
    }

    private function payoutBeneficiaryAccount(PayoutTransfer $transfer): LedgerAccount
    {
        return $this->account(
            key: 'beneficiary:'.$transfer->beneficiary_id.':payable:NGN',
            code: 'beneficiary_payable',
            type: 'liability',
            currency: 'NGN',
            userId: $transfer->user_id,
            beneficiaryId: $transfer->beneficiary_id,
        );
    }

    private function createPayoutLedgerTransaction(
        PayoutTransfer $transfer,
        string $sourceType,
        string $reference,
        string $description,
    ): LedgerTransaction {
        return LedgerTransaction::query()->create([
            'source_type' => $sourceType,
            'source_id' => $transfer->id,
            'reference' => $reference,
            'currency' => 'NGN',
            'amount_minor_units' => $transfer->amount_minor_units,
            'description' => $description,
            'status' => 'posted',
            'posted_at' => now(),
        ]);
    }

    public function balanceMinor(LedgerAccount $account): int
    {
        $debits = (int) $account->entries()->where('direction', 'debit')->sum('amount_minor_units');
        $credits = (int) $account->entries()->where('direction', 'credit')->sum('amount_minor_units');

        return in_array($account->account_type, ['asset', 'expense'], true)
            ? $debits - $credits
            : $credits - $debits;
    }

    private function destinationAccount(SplitExecution $execution, SplitAllocation $allocation): LedgerAccount
    {
        if ($allocation->destination_type === 'wallet') {
            $wallet = Wallet::query()
                ->whereKey($allocation->wallet_id)
                ->where('user_id', $execution->user_id)
                ->first();

            if ($wallet === null) {
                throw new RuntimeException('Split wallet destination no longer belongs to the salary owner.');
            }

            return $this->account(
                key: 'wallet:'.$wallet->id.':balance:NGN',
                code: 'wallet_balance',
                type: 'liability',
                currency: 'NGN',
                userId: $execution->user_id,
                walletId: $wallet->id,
            );
        }

        if ($allocation->destination_type === 'beneficiary') {
            $beneficiary = Beneficiary::query()
                ->whereKey($allocation->beneficiary_id)
                ->where('user_id', $execution->user_id)
                ->first();

            if ($beneficiary === null) {
                throw new RuntimeException('Split beneficiary destination no longer belongs to the salary owner.');
            }

            return $this->account(
                key: 'beneficiary:'.$beneficiary->id.':payable:NGN',
                code: 'beneficiary_payable',
                type: 'liability',
                currency: 'NGN',
                userId: $execution->user_id,
                beneficiaryId: $beneficiary->id,
            );
        }

        throw new RuntimeException('Split allocation has an unsupported destination type.');
    }

    private function account(
        string $key,
        string $code,
        string $type,
        string $currency,
        ?string $provider = null,
        ?int $userId = null,
        ?int $walletId = null,
        ?int $beneficiaryId = null,
    ): LedgerAccount {
        return LedgerAccount::query()->firstOrCreate(
            ['account_key' => $key],
            [
                'account_code' => $code,
                'account_type' => $type,
                'provider' => $provider,
                'user_id' => $userId,
                'wallet_id' => $walletId,
                'beneficiary_id' => $beneficiaryId,
                'currency' => $currency,
                'status' => 'active',
            ],
        );
    }

    /**
     * @param  list<LedgerAccount>  $accounts
     */
    private function lockAccounts(array $accounts): void
    {
        $ids = collect($accounts)->pluck('id')->unique()->sort()->values();

        LedgerAccount::query()
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    private function entry(
        LedgerTransaction $transaction,
        LedgerAccount $account,
        int $line,
        string $direction,
        int $amount,
    ): void {
        $this->assertPositiveAmount($amount);

        LedgerEntry::query()->create([
            'ledger_transaction_id' => $transaction->id,
            'ledger_account_id' => $account->id,
            'line_number' => $line,
            'direction' => $direction,
            'amount_minor_units' => $amount,
            'currency' => $transaction->currency,
            'created_at' => now(),
        ]);
    }

    private function assertBalanced(LedgerTransaction $transaction): void
    {
        $debits = (int) $transaction->entries()->where('direction', 'debit')->sum('amount_minor_units');
        $credits = (int) $transaction->entries()->where('direction', 'credit')->sum('amount_minor_units');

        if ($debits !== $credits || $debits !== $transaction->amount_minor_units) {
            throw new RuntimeException('Ledger transaction is not balanced.');
        }
    }

    private function assertPositiveAmount(int $amount): void
    {
        if ($amount < 1) {
            throw new RuntimeException('Ledger amounts must be positive integer minor units.');
        }
    }

    private function assertSupportedCurrency(string $currency): void
    {
        if ($currency !== 'NGN') {
            throw new RuntimeException('Only NGN ledger postings are supported in v1.');
        }
    }
}
