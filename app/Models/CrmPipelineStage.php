<?php

declare(strict_types=1);

namespace App\Models;

use App\Shared\Enums\CrmDealStage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Настраиваемая стадия воронки CRM. Legacy-стадия хранится для старых отчётов. */
class CrmPipelineStage extends Model
{
    protected $table = 'crm_pipeline_stages';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'sort_order' => 'integer',
            'probability' => 'integer',
            'legacy_stage' => CrmDealStage::class,
            'is_closed' => 'bool',
            'is_won' => 'bool',
            'sla_hours' => 'integer',
            'is_active' => 'bool',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    /** @return HasMany<CrmPipelineTransition, $this> */
    public function transitionsFrom(): HasMany
    {
        return $this->hasMany(CrmPipelineTransition::class, 'from_stage_id');
    }

    /** @return HasMany<CrmPipelineTransition, $this> */
    public function transitionsTo(): HasMany
    {
        return $this->hasMany(CrmPipelineTransition::class, 'to_stage_id');
    }

    /** @return HasMany<CrmDeal, $this> */
    public function deals(): HasMany
    {
        return $this->hasMany(CrmDeal::class, 'pipeline_stage_id');
    }
}
