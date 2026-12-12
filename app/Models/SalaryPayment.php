<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class SalaryPayment extends Model
{
    protected $fillable = [
        'user_id',
        'collection_account_id',
        'provider',
        'provider_transaction_id',
        'provider_reference',
        'amount_minor_units',
        'currency',
        'status',
        'channel',
        'provider_payload_hash',
        'paid_at',
        'confirmed_at',
    ];

    protected static function booted(): void
    {
        static::creating(function (SalaryPayment $payment): void {
            $payment->uuid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'amount_minor_units' => 'integer',
            'paid_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function collectionAccount(): BelongsTo
    {
        return $this->belongsTo(CollectionAccount::class);
    }

    public function splitExecution(): HasOne
    {
        return $this->hasOne(SplitExecution::class);
    }
}
