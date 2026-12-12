<?php

namespace Tests\Feature;

use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Services\Ledger\LedgerInvariantChecker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LedgerInvariantCheckerTest extends TestCase
{
    use RefreshDatabase;

    public function test_empty_ledger_passes_all_invariants(): void
    {
        $result = app(LedgerInvariantChecker::class)->inspect();

        $this->assertSame(0, $result['transactions_checked']);
        $this->assertSame(0, $result['accounts_checked']);
        $this->assertSame([], $result['unbalanced_transactions']);
        $this->assertSame([], $result['negative_accounts']);
        $this->assertSame([], $result['invalid_entries']);
    }

    public function test_checker_detects_unbalanced_journal_transaction(): void
    {
        $account = $this->account('asset', 'test:asset');
        $transaction = $this->transaction(10000, 'unbalanced-reference');

        LedgerEntry::query()->create([
            'ledger_transaction_id' => $transaction->id,
            'ledger_account_id' => $account->id,
            'line_number' => 1,
            'direction' => 'debit',
            'amount_minor_units' => 10000,
            'currency' => 'NGN',
            'created_at' => now(),
        ]);

        $result = app(LedgerInvariantChecker::class)->inspect();

        $this->assertCount(1, $result['unbalanced_transactions']);
        $this->assertSame($transaction->id, $result['unbalanced_transactions'][0]['transaction_id']);
    }

    public function test_checker_detects_negative_liability_balance(): void
    {
        $liability = $this->account('liability', 'test:liability');
        $asset = $this->account('asset', 'test:asset');
        $transaction = $this->transaction(5000, 'negative-liability-reference');

        LedgerEntry::query()->create([
            'ledger_transaction_id' => $transaction->id,
            'ledger_account_id' => $liability->id,
            'line_number' => 1,
            'direction' => 'debit',
            'amount_minor_units' => 5000,
            'currency' => 'NGN',
            'created_at' => now(),
        ]);
        LedgerEntry::query()->create([
            'ledger_transaction_id' => $transaction->id,
            'ledger_account_id' => $asset->id,
            'line_number' => 2,
            'direction' => 'credit',
            'amount_minor_units' => 5000,
            'currency' => 'NGN',
            'created_at' => now(),
        ]);

        $result = app(LedgerInvariantChecker::class)->inspect();

        $this->assertNotEmpty($result['negative_accounts']);
        $this->assertContains($liability->id, array_column($result['negative_accounts'], 'account_id'));
    }

    private function account(string $type, string $key): LedgerAccount
    {
        return LedgerAccount::query()->create([
            'account_key' => $key,
            'account_code' => 'test_account',
            'account_type' => $type,
            'currency' => 'NGN',
            'status' => 'active',
        ]);
    }

    private function transaction(int $amount, string $reference): LedgerTransaction
    {
        static $sourceId = 0;

        return LedgerTransaction::query()->create([
            'source_type' => 'test',
            'source_id' => ++$sourceId,
            'reference' => $reference,
            'currency' => 'NGN',
            'amount_minor_units' => $amount,
            'description' => 'Invariant checker test transaction',
            'status' => 'posted',
            'posted_at' => now(),
        ]);
    }
}
