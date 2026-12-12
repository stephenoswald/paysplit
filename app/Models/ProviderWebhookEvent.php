<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProviderWebhookEvent extends Model
{
    protected $fillable = [
        'provider',
        'event_key',
        'event_type',
        'resource_reference',
        'resource_id',
        'payload_hash',
        'payload',
        'processing_status',
        'processing_error',
        'received_at',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array',
            'received_at' => 'immutable_datetime',
            'processed_at' => 'immutable_datetime',
        ];
    }
}
