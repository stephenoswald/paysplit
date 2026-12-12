<?php

namespace App\Http\Resources;

use App\Models\SalaryPayment;
use App\Support\MoneyAmount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SalaryPayment */
class SalaryPaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'amount' => MoneyAmount::formatMinorUnits($this->amount_minor_units),
            'currency' => $this->currency,
            'status' => $this->status,
            'provider_reference' => $this->provider_reference,
            'channel' => $this->channel,
            'paid_at' => $this->paid_at?->toISOString(),
            'confirmed_at' => $this->confirmed_at?->toISOString(),
            'split_execution' => $this->whenLoaded('splitExecution', fn () => $this->splitExecution === null ? null : [
                'uuid' => $this->splitExecution->uuid,
                'status' => $this->splitExecution->status,
                'allocated_amount' => MoneyAmount::formatMinorUnits($this->splitExecution->total_allocated_minor),
                'remaining_amount' => MoneyAmount::formatMinorUnits($this->splitExecution->remaining_minor),
                'executed_at' => $this->splitExecution->executed_at?->toISOString(),
            ]),
        ];
    }
}
