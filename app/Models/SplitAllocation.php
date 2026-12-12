<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use LogicException;

class SplitAllocation extends Model
{
    protected $fillable = [
        'split_execution_id',
        'split_rule_id',
        'wallet_id',
        'beneficiary_id',
        'destination_type',
        'destination_name_snapshot',
        'destination_snapshot',
        'allocation_type',
        'configured_amount_minor',
        'configured_percentage_basis_points',
        'priority',
        'requested_amount_minor',
        'available_amount_minor',
        'allocated_amount_minor',
        'status',
        'skip_reason',
    ];

    protected static function booted(): void
    {
        static::creating(function (SplitAllocation $allocation): void {
            $allocation->uuid ??= (string) Str::uuid();
        });

        static::updating(function (): void {
            throw new LogicException('Posted financial records are immutable; use a compensating record.');
        });

        static::deleting(function (): void {
            throw new LogicException('Posted financial records cannot be deleted.');
        });
    }

    protected function casts(): array
    {
        return [
            'destination_snapshot' => 'array',
            'configured_amount_minor' => 'integer',
            'configured_percentage_basis_points' => 'integer',
            'priority' => 'integer',
            'requested_amount_minor' => 'integer',
            'available_amount_minor' => 'integer',
            'allocated_amount_minor' => 'integer',
        ];
    }

    public function execution(): BelongsTo
    {
        return $this->belongsTo(SplitExecution::class, 'split_execution_id');
    }

    public function splitRule(): BelongsTo
    {
        return $this->belongsTo(SplitRule::class);
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    public function beneficiary(): BelongsTo
    {
        return $this->belongsTo(Beneficiary::class);
    }
}
