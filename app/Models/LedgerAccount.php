<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class LedgerAccount extends Model
{
    protected $fillable = [
        'account_key',
        'account_code',
        'account_type',
        'provider',
        'user_id',
        'wallet_id',
        'beneficiary_id',
        'currency',
        'status',
    ];

    protected static function booted(): void
    {
        static::creating(function (LedgerAccount $account): void {
            $account->uuid ??= (string) Str::uuid();
        });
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

    public function entries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }
}
