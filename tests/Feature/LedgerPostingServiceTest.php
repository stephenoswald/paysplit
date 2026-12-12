<?php

namespace Tests\Feature;

use App\Models\CollectionAccount;
use App\Models\LedgerAccount;
use App\Models\SalaryPayment;
use App\Models\User;
use App\Services\Ledger\LedgerPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class LedgerPostingServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_salary_payment_posts_balanced_entries_to_paystack_clearing_and_user_salary_liability(): void
    {
        $payment = $this->salaryPayment();
        $service = app(LedgerPostingService::class);

        $transaction = $service->postSalaryPayment($payment);

        $this->assertSame('salary_payment', $transaction->source_type);
        $this->assertSame(125000, $transaction->amount_minor_units);
        $this->assertDatabaseCount('ledger_entries', 2);
        $this->assertSame(125000, (int) $transaction->entries()->where('direction', 'debit')->sum('amount_minor_units'));
        $this->assertSame(125000, (int) $transaction->entries()->where('direction', 'credit')->sum('amount_minor_units'));

        $salaryAccount = LedgerAccount::query()->where('account_code', 'salary_collection')->firstOrFail();
        $clearingAccount = LedgerAccount::query()->where('account_code', 'provider_clearing')->firstOrFail();

        $this->assertSame(125000, $service->balanceMinor($salaryAccount));
        $this->assertSame(125000, $service->balanceMinor($clearingAccount));
    }

    public function test_salary_payment_posting_is_idempotent(): void
    {
        $payment = $this->salaryPayment();
        $service = app(LedgerPostingService::class);

        $first = $service->postSalaryPayment($payment);
        $second = $service->postSalaryPayment($payment);

        $this->assertSame($first->id, $second->id);
        $this->assertDatabaseCount('ledger_transactions', 1);
        $this->assertDatabaseCount('ledger_entries', 2);
    }

    public function test_posted_ledger_transactions_cannot_be_updated_or_deleted(): void
    {
        $transaction = app(LedgerPostingService::class)->postSalaryPayment($this->salaryPayment());

        try {
            $transaction->update(['description' => 'Tampered']);
            $this->fail('Posted ledger transactions must be immutable.');
        } catch (LogicException) {
            $this->assertDatabaseHas('ledger_transactions', ['id' => $transaction->id, 'description' => 'Confirmed salary payment received through Paystack.']);
        }

        $this->expectException(LogicException::class);
        $transaction->delete();
    }

    public function test_posted_ledger_entries_cannot_be_updated_or_deleted(): void
    {
        $transaction = app(LedgerPostingService::class)->postSalaryPayment($this->salaryPayment());
        $entry = $transaction->entries()->firstOrFail();

        try {
            $entry->update(['amount_minor_units' => 1]);
            $this->fail('Posted ledger entries must be immutable.');
        } catch (LogicException) {
            $this->assertDatabaseHas('ledger_entries', ['id' => $entry->id, 'amount_minor_units' => 125000]);
        }

        $this->expectException(LogicException::class);
        $entry->delete();
    }

    public function test_ledger_rejects_non_ngn_postings(): void
    {
        $payment = $this->salaryPayment(currency: 'USD');

        $this->expectException(RuntimeException::class);
        app(LedgerPostingService::class)->postSalaryPayment($payment);
    }

    private function salaryPayment(string $currency = 'NGN'): SalaryPayment
    {
        $user = User::factory()->create();
        $account = CollectionAccount::query()->create([
            'user_id' => $user->id,
            'provider' => 'paystack',
            'provider_customer_id' => 12345,
            'provider_customer_code' => 'CUS_ledger_test',
            'currency' => $currency,
            'status' => 'active',
        ]);

        return SalaryPayment::query()->create([
            'user_id' => $user->id,
            'collection_account_id' => $account->id,
            'provider' => 'paystack',
            'provider_transaction_id' => 'ledger-tx-'.uniqid(),
            'provider_reference' => 'ledger-ref-'.uniqid(),
            'amount_minor_units' => 125000,
            'currency' => $currency,
            'status' => 'confirmed',
            'provider_payload_hash' => hash('sha256', 'test-payload'),
            'confirmed_at' => now(),
        ]);
    }
}
