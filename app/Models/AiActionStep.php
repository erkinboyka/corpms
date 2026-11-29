<?php

declare(strict_types=1);

namespace App\Models;

use App\Shared\Enums\AiActionStepStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiActionStep extends Model
{
    protected $table = 'ai_action_steps';

    protected $fillable = [
        'company_id',
        'plan_id',
        'tool',
        'permission',
        'args',
        'fingerprint',
        'status',
        'attempts',
        'max_attempts',
        'next_attempt_at',
        'idempotency_key',
        'approved_by',
        'approved_at',
        'queued_at',
        'started_at',
        'finished_at',
        'result',
        'undo_metadata',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'status' => AiActionStepStatus::class,
            'args' => 'array',
            'result' => 'array',
            'undo_metadata' => 'array',
            'attempts' => 'integer',
            'max_attempts' => 'integer',
            'next_attempt_at' => 'datetime',
            'approved_at' => 'datetime',
            'queued_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(AiActionPlan::class, 'plan_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
