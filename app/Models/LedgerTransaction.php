<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use LogicException;

class LedgerTransaction extends Model
{
    protected $fillable = [
        'source_type',
        'source_id',
        'reference',
        'currency',
        'amount_minor_units',
        'description',
        'status',
        'posted_at',
    ];

    protected static function booted(): void
    {
        static::creating(function (LedgerTransaction $transaction): void {
            $transaction->uuid ??= (string) Str::uuid();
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
            'source_id' => 'integer',
            'amount_minor_units' => 'integer',
            'posted_at' => 'immutable_datetime',
        ];
    }

    public function entries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }
}
