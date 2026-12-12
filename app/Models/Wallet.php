<?php

namespace App\Models;

use Database\Factories\WalletFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Wallet extends Model
{
    /** @use HasFactory<WalletFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name',
        'category',
        'description',
        'target_amount_minor',
        'currency_code',
    ];

    protected static function booted(): void
    {
        static::creating(function (Wallet $wallet): void {
            $wallet->uuid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'target_amount_minor' => 'integer',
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
}
