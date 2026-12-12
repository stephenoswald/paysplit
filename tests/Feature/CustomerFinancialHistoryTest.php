<?php

namespace Tests\Feature;

use App\Models\Beneficiary;
use App\Models\CollectionAccount;
use App\Models\SalaryPayment;
use App\Models\SplitAllocation;
use App\Models\SplitExecution;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerFinancialHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_history_and_collection_account_are_owner_scoped_and_mask_sensitive_numbers(): void
    {
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $other = User::factory()->create(['email_verified_at' => now()]);
        $account = CollectionAccount::query()->create([
            'user_id' => $owner->id,
            'provider' => 'paystack',
            'provider_customer_code' => 'CUS_owner',
            'account_number' => '0123456789',
            'account_name' => 'Owner Name',
            'bank_name' => 'Test Bank',
            'currency' => 'NGN',
            'status' => 'active',
            'identity_validation_status' => 'confirmed',
            'identity_confirmation_source' => 'customer_fetch',
            'identity_confirmed_at' => now(),
            'assigned_at' => now(),
        ]);

        $payment = $this->payment($owner, $account, 'salary-owner');
        $this->payment($other, $account, 'salary-other');

        $execution = SplitExecution::query()->create([
            'user_id' => $owner->id,
            'salary_payment_id' => $payment->id,
            'salary_amount_minor' => 50000,
            'total_allocated_minor' => 30000,
            'remaining_minor' => 20000,
            'status' => 'completed',
            'rule_snapshot' => [],
            'executed_at' => now(),
        ]);
        SplitAllocation::query()->create([
            'split_execution_id' => $execution->id,
            'destination_type' => 'beneficiary',
            'destination_name_snapshot' => 'Rent',
            'destination_snapshot' => ['account_number_masked' => '••••6789'],
            'allocation_type' => 'fixed',
            'configured_amount_minor' => 30000,
            'priority' => 1,
            'requested_amount_minor' => 30000,
            'available_amount_minor' => 50000,
            'allocated_amount_minor' => 30000,
            'status' => 'allocated',
        ]);

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/collection-account')
            ->assertOk()
            ->assertJsonPath('data.account_number', '••••6789')
            ->assertJsonPath('data.identity_confirmation_source', 'customer_fetch')
            ->assertJsonMissing(['account_number' => '0123456789']);

        $this->getJson('/api/v1/salary-payments')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.provider_reference', 'salary-owner');

        $this->getJson('/api/v1/split-executions')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.allocations.0.destination.account_number_masked', '••••6789');

        $this->getJson('/api/v1/split-executions/'.$execution->uuid)
            ->assertOk()
            ->assertJsonPath('data.salary_payment_uuid', $payment->uuid);
    }

    public function test_balance_endpoints_are_ledger_derived_and_owner_scoped(): void
    {
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $other = User::factory()->create(['email_verified_at' => now()]);
        $wallet = $owner->wallets()->create([
            'name' => 'Savings',
            'category' => 'savings',
            'currency_code' => 'NGN',
        ]);
        $beneficiary = Beneficiary::factory()->for($owner)->create();

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/wallets/'.$wallet->uuid.'/balance')
            ->assertOk()
            ->assertJsonPath('data.balance', '0.00');

        $this->getJson('/api/v1/beneficiaries/'.$beneficiary->uuid.'/balance')
            ->assertOk()
            ->assertJsonPath('data.payable_balance', '0.00')
            ->assertJsonPath('data.available_to_payout', '0.00');

        $this->actingAs($other, 'sanctum')
            ->getJson('/api/v1/wallets/'.$wallet->uuid.'/balance')
            ->assertNotFound();

        $this->getJson('/api/v1/beneficiaries/'.$beneficiary->uuid.'/balance')
            ->assertNotFound();
    }

    public function test_collection_account_endpoint_returns_not_found_when_onboarding_has_not_started(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/collection-account')
            ->assertNotFound();
    }

    public function test_profile_salary_day_dashboard_filters_detail_and_csv_are_available_to_the_owner(): void
    {
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $other = User::factory()->create(['email_verified_at' => now()]);
        $account = CollectionAccount::query()->create([
            'user_id' => $owner->id,
            'provider' => 'paystack',
            'provider_customer_code' => 'CUS_owner',
            'currency' => 'NGN',
            'status' => 'active',
        ]);
        $payment = $this->payment($owner, $account, 'salary-searchable');
        $this->payment($other, $account, 'salary-other');

        $this->actingAs($owner, 'sanctum')
            ->putJson('/api/v1/profile', [
                'country_code' => 'NG',
                'phone_number' => '+2348012345678',
                'expected_salary_day' => 25,
            ])
            ->assertOk()
            ->assertJsonPath('data.expected_salary_day', 25);

        $this->getJson('/api/v1/dashboard/summary')
            ->assertOk()
            ->assertJsonPath('data.expected_salary_day', 25)
            ->assertJsonPath('data.month_to_date.confirmed_salary_received', '500.00');

        $this->getJson('/api/v1/salary-payments?search=searchable&per_page=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.uuid', $payment->uuid);

        $this->getJson('/api/v1/salary-payments/'.$payment->uuid)
            ->assertOk()
            ->assertJsonPath('data.provider_reference', 'salary-searchable');

        $this->getJson('/api/v1/salary-payments/'.$payment->uuid.'/receipt')
            ->assertOk()
            ->assertHeader('content-disposition', 'attachment; filename="paysplit-receipt-'.$payment->uuid.'.json"')
            ->assertJsonPath('data.amount', '500.00');

        $csv = $this->get('/api/v1/statements.csv?from='.now()->toDateString().'&to='.now()->toDateString());
        $csv->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('salary-searchable', $csv->getContent());
        $this->assertStringContainsString('period_total', $csv->getContent());
        $this->assertStringContainsString('500.00', $csv->getContent());

        $this->getJson('/api/v1/account/data-export')
            ->assertOk()
            ->assertHeader('content-disposition', 'attachment; filename="paysplit-data-export-'.now()->toDateString().'.json"')
            ->assertJsonPath('data.salary_payments.0.provider_reference', 'salary-searchable')
            ->assertJsonMissing(['provider_reference' => 'salary-other']);

        $this->actingAs($other, 'sanctum')->getJson('/api/v1/salary-payments/'.$payment->uuid)->assertNotFound();
    }

    public function test_expected_salary_day_rejects_values_outside_calendar_days(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/profile', [
                'country_code' => 'NG',
                'phone_number' => '+2348012345678',
                'expected_salary_day' => 32,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('expected_salary_day');
    }

    private function payment(User $user, CollectionAccount $account, string $reference): SalaryPayment
    {
        return SalaryPayment::query()->create([
            'user_id' => $user->id,
            'collection_account_id' => $account->id,
            'provider' => 'paystack',
            'provider_transaction_id' => $reference,
            'provider_reference' => $reference,
            'amount_minor_units' => 50000,
            'currency' => 'NGN',
            'status' => 'confirmed',
            'provider_payload_hash' => hash('sha256', $reference),
            'paid_at' => now(),
            'confirmed_at' => now(),
        ]);
    }
}
