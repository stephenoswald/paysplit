<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class CollectionAccount extends Model
{
    protected $fillable = [
        'user_id',
        'provider',
        'provider_customer_id',
        'provider_customer_code',
        'provider_dedicated_account_id',
        'account_number',
        'account_number_hash',
        'account_name',
        'bank_name',
        'bank_slug',
        'currency',
        'status',
        'identity_validation_status',
        'identity_confirmation_source',
        'identity_confirmed_at',
        'last_reconciled_at',
        'assignment_started_at',
        'dva_verified_at',
        'assigned_at',
    ];

    protected static function booted(): void
    {
        static::creating(function (CollectionAccount $account): void {
            $account->uuid ??= (string) Str::uuid();
        });

        static::saving(function (CollectionAccount $account): void {
            if ($account->isDirty('account_number')) {
                $account->account_number_hash = filled($account->account_number)
                    ? hash_hmac('sha256', (string) $account->account_number, (string) config('app.key'))
                    : null;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'account_number' => 'encrypted',
            'identity_confirmed_at' => 'immutable_datetime',
            'last_reconciled_at' => 'immutable_datetime',
            'assignment_started_at' => 'immutable_datetime',
            'dva_verified_at' => 'immutable_datetime',
            'assigned_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function salaryPayments(): HasMany
    {
        return $this->hasMany(SalaryPayment::class);
    }
}
