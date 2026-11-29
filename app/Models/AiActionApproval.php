<?php

declare(strict_types=1);

namespace App\Models;

use App\Shared\Enums\AiActionDecision;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiActionApproval extends Model
{
    protected $table = 'ai_action_approvals';

    protected $fillable = [
        'company_id',
        'plan_id',
        'step_id',
        'decision',
        'decided_by',
        'decided_at',
        'fingerprint',
        'reason',
        'idempotency_key',
    ];

    protected function casts(): array
    {
        return [
            'decision' => AiActionDecision::class,
            'decided_at' => 'datetime',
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

    public function step(): BelongsTo
    {
        return $this->belongsTo(AiActionStep::class, 'step_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
