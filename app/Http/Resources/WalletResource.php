<?php

namespace App\Http\Resources;

use App\Support\MoneyAmount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WalletResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'name' => $this->name,
            'category' => $this->category,
            'description' => $this->description,
            'target_amount' => $this->target_amount_minor === null ? null : MoneyAmount::formatMinorUnits($this->target_amount_minor),
            'currency' => $this->currency_code,
            'split_rule' => $this->whenLoaded('splitRule', fn () => $this->splitRule === null ? null : [
                'id' => $this->splitRule->uuid, 'name' => $this->splitRule->name, 'status' => $this->splitRule->status,
            ]),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
