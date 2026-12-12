<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class LedgerEntry extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'ledger_transaction_id',
        'ledger_account_id',
        'line_number',
        'direction',
        'amount_minor_units',
        'currency',
        'created_at',
    ];

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('Posted ledger entries are immutable; use a compensating journal.');
        });

        static::deleting(function (): void {
            throw new LogicException('Posted ledger entries cannot be deleted.');
        });
    }

    protected function casts(): array
    {
        return [
            'line_number' => 'integer',
            'amount_minor_units' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(LedgerTransaction::class, 'ledger_transaction_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'ledger_account_id');
    }
}
