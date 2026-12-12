<?php

namespace App\Services\Notifications;

use App\Models\FinancialNotification;
use App\Models\PayoutTransfer;
use App\Models\SalaryPayment;
use App\Models\SplitExecution;
use App\Models\User;
use App\Support\MoneyAmount;

class FinancialNotificationService
{
    public function salaryConfirmed(SalaryPayment $payment): void
    {
        $this->notify($payment->user_id, 'salary_confirmed', 'salary-payment:'.$payment->id.':confirmed', [
            'title' => 'Salary payment confirmed',
            'body' => 'A salary payment of '.MoneyAmount::formatMinorUnits($payment->amount_minor_units).' NGN was confirmed.',
            'data' => ['salary_payment_uuid' => $payment->uuid],
        ]);
    }

    public function splitCompleted(SplitExecution $execution): void
    {
        $this->notify($execution->user_id, 'split_completed', 'split-execution:'.$execution->id, [
            'title' => 'Salary split completed',
            'body' => 'Your salary split was processed. Allocated '.MoneyAmount::formatMinorUnits($execution->total_allocated_minor).' NGN.',
            'data' => [
                'split_execution_uuid' => $execution->uuid,
                'salary_payment_uuid' => $execution->salaryPayment?->uuid,
            ],
        ]);
    }

    public function payoutStatusChanged(PayoutTransfer $transfer, string $status): void
    {
        if (! in_array($status, ['succeeded', 'failed', 'reversed'], true)) {
            return;
        }

        $labels = [
            'succeeded' => ['Payout completed', 'Your payout of '.MoneyAmount::formatMinorUnits($transfer->amount_minor_units).' NGN was confirmed.'],
            'failed' => ['Payout failed', 'Your payout could not be completed. The amount is available for another request.'],
            'reversed' => ['Payout reversed', 'A completed payout was reversed and the balance was restored.'],
        ];
        [$title, $body] = $labels[$status];

        $this->notify($transfer->user_id, 'payout_'.$status, 'payout-transfer:'.$transfer->id.':'.$status, [
            'title' => $title,
            'body' => $body,
            'data' => ['payout_transfer_uuid' => $transfer->uuid],
        ]);
    }

    private function notify(int $userId, string $type, string $eventKey, array $attributes): void
    {
        $user = User::query()->find($userId);
        if (($user?->notification_preferences['in_app'][$type] ?? true) === false) {
            return;
        }

        FinancialNotification::query()->firstOrCreate(
            ['event_key' => $eventKey],
            ['user_id' => $userId, 'type' => $type] + $attributes,
        );
    }
}
