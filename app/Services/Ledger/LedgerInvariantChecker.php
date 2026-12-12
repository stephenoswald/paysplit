<?php

namespace App\Services\Ledger;

use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;

class LedgerInvariantChecker
{
    /**
     * @return array{
     *   transactions_checked: int,
     *   unbalanced_transactions: list<array<string, mixed>>,
     *   accounts_checked: int,
     *   negative_accounts: list<array<string, mixed>>,
     *   invalid_entries: list<int>
     * }
     */
    public function inspect(): array
    {
        $transactionTotals = LedgerEntry::query()
            ->select('ledger_transaction_id')
            ->selectRaw("SUM(CASE WHEN direction = 'debit' THEN amount_minor_units ELSE 0 END) AS debits")
            ->selectRaw("SUM(CASE WHEN direction = 'credit' THEN amount_minor_units ELSE 0 END) AS credits")
            ->groupBy('ledger_transaction_id')
            ->get()
            ->keyBy('ledger_transaction_id');

        $unbalanced = [];

        foreach (LedgerTransaction::query()->cursor() as $transaction) {
            $totals = $transactionTotals->get($transaction->id);
            $debits = (int) ($totals?->debits ?? 0);
            $credits = (int) ($totals?->credits ?? 0);

            if ($debits !== $credits || $debits !== $transaction->amount_minor_units) {
                $unbalanced[] = [
                    'transaction_id' => $transaction->id,
                    'reference' => $transaction->reference,
                    'debits' => $debits,
                    'credits' => $credits,
                    'expected' => $transaction->amount_minor_units,
                ];
            }
        }

        $accountTotals = LedgerEntry::query()
            ->select('ledger_account_id')
            ->selectRaw("SUM(CASE WHEN direction = 'debit' THEN amount_minor_units ELSE 0 END) AS debits")
            ->selectRaw("SUM(CASE WHEN direction = 'credit' THEN amount_minor_units ELSE 0 END) AS credits")
            ->groupBy('ledger_account_id')
            ->get()
            ->keyBy('ledger_account_id');

        $negative = [];

        foreach (LedgerAccount::query()->cursor() as $account) {
            $totals = $accountTotals->get($account->id);
            $debits = (int) ($totals?->debits ?? 0);
            $credits = (int) ($totals?->credits ?? 0);
            $balance = in_array($account->account_type, ['asset', 'expense'], true)
                ? $debits - $credits
                : $credits - $debits;

            if ($balance < 0) {
                $negative[] = [
                    'account_id' => $account->id,
                    'account_key' => $account->account_key,
                    'account_type' => $account->account_type,
                    'balance_minor' => $balance,
                ];
            }
        }

        $invalidEntries = LedgerEntry::query()
            ->whereNotIn('direction', ['debit', 'credit'])
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        return [
            'transactions_checked' => LedgerTransaction::query()->count(),
            'unbalanced_transactions' => $unbalanced,
            'accounts_checked' => LedgerAccount::query()->count(),
            'negative_accounts' => $negative,
            'invalid_entries' => $invalidEntries,
        ];
    }
}
