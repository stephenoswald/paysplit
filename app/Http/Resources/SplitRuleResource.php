<?php

namespace App\Http\Resources;

use App\Support\MoneyAmount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SplitRuleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid, 'name' => $this->name,
            'destination' => $this->wallet_id !== null
                ? ['type' => 'wallet', 'id' => $this->wallet?->uuid, 'name' => $this->wallet?->name]
                : ['type' => 'beneficiary', 'id' => $this->beneficiary?->uuid, 'name' => $this->beneficiary?->name],
            'allocation' => $this->allocation_type === 'fixed'
                ? ['type' => 'fixed', 'amount' => MoneyAmount::formatMinorUnits($this->amount_minor_units), 'currency' => 'NGN']
                : ['type' => 'percentage', 'percentage' => MoneyAmount::formatBasisPoints($this->percentage_basis_points)],
            'priority' => $this->priority, 'status' => $this->status,
            'created_at' => $this->created_at?->toISOString(), 'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
