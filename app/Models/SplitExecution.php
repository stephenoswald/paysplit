<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use LogicException;

class SplitExecution extends Model
{
    protected $fillable = [
        'user_id',
        'salary_payment_id',
        'salary_amount_minor',
        'total_allocated_minor',
        'remaining_minor',
        'status',
        'rule_snapshot',
        'executed_at',
    ];

    protected static function booted(): void
    {
        static::creating(function (SplitExecution $execution): void {
            $execution->uuid ??= (string) Str::uuid();
        });

        static::updating(function (): void {
            throw new LogicException('Posted financial records are immutable; use a compensating record.');
        });

        static::deleting(function (): void {
            throw new LogicException('Posted financial records cannot be deleted.');
        });
    }

    protected function casts(): array
    {
        return [
            'salary_amount_minor' => 'integer',
            'total_allocated_minor' => 'integer',
            'remaining_minor' => 'integer',
            'rule_snapshot' => 'array',
            'executed_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function salaryPayment(): BelongsTo
    {
        return $this->belongsTo(SalaryPayment::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(SplitAllocation::class)->orderBy('priority')->orderBy('id');
    }
}
