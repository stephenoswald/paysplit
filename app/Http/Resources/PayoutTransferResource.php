<?php

namespace App\Http\Resources;

use App\Models\PayoutTransfer;
use App\Support\MoneyAmount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PayoutTransfer */
class PayoutTransferResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'beneficiary_uuid' => $this->beneficiary?->uuid,
            'amount' => MoneyAmount::formatMinorUnits($this->amount_minor_units),
            'currency' => $this->currency,
            'status' => $this->status,
            'provider_status' => $this->provider_status,
            'reference' => $this->provider_reference,
            'failure_code' => $this->failure_code,
            'failure_reason' => $this->failure_reason,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
