<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BeneficiaryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid, 'name' => $this->name, 'category' => $this->category,
            'bank' => ['name' => $this->bank_name, 'code' => $this->bank_code],
            'account_number' => $this->masked_account_number,
            'account_name' => $this->when($this->account_name !== null, $this->account_name),
            'narration' => $this->narration,
            'verification_status' => $this->verification_status,
            'bank_account_verified_at' => $this->bank_account_verified_at?->toISOString(),
            'status' => $this->status,
            'split_rule' => $this->whenLoaded('splitRule', fn () => $this->splitRule === null ? null : [
                'id' => $this->splitRule->uuid, 'name' => $this->splitRule->name, 'status' => $this->splitRule->status,
            ]),
            'created_at' => $this->created_at?->toISOString(), 'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
