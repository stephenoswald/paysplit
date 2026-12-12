<?php

namespace App\Models;

use Database\Factories\SplitRuleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class SplitRule extends Model
{
    /** @use HasFactory<SplitRuleFactory> */
    use HasFactory;

    protected $fillable = [
        'wallet_id',
        'beneficiary_id',
        'name',
        'allocation_type',
        'amount_minor_units',
        'percentage_basis_points',
        'priority',
        'status',
    ];

    protected static function booted(): void
    {
        static::creating(function (SplitRule $splitRule): void {
            $splitRule->uuid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'amount_minor_units' => 'integer',
            'percentage_basis_points' => 'integer',
            'priority' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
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
