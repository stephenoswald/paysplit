<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class FinancialNotification extends Model
{
    protected $fillable = [
        'user_id',
        'event_key',
        'type',
        'title',
        'body',
        'data',
        'read_at',
    ];

    protected static function booted(): void
    {
        static::creating(function (FinancialNotification $notification): void {
            $notification->uuid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'read_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
