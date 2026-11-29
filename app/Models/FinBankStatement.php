<?php

declare(strict_types=1);

namespace App\Models;

use App\Shared\Enums\FinBankStatementStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * FIN-03: импортированная выписка. Строки не меняют журнал доходов —
 * сверка лишь связывает их с уже существующими платежами.
 */
class FinBankStatement extends Model
{
    protected $table = 'fin_bank_statements';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => FinBankStatementStatus::class,
            'opening_balance' => 'decimal:2',
            'closing_balance' => 'decimal:2',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(FinAccount::class, 'fin_account_id');
    }

    public function importer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by');
    }

    /** @return HasMany<FinBankStatementLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(FinBankStatementLine::class, 'statement_id');
    }
}
