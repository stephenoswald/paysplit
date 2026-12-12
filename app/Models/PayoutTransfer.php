<?php

namespace App\Models;

use Database\Factories\PayoutTransferFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class PayoutTransfer extends Model
{
    /** @use HasFactory<PayoutTransferFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'beneficiary_id',
        'beneficiary_account_hash',
        'beneficiary_bank_code',
        'idempotency_key',
        'provider_reference',
        'amount_minor_units',
        'currency',
        'status',
        'provider_status',
        'provider_transfer_code',
        'provider_transfer_id',
        'recipient_code',
        'attempts',
        'processing_started_at',
        'in_flight_posted_at',
        'provider_processed_at',
        'last_checked_at',
        'failure_code',
        'failure_reason',
    ];

    protected static function booted(): void
    {
        static::creating(function (PayoutTransfer $transfer): void {
            $transfer->uuid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'amount_minor_units' => 'integer',
            'attempts' => 'integer',
            'processing_started_at' => 'immutable_datetime',
            'in_flight_posted_at' => 'immutable_datetime',
            'provider_processed_at' => 'immutable_datetime',
            'last_checked_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function beneficiary(): BelongsTo
    {
        return $this->belongsTo(Beneficiary::class);
    }
}
