<?php

declare(strict_types=1);

namespace App\Models;

use App\Shared\Enums\FinBankMatchRule;
use App\Shared\Enums\FinBankStatementLineStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * FIN-03: строка выписки до явной сверки. match_* заполняются только
 * сервисом сверки; сумма хранится со знаком (+ приход, − расход).
 */
class FinBankStatementLine extends Model
{
    protected $table = 'fin_bank_statement_lines';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => FinBankStatementLineStatus::class,
            'match_rule' => FinBankMatchRule::class,
            'amount' => 'decimal:2',
            'match_score' => 'integer',
            'matched_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function statement(): BelongsTo
    {
        return $this->belongsTo(FinBankStatement::class, 'statement_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(FinPayment::class, 'matched_payment_id');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(FinTransaction::class, 'matched_transaction_id');
    }
}
