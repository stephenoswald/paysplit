<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CollectionOnboardingAttempt extends Model
{
    protected $fillable = [
        'user_id',
        'collection_account_id',
        'idempotency_key',
        'identity_payload_hash',
        'status',
        'provider_customer_id',
        'provider_customer_code',
        'identity_consent_at',
        'identity_notice_version',
        'identity_submission_started_at',
        'completed_at',
        'failure_code',
    ];

    protected function casts(): array
    {
        return [
            'identity_consent_at' => 'immutable_datetime',
            'identity_submission_started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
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
}
