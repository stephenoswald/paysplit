<?php

namespace App\Services\Splits;

use InvalidArgumentException;

/**
 * Calculates deterministic salary allocations without moving money.
 *
 * All amounts are integer minor units. Percentage rules are based on the
 * original confirmed salary amount; available funds are checked in priority
 * order after each successful allocation.
 */
final class SplitAllocationCalculator
{
    /**
     * @param  iterable<array<string, mixed>|object>  $rules
     * @return array{
     *   salary_amount_minor: int,
     *   total_allocated_minor: int,
     *   remaining_minor: int,
     *   status: string,
     *   allocations: list<array<string, mixed>>
     * }
     */
    public function calculate(int $salaryAmountMinor, iterable $rules): array
    {
        if ($salaryAmountMinor < 1) {
            throw new InvalidArgumentException('Salary amount must be a positive integer in minor units.');
        }

        $activeRules = [];

        foreach ($rules as $rule) {
            $status = $this->value($rule, 'status', 'active');

            if ($status !== 'active') {
                continue;
            }

            $activeRules[] = $rule;
        }

        usort($activeRules, function (array|object $left, array|object $right): int {
            $priority = (int) $this->value($left, 'priority', 1)
                <=> (int) $this->value($right, 'priority', 1);

            if ($priority !== 0) {
                return $priority;
            }

            $createdAt = strcmp(
                (string) $this->value($left, 'created_at', ''),
                (string) $this->value($right, 'created_at', ''),
            );

            if ($createdAt !== 0) {
                return $createdAt;
            }

            return (int) $this->value($left, 'id', 0)
                <=> (int) $this->value($right, 'id', 0);
        });

        $remaining = $salaryAmountMinor;
        $totalAllocated = 0;
        $allocations = [];

        foreach ($activeRules as $rule) {
            $type = (string) $this->value($rule, 'allocation_type', '');

            $requested = match ($type) {
                'fixed' => $this->fixedAmount($rule),
                'percentage' => $this->percentageAmount($salaryAmountMinor, $rule),
                default => throw new InvalidArgumentException('Split rule has an unsupported allocation type.'),
            };

            $availableBefore = $remaining;
            $allocated = 0;
            $allocationStatus = 'allocated';
            $skipReason = null;

            if ($requested === 0) {
                $allocationStatus = 'skipped';
                $skipReason = 'rounded_to_zero';
            } elseif ($requested > $availableBefore) {
                $allocationStatus = 'skipped';
                $skipReason = 'insufficient_funds';
            } else {
                $allocated = $requested;
                $remaining -= $allocated;
                $totalAllocated += $allocated;
            }

            $allocations[] = [
                'split_rule_id' => $this->value($rule, 'id'),
                'split_rule_uuid' => $this->value($rule, 'uuid'),
                'name' => (string) $this->value($rule, 'name', ''),
                'allocation_type' => $type,
                'amount_minor_units' => $this->value($rule, 'amount_minor_units'),
                'percentage_basis_points' => $this->value($rule, 'percentage_basis_points'),
                'priority' => (int) $this->value($rule, 'priority', 1),
                'created_at' => $this->value($rule, 'created_at'),
                'wallet_id' => $this->value($rule, 'wallet_id'),
                'beneficiary_id' => $this->value($rule, 'beneficiary_id'),
                'requested_amount_minor' => $requested,
                'available_amount_minor' => $availableBefore,
                'allocated_amount_minor' => $allocated,
                'status' => $allocationStatus,
                'skip_reason' => $skipReason,
            ];
        }

        $allocatedCount = count(array_filter(
            $allocations,
            static fn (array $allocation): bool => $allocation['status'] === 'allocated',
        ));
        $skippedCount = count($allocations) - $allocatedCount;

        $status = match (true) {
            $skippedCount === 0 => 'successful',
            $allocatedCount > 0 => 'partially_completed',
            default => 'failed',
        };

        return [
            'salary_amount_minor' => $salaryAmountMinor,
            'total_allocated_minor' => $totalAllocated,
            'remaining_minor' => $remaining,
            'status' => $status,
            'allocations' => $allocations,
        ];
    }

    private function fixedAmount(array|object $rule): int
    {
        $amount = $this->value($rule, 'amount_minor_units');

        if (! is_int($amount) || $amount < 1) {
            throw new InvalidArgumentException('Fixed split rule must have a positive integer amount.');
        }

        return $amount;
    }

    private function percentageAmount(int $salaryAmountMinor, array|object $rule): int
    {
        $basisPoints = $this->value($rule, 'percentage_basis_points');

        if (! is_int($basisPoints) || $basisPoints < 1 || $basisPoints > 10000) {
            throw new InvalidArgumentException('Percentage split rule must be between 1 and 10000 basis points.');
        }

        // Floor to the nearest minor unit. The decomposition avoids multiplying
        // a large salary amount directly by 10000, preventing integer overflow.
        return intdiv($salaryAmountMinor, 10000) * $basisPoints
            + intdiv(($salaryAmountMinor % 10000) * $basisPoints, 10000);
    }

    private function value(array|object $rule, string $key, mixed $default = null): mixed
    {
        if (is_array($rule)) {
            return $rule[$key] ?? $default;
        }

        if (method_exists($rule, 'getAttribute')) {
            return $rule->getAttribute($key) ?? $default;
        }

        return $rule->{$key} ?? $default;
    }
}
