<?php

namespace App\Services\Splits;

use App\Models\SalaryPayment;
use App\Models\SplitAllocation;
use App\Models\SplitExecution;
use App\Models\SplitRule;
use App\Services\Ledger\LedgerPostingService;
use App\Services\Notifications\FinancialNotificationService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ExecuteSalarySplit
{
    public function __construct(
        private readonly SplitAllocationCalculator $calculator,
        private readonly LedgerPostingService $ledger,
    ) {}

    public function execute(SalaryPayment $salaryPayment): SplitExecution
    {
        try {
            return DB::transaction(function () use ($salaryPayment): SplitExecution {
                $payment = SalaryPayment::query()
                    ->whereKey($salaryPayment->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($payment->status !== 'confirmed') {
                    throw new RuntimeException('Only confirmed salary payments can be split.');
                }

                if ($payment->currency !== 'NGN' || $payment->amount_minor_units < 1) {
                    throw new RuntimeException('Salary split requires a positive NGN payment.');
                }

                $existing = SplitExecution::query()
                    ->where('salary_payment_id', $payment->id)
                    ->first();

                if ($existing !== null) {
                    return $existing;
                }

                $rules = SplitRule::query()
                    ->with(['wallet', 'beneficiary'])
                    ->where('user_id', $payment->user_id)
                    ->where('status', 'active')
                    ->orderBy('priority')
                    ->orderBy('created_at')
                    ->orderBy('id')
                    ->get();

                $ruleMap = [];
                $ruleSnapshot = [];

                foreach ($rules as $rule) {
                    $destinationType = $rule->wallet_id !== null ? 'wallet' : 'beneficiary';
                    $destination = $destinationType === 'wallet' ? $rule->wallet : $rule->beneficiary;

                    if ($destination === null) {
                        throw new RuntimeException('An active split rule has a missing or deleted destination.');
                    }

                    $destinationSnapshot = $this->destinationSnapshot($destinationType, $destination);
                    $ruleMap[$rule->id] = [
                        'rule' => $rule,
                        'destination_type' => $destinationType,
                        'destination' => $destination,
                        'destination_snapshot' => $destinationSnapshot,
                    ];

                    $ruleSnapshot[] = [
                        'split_rule_id' => $rule->id,
                        'split_rule_uuid' => $rule->uuid,
                        'name' => $rule->name,
                        'allocation_type' => $rule->allocation_type,
                        'amount_minor_units' => $rule->amount_minor_units,
                        'percentage_basis_points' => $rule->percentage_basis_points,
                        'priority' => $rule->priority,
                        'created_at' => $rule->created_at?->toISOString(),
                        'destination_type' => $destinationType,
                        'destination_id' => $destination->id,
                        'destination_uuid' => $destination->uuid,
                        'destination' => $destinationSnapshot,
                    ];
                }

                $result = $this->calculator->calculate($payment->amount_minor_units, $rules);

                $execution = SplitExecution::query()->create([
                    'user_id' => $payment->user_id,
                    'salary_payment_id' => $payment->id,
                    'salary_amount_minor' => $result['salary_amount_minor'],
                    'total_allocated_minor' => $result['total_allocated_minor'],
                    'remaining_minor' => $result['remaining_minor'],
                    'status' => $result['status'],
                    'rule_snapshot' => $ruleSnapshot,
                    'executed_at' => now(),
                ]);

                foreach ($result['allocations'] as $allocation) {
                    $ruleId = (int) $allocation['split_rule_id'];
                    $mapped = $ruleMap[$ruleId] ?? null;

                    if ($mapped === null) {
                        throw new RuntimeException('Split calculator returned an unknown rule.');
                    }

                    /** @var SplitRule $rule */
                    $rule = $mapped['rule'];
                    $destination = $mapped['destination'];

                    SplitAllocation::query()->create([
                        'split_execution_id' => $execution->id,
                        'split_rule_id' => $rule->id,
                        'wallet_id' => $mapped['destination_type'] === 'wallet' ? $destination->id : null,
                        'beneficiary_id' => $mapped['destination_type'] === 'beneficiary' ? $destination->id : null,
                        'destination_type' => $mapped['destination_type'],
                        'destination_name_snapshot' => $destination->name,
                        'destination_snapshot' => $mapped['destination_snapshot'],
                        'allocation_type' => $rule->allocation_type,
                        'configured_amount_minor' => $rule->amount_minor_units,
                        'configured_percentage_basis_points' => $rule->percentage_basis_points,
                        'priority' => $rule->priority,
                        'requested_amount_minor' => $allocation['requested_amount_minor'],
                        'available_amount_minor' => $allocation['available_amount_minor'],
                        'allocated_amount_minor' => $allocation['allocated_amount_minor'],
                        'status' => $allocation['status'],
                        'skip_reason' => $allocation['skip_reason'],
                    ]);
                }

                $this->ledger->postSplitExecution($execution);
                app(FinancialNotificationService::class)->splitCompleted($execution);

                return $execution->load('allocations');
            });
        } catch (UniqueConstraintViolationException) {
            return SplitExecution::query()
                ->where('salary_payment_id', $salaryPayment->id)
                ->with('allocations')
                ->firstOrFail();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function destinationSnapshot(string $type, object $destination): array
    {
        $snapshot = [
            'type' => $type,
            'uuid' => $destination->uuid,
            'name' => $destination->name,
            'category' => $destination->category,
        ];

        if ($type === 'beneficiary') {
            $snapshot['bank_name'] = $destination->bank_name;
            $snapshot['account_number_masked'] = $destination->masked_account_number;
        }

        return $snapshot;
    }
}
