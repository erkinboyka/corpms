<?php

declare(strict_types=1);

namespace App\Models;

use App\Shared\Enums\AiActionPlanStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiActionPlan extends Model
{
    protected $table = 'ai_action_plans';

    protected $fillable = [
        'company_id',
        'employee_id',
        'user_id',
        'status',
        'source',
        'question',
        'summary',
        'expires_at',
        'submitted_at',
        'decided_at',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'status' => AiActionPlanStatus::class,
            'expires_at' => 'datetime',
            'submitted_at' => 'datetime',
            'decided_at' => 'datetime',
            'meta' => 'array',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function steps(): HasMany
    {
        return $this->hasMany(AiActionStep::class, 'plan_id');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(AiActionApproval::class, 'plan_id');
    }
}
