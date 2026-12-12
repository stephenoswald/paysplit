<?php

namespace App\Http\Resources;

use App\Models\SplitExecution;
use App\Support\MoneyAmount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SplitExecution */
class SplitExecutionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'salary_payment_uuid' => $this->whenLoaded('salaryPayment', fn () => $this->salaryPayment?->uuid),
            'salary_amount' => MoneyAmount::formatMinorUnits($this->salary_amount_minor),
            'allocated_amount' => MoneyAmount::formatMinorUnits($this->total_allocated_minor),
            'remaining_amount' => MoneyAmount::formatMinorUnits($this->remaining_minor),
            'status' => $this->status,
            'executed_at' => $this->executed_at?->toISOString(),
            'allocations' => $this->whenLoaded('allocations', fn () => $this->allocations->map(fn ($allocation): array => [
                'uuid' => $allocation->uuid,
                'destination_type' => $allocation->destination_type,
                'destination_name' => $allocation->destination_name_snapshot,
                'destination' => $allocation->destination_snapshot,
                'amount' => MoneyAmount::formatMinorUnits($allocation->allocated_amount_minor),
                'status' => $allocation->status,
                'skip_reason' => $allocation->skip_reason,
            ])->values()),
        ];
    }
}
