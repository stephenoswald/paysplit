<?php

namespace App\Console\Commands;

use App\Services\Ledger\LedgerInvariantChecker;
use Illuminate\Console\Command;

class CheckLedgerInvariants extends Command
{
    protected $signature = 'ledger:check';

    protected $description = 'Check double-entry journal balance and account balance invariants.';

    public function handle(LedgerInvariantChecker $checker): int
    {
        $result = $checker->inspect();

        $this->table(
            ['Invariant', 'Count'],
            [
                ['Transactions checked', $result['transactions_checked']],
                ['Accounts checked', $result['accounts_checked']],
                ['Unbalanced transactions', count($result['unbalanced_transactions'])],
                ['Negative account balances', count($result['negative_accounts'])],
                ['Invalid entry directions', count($result['invalid_entries'])],
            ],
        );

        if (
            $result['unbalanced_transactions'] !== []
            || $result['negative_accounts'] !== []
            || $result['invalid_entries'] !== []
        ) {
            $this->error('Ledger invariants failed. Inspect the returned identifiers and reconcile before further processing.');

            return self::FAILURE;
        }

        $this->info('All ledger invariants passed.');

        return self::SUCCESS;
    }
}
