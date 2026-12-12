<?php

namespace Tests\Unit\Services;

use App\Services\Splits\SplitAllocationCalculator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class SplitAllocationCalculatorTest extends TestCase
{
    public function test_it_uses_original_salary_for_percentage_rules_and_current_remaining_for_funding(): void
    {
        $result = (new SplitAllocationCalculator)->calculate(100000, [
            $this->rule(id: 1, priority: 1, type: 'fixed', amount: 60000),
            $this->rule(id: 2, priority: 2, type: 'percentage', basisPoints: 5000),
        ]);

        $this->assertSame(60000, $result['allocations'][0]['allocated_amount_minor']);
        $this->assertSame(50000, $result['allocations'][1]['requested_amount_minor']);
        $this->assertSame(40000, $result['allocations'][1]['available_amount_minor']);
        $this->assertSame('insufficient_funds', $result['allocations'][1]['skip_reason']);
        $this->assertSame(60000, $result['total_allocated_minor']);
        $this->assertSame(40000, $result['remaining_minor']);
        $this->assertSame('partially_completed', $result['status']);
    }

    public function test_it_skips_an_unfunded_rule_and_continues_to_later_rules(): void
    {
        $result = (new SplitAllocationCalculator)->calculate(10000, [
            $this->rule(id: 1, priority: 1, type: 'fixed', amount: 12000),
            $this->rule(id: 2, priority: 2, type: 'fixed', amount: 7000),
        ]);

        $this->assertSame('skipped', $result['allocations'][0]['status']);
        $this->assertSame('allocated', $result['allocations'][1]['status']);
        $this->assertSame(7000, $result['total_allocated_minor']);
        $this->assertSame(3000, $result['remaining_minor']);
        $this->assertSame('partially_completed', $result['status']);
    }

    public function test_it_orders_by_priority_then_creation_time_then_id(): void
    {
        $result = (new SplitAllocationCalculator)->calculate(10000, [
            $this->rule(id: 3, priority: 2, type: 'fixed', amount: 1000, createdAt: '2026-01-03 00:00:00'),
            $this->rule(id: 2, priority: 1, type: 'fixed', amount: 1000, createdAt: '2026-01-02 00:00:00'),
            $this->rule(id: 1, priority: 1, type: 'fixed', amount: 1000, createdAt: '2026-01-01 00:00:00'),
        ]);

        $this->assertSame([1, 2, 3], array_column($result['allocations'], 'split_rule_id'));
    }

    public function test_it_ignores_paused_rules(): void
    {
        $result = (new SplitAllocationCalculator)->calculate(10000, [
            $this->rule(id: 1, priority: 1, type: 'fixed', amount: 10000, status: 'paused'),
            $this->rule(id: 2, priority: 2, type: 'fixed', amount: 2500),
        ]);

        $this->assertCount(1, $result['allocations']);
        $this->assertSame(2500, $result['total_allocated_minor']);
        $this->assertSame(7500, $result['remaining_minor']);
    }

    public function test_percentage_rounding_floors_to_minor_units_and_never_overallocates(): void
    {
        $result = (new SplitAllocationCalculator)->calculate(101, [
            $this->rule(id: 1, priority: 1, type: 'percentage', basisPoints: 3333),
            $this->rule(id: 2, priority: 2, type: 'percentage', basisPoints: 3333),
            $this->rule(id: 3, priority: 3, type: 'percentage', basisPoints: 3333),
        ]);

        $this->assertSame([33, 33, 33], array_column($result['allocations'], 'allocated_amount_minor'));
        $this->assertSame(99, $result['total_allocated_minor']);
        $this->assertSame(2, $result['remaining_minor']);
        $this->assertLessThanOrEqual(101, $result['total_allocated_minor']);
    }

    public function test_percentage_calculation_avoids_large_intermediate_integer_overflow(): void
    {
        $result = (new SplitAllocationCalculator)->calculate(99999999999999, [
            $this->rule(id: 1, priority: 1, type: 'percentage', basisPoints: 10000),
        ]);

        $this->assertSame(99999999999999, $result['total_allocated_minor']);
        $this->assertSame(0, $result['remaining_minor']);
    }

    public function test_it_reports_failed_when_every_rule_is_skipped(): void
    {
        $result = (new SplitAllocationCalculator)->calculate(1000, [
            $this->rule(id: 1, priority: 1, type: 'fixed', amount: 2000),
        ]);

        $this->assertSame('failed', $result['status']);
        $this->assertSame(0, $result['total_allocated_minor']);
        $this->assertSame(1000, $result['remaining_minor']);
    }

    public function test_it_rejects_invalid_salary_and_invalid_rule_amounts(): void
    {
        $calculator = new SplitAllocationCalculator;

        try {
            $calculator->calculate(0, []);
            $this->fail('Expected an invalid salary amount to be rejected.');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }

        try {
            $calculator->calculate(1000, [$this->rule(id: 1, priority: 1, type: 'fixed', amount: 0)]);
            $this->fail('Expected an invalid fixed amount to be rejected.');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }
    }

    private function rule(
        int $id,
        int $priority,
        string $type,
        ?int $amount = null,
        ?int $basisPoints = null,
        string $status = 'active',
        string $createdAt = '2026-01-01 00:00:00',
    ): array {
        return [
            'id' => $id,
            'uuid' => 'rule-'.$id,
            'name' => 'Rule '.$id,
            'allocation_type' => $type,
            'amount_minor_units' => $amount,
            'percentage_basis_points' => $basisPoints,
            'priority' => $priority,
            'status' => $status,
            'created_at' => $createdAt,
            'wallet_id' => $id,
            'beneficiary_id' => null,
        ];
    }
}
