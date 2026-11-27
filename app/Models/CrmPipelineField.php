<?php

declare(strict_types=1);

namespace App\Models;

use App\Shared\Enums\CrmPipelineFieldType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Поле сделки, заданное администратором воронки. Значения лежат в crm_deals.metadata. */
class CrmPipelineField extends Model
{
    protected $table = 'crm_pipeline_fields';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'type' => CrmPipelineFieldType::class,
            'options' => 'array',
            'is_required' => 'bool',
            'score_weight' => 'decimal:2',
            'sort_order' => 'integer',
            'is_active' => 'bool',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }
}
