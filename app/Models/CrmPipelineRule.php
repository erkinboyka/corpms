<?php

declare(strict_types=1);

namespace App\Models;

use App\Shared\Enums\CrmAssignmentStrategy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Правила воронки компании: назначение, дубли и вес стадии в скоринге. */
class CrmPipelineRule extends Model
{
    protected $table = 'crm_pipeline_rules';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'assignment_strategy' => CrmAssignmentStrategy::class,
            'default_owner_id' => 'integer',
            'duplicate_window_days' => 'integer',
            'match_title' => 'bool',
            'match_amount' => 'bool',
            'score_stage_weight' => 'decimal:2',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function defaultOwner(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'default_owner_id');
    }
}
