<?php

namespace Tests\Feature;

use App\Models\Beneficiary;
use App\Models\CollectionAccount;
use App\Models\LedgerAccount;
use App\Models\SalaryPayment;
use App\Models\SplitRule;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Ledger\LedgerPostingService;
use App\Services\Splits\ExecuteSalarySplit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExecuteSalarySplitTest extends TestCase
{
    use RefreshDatabase;

    public function test_mixed_fixed_and_percentage_rules_post_balanced_internal_allocations(): void
    {
        $user = User::factory()->create();
        $wallet = Wallet::factory()->for($user)->create(['name' => 'Emergency savings']);
        $beneficiary = Beneficiary::factory()->for($user)->create(['name' => 'Family support']);

        $this->rule($user, $wallet, null, 'fixed', 30000, null, 1);
        $this->rule($user, null, $beneficiary, 'percentage', null, 5000, 2);

        $payment = $this->salaryPayment($user, 100000);
        $ledger = app(LedgerPostingService::class);
        $ledger->postSalaryPayment($payment);

        $execution = app(ExecuteSalarySplit::class)->execute($payment);

        $this->assertSame('successful', $execution->status);
        $this->assertSame(100000, $execution->salary_amount_minor);
        $this->assertSame(80000, $execution->total_allocated_minor);
        $this->assertSame(20000, $execution->remaining_minor);
        $this->assertCount(2, $execution->allocations);
        $this->assertCount(2, $execution->rule_snapshot);

        $salary = LedgerAccount::query()->where('account_key', 'user:'.$user->id.':salary_collection:NGN')->firstOrFail();
        $walletAccount = LedgerAccount::query()->where('account_key', 'wallet:'.$wallet->id.':balance:NGN')->firstOrFail();
        $beneficiaryAccount = LedgerAccount::query()->where('account_key', 'beneficiary:'.$beneficiary->id.':payable:NGN')->firstOrFail();
        $providerClearing = LedgerAccount::query()->where('account_key', 'provider:paystack:clearing:NGN')->firstOrFail();

        $this->assertSame(20000, $ledger->balanceMinor($salary));
        $this->assertSame(30000, $ledger->balanceMinor($walletAccount));
        $this->assertSame(50000, $ledger->balanceMinor($beneficiaryAccount));
        $this->assertSame(100000, $ledger->balanceMinor($providerClearing));
        $this->assertDatabaseCount('ledger_transactions', 2);
    }

    public function test_insufficient_fixed_rule_is_skipped_and_later_rule_still_allocates(): void
    {
        $user = User::factory()->create();
        $firstWallet = Wallet::factory()->for($user)->create(['name' => 'Large goal']);
        $secondWallet = Wallet::factory()->for($user)->create(['name' => 'Small goal']);

        $this->rule($user, $firstWallet, null, 'fixed', 120000, null, 1);
        $this->rule($user, $secondWallet, null, 'fixed', 20000, null, 2);

        $payment = $this->salaryPayment($user, 100000);
        $ledger = app(LedgerPostingService::class);
        $ledger->postSalaryPayment($payment);

        $execution = app(ExecuteSalarySplit::class)->execute($payment);

        $this->assertSame('partially_completed', $execution->status);
        $this->assertSame(20000, $execution->total_allocated_minor);
        $this->assertSame(80000, $execution->remaining_minor);
        $this->assertSame(['skipped', 'allocated'], $execution->allocations->pluck('status')->all());
        $this->assertSame('insufficient_funds', $execution->allocations->first()->skip_reason);

        $salary = LedgerAccount::query()->where('account_key', 'user:'.$user->id.':salary_collection:NGN')->firstOrFail();
        $secondWalletAccount = LedgerAccount::query()->where('account_key', 'wallet:'.$secondWallet->id.':balance:NGN')->firstOrFail();

        $this->assertSame(80000, $ledger->balanceMinor($salary));
        $this->assertSame(20000, $ledger->balanceMinor($secondWalletAccount));
        $this->assertDatabaseMissing('ledger_accounts', [
            'account_key' => 'wallet:'.$firstWallet->id.':balance:NGN',
        ]);
    }

    public function test_split_execution_is_idempotent_for_the_same_salary_payment(): void
    {
        $user = User::factory()->create();
        $wallet = Wallet::factory()->for($user)->create();
        $this->rule($user, $wallet, null, 'fixed', 25000, null, 1);

        $payment = $this->salaryPayment($user, 50000);
        $ledger = app(LedgerPostingService::class);
        $ledger->postSalaryPayment($payment);

        $service = app(ExecuteSalarySplit::class);
        $first = $service->execute($payment);
        $second = $service->execute($payment);

        $this->assertSame($first->id, $second->id);
        $this->assertDatabaseCount('split_executions', 1);
        $this->assertDatabaseCount('split_allocations', 1);
        $this->assertDatabaseCount('ledger_transactions', 2);
        $this->assertDatabaseCount('ledger_entries', 4);
    }

    public function test_no_active_rules_preserves_the_entire_salary_in_the_collection_liability(): void
    {
        $user = User::factory()->create();
        $payment = $this->salaryPayment($user, 75000);
        $ledger = app(LedgerPostingService::class);
        $ledger->postSalaryPayment($payment);

        $execution = app(ExecuteSalarySplit::class)->execute($payment);

        $this->assertSame('successful', $execution->status);
        $this->assertSame(0, $execution->total_allocated_minor);
        $this->assertSame(75000, $execution->remaining_minor);
        $this->assertCount(0, $execution->allocations);
        $this->assertDatabaseCount('ledger_transactions', 1);

        $salary = LedgerAccount::query()->where('account_key', 'user:'.$user->id.':salary_collection:NGN')->firstOrFail();
        $this->assertSame(75000, $ledger->balanceMinor($salary));
    }

    private function rule(
        User $user,
        ?Wallet $wallet,
        ?Beneficiary $beneficiary,
        string $type,
        ?int $fixedAmount,
        ?int $basisPoints,
        int $priority,
    ): SplitRule {
        return $user->splitRules()->create([
            'user_id' => $user->id,
            'wallet_id' => $wallet?->id,
            'beneficiary_id' => $beneficiary?->id,
            'name' => $wallet?->name ?? $beneficiary?->name ?? 'Split destination',
            'allocation_type' => $type,
            'amount_minor_units' => $fixedAmount,
            'percentage_basis_points' => $basisPoints,
            'priority' => $priority,
            'status' => 'active',
        ]);
    }

    private function salaryPayment(User $user, int $amount): SalaryPayment
    {
        $account = CollectionAccount::query()->create([
            'user_id' => $user->id,
            'provider' => 'paystack',
            'provider_customer_id' => 45678,
            'provider_customer_code' => 'CUS_split_'.$user->id,
            'currency' => 'NGN',
            'status' => 'active',
        ]);

        return SalaryPayment::query()->create([
            'user_id' => $user->id,
            'collection_account_id' => $account->id,
            'provider' => 'paystack',
            'provider_transaction_id' => 'split-tx-'.$user->id,
            'provider_reference' => 'split-ref-'.$user->id,
            'amount_minor_units' => $amount,
            'currency' => 'NGN',
            'status' => 'confirmed',
            'provider_payload_hash' => hash('sha256', 'split-test'),
            'confirmed_at' => now(),
        ]);
    }

    public function test_split_execution_snapshot_cannot_be_updated_or_deleted(): void
    {
        $user = User::factory()->create();
        $wallet = Wallet::factory()->for($user)->create();
        $this->rule($user, $wallet, null, 'fixed', 10000, null, 1);
        $payment = $this->salaryPayment($user, 20000);
        app(LedgerPostingService::class)->postSalaryPayment($payment);
        $execution = app(ExecuteSalarySplit::class)->execute($payment);

        $this->expectException(\LogicException::class);
        $execution->update(['rule_snapshot' => []]);
    }

    public function test_split_allocation_snapshot_cannot_be_updated_or_deleted(): void
    {
        $user = User::factory()->create();
        $wallet = Wallet::factory()->for($user)->create();
        $this->rule($user, $wallet, null, 'fixed', 10000, null, 1);
        $payment = $this->salaryPayment($user, 20000);
        app(LedgerPostingService::class)->postSalaryPayment($payment);
        $execution = app(ExecuteSalarySplit::class)->execute($payment);
        $allocation = $execution->allocations->firstOrFail();

        $this->expectException(\LogicException::class);
        $allocation->update(['allocated_amount_minor' => 0]);
    }
}
