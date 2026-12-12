<?php

namespace App\Models;

use Database\Factories\BeneficiaryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Beneficiary extends Model
{
    /** @use HasFactory<BeneficiaryFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name',
        'category',
        'bank_name',
        'bank_code',
        'account_number',
        'account_number_last4',
        'account_name',
        'paystack_recipient_code',
        'bank_account_verified_at',
        'recipient_created_at',
        'narration',
        'verification_status',
        'status',
    ];

    protected $hidden = [
        'account_number',
        'account_name',
    ];

    protected static function booted(): void
    {
        static::creating(function (Beneficiary $beneficiary): void {
            $beneficiary->uuid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'account_number' => 'encrypted',
            'account_name' => 'encrypted',
            'bank_account_verified_at' => 'immutable_datetime',
            'recipient_created_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function splitRule(): HasOne
    {
        return $this->hasOne(SplitRule::class);
    }

    public function payoutTransfers(): HasMany
    {
        return $this->hasMany(PayoutTransfer::class);
    }

    public function getMaskedAccountNumberAttribute(): string
    {
        return '••••'.$this->account_number_last4;
    }
}
