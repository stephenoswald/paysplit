<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OutboxMessage extends Model
{
    protected $fillable = [
        'message_type',
        'deduplication_key',
        'payload',
        'attempts',
        'available_at',
        'dispatched_at',
        'claimed_at',
        'claim_token',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'available_at' => 'immutable_datetime',
            'dispatched_at' => 'immutable_datetime',
            'claimed_at' => 'immutable_datetime',
        ];
    }
}
