<?php

declare(strict_types=1);

namespace App\Models;

use App\Shared\Enums\PurchaseRequisitionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * PROC-02: заявка на закупку. Все суммы/деньги между поставщиками считаются
 * только в сервисе; модель хранит состояние и связи.
 */
class PurchaseRequisition extends Model
{
    protected $table = 'purchase_requisitions';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => PurchaseRequisitionStatus::class,
            'needed_by_date' => 'date',
            'approved_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'requester_employee_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function convertedOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'converted_purchase_order_id');
    }

    /** @return HasMany<PurchaseRequisitionItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(PurchaseRequisitionItem::class, 'requisition_id');
    }

    /** @return HasMany<PurchaseQuote, $this> */
    public function quotes(): HasMany
    {
        return $this->hasMany(PurchaseQuote::class, 'requisition_id');
    }

    public function selectedQuote(): HasOne
    {
        return $this->hasOne(PurchaseQuote::class, 'requisition_id')
            ->where('status', 'selected');
    }
}
