<?php

declare(strict_types=1);

namespace App\Models;

use App\Shared\Enums\PurchaseQuoteStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * PROC-02: предложение поставщика по заявке на закупку.
 */
class PurchaseQuote extends Model
{
    protected $table = 'purchase_quotes';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => PurchaseQuoteStatus::class,
            'quoted_at' => 'date',
            'valid_until' => 'date',
            'total' => 'decimal:2',
            'submitted_at' => 'datetime',
            'selected_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function requisition(): BelongsTo
    {
        return $this->belongsTo(PurchaseRequisition::class, 'requisition_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    public function selector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'selected_by_user_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<PurchaseQuoteItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(PurchaseQuoteItem::class, 'quote_id');
    }
}
