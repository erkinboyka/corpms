<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * REG-01: налоговые данные ведомости, введённые пользователем.
 * `rate` — справочная ставка из документа, `amount` — сумма к удержанию.
 * Сумма никогда не пересчитывается из ставки.
 */
final class PayrollTaxData extends Model
{
    protected $table = 'payroll_tax_data';

    protected $guarded = [];

    protected $casts = [
        'rate' => 'float',
        'amount' => 'float',
        'provided_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(PayrollPeriod::class, 'period_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function component(): BelongsTo
    {
        return $this->belongsTo(SalaryComponent::class, 'component_id');
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'provided_by');
    }
}
