<?php

declare(strict_types=1);

namespace App\Domains\Finance\Services;

use App\Domains\Audit\Services\AuditService;
use App\Models\FinBankStatement;
use App\Models\FinBankStatementLine;
use App\Models\FinPayment;
use App\Models\User;
use App\Shared\Enums\FinBankMatchRule;
use App\Shared\Enums\FinBankStatementLineStatus;
use App\Shared\Enums\FinBankStatementStatus;
use App\Support\TenantGuard;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * FIN-03: детерминированная сверка выписки с уже существующими платежами.
 * Журнал доходов/расходов не меняется: строка только получает ссылку на платёж.
 */
final class BankReconciliationService
{
    public function __construct(protected AuditService $audit) {}

    /**
     * @return array{matched: int, ambiguous: int, unmatched: int}
     */
    public function reconcile(FinBankStatement $statement, ?User $actor): array
    {
        $this->ensureTenant((int) $statement->company_id, $actor);

        return DB::transaction(function () use ($statement, $actor): array {
            $companyId = (int) $statement->company_id;
            $statement = FinBankStatement::query()
                ->where('company_id', $companyId)
                ->whereKey($statement->id)
                ->lockForUpdate()
                ->firstOrFail();

            $lines = FinBankStatementLine::query()
                ->where('company_id', $companyId)
                ->where('statement_id', $statement->id)
                ->where('status', FinBankStatementLineStatus::Unmatched->value)
                ->orderBy('row_number')
                ->orderBy('id')
                ->get();

            $excludedPayments = $this->matchedPaymentIds($companyId);
            $matched = 0;
            $ambiguous = 0;
            $unmatched = 0;

            foreach ($lines as $line) {
                $candidates = $this->candidates($companyId, (int) $statement->fin_account_id, $line);

                $decision = $this->decide($line, $candidates, $excludedPayments);
                if ($decision['status'] === 'matched') {
                    /** @var FinPayment $payment */
                    $payment = $decision['payment'];
                    $this->applyMatch($line, $payment, $decision['rule'], (int) $decision['score'], $actor, $companyId);
                    $excludedPayments[] = (int) $payment->id;
                    $matched++;
                } elseif ($decision['status'] === 'ambiguous') {
                    $this->applyAmbiguous($line);
                    $ambiguous++;
                } else {
                    $this->applyUnmatched($line);
                    $unmatched++;
                }
            }

            $this->refreshStatement($statement, $companyId);

            return ['matched' => $matched, 'ambiguous' => $ambiguous, 'unmatched' => $unmatched];
        });
    }

    /** Сброс совпадения: строка снова участвует в сверке, проводки не меняются. */
    public function unmatch(FinBankStatementLine $line, ?User $actor): void
    {
        $companyId = (int) $line->company_id;
        $this->ensureTenant($companyId, $actor);

        DB::transaction(function () use ($line, $actor, $companyId): void {
            $line = FinBankStatementLine::query()
                ->where('company_id', $companyId)
                ->whereKey($line->id)
                ->lockForUpdate()
                ->firstOrFail();

            $statement = FinBankStatement::query()
                ->where('company_id', $companyId)
                ->whereKey($line->statement_id)
                ->lockForUpdate()
                ->firstOrFail();

            $previous = [
                'payment_id' => $line->matched_payment_id,
                'transaction_id' => $line->matched_transaction_id,
                'rule' => $line->match_rule?->value,
            ];

            $line->forceFill([
                'status' => FinBankStatementLineStatus::Unmatched,
                'matched_payment_id' => null,
                'matched_transaction_id' => null,
                'match_rule' => null,
                'match_score' => null,
                'matched_at' => null,
                'notes' => null,
            ])->save();

            $this->audit->log($actor, 'finance.statement_line_unmatched', 'fin_bank_statement_line', $line->id, $previous, null, null, $companyId);
            $this->refreshStatement($statement, $companyId);
        });
    }

    private function ensureTenant(int $companyId, ?User $actor): void
    {
        if ($actor !== null) {
            TenantGuard::ensureCompany($companyId, $actor->employee);
        }
    }

    /** @return array<int, int> */
    private function matchedPaymentIds(int $companyId): array
    {
        return FinBankStatementLine::query()
            ->where('company_id', $companyId)
            ->whereNotNull('matched_payment_id')
            ->pluck('matched_payment_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
    }

    /** @return Collection<int, FinPayment> */
    private function candidates(int $companyId, int $accountId, FinBankStatementLine $line): Collection
    {
        try {
            $bookedAt = CarbonImmutable::createFromFormat('!Y-m-d', (string) $line->booked_at);
            if ($bookedAt === false) {
                throw new \InvalidArgumentException('invalid date');
            }
        } catch (Throwable) {
            return collect();
        }

        return FinPayment::query()
            ->join('fin_transactions as flow', 'flow.id', '=', 'fin_payments.transaction_id')
            ->where('fin_payments.company_id', $companyId)
            ->where('flow.company_id', $companyId)
            ->where('fin_payments.account_id', $accountId)
            ->whereNotNull('fin_payments.transaction_id')
            ->whereRaw('ABS(flow.amount - ?) < 0.005', [(float) $line->amount])
            ->whereBetween('fin_payments.paid_at', [
                $bookedAt->subDays(3)->toDateString(),
                $bookedAt->addDays(3)->toDateString(),
            ])
            ->where('flow.direction', (string) $line->direction)
            ->orderBy('fin_payments.id')
            ->select('fin_payments.*', 'flow.description as transaction_description')
            ->get();
    }

    /**
     * @param  Collection<int, FinPayment>  $candidates
     * @param  array<int, int>  $excludedPayments
     * @return array{status: string, payment?: FinPayment, rule?: FinBankMatchRule, score?: int}
     */
    private function decide(FinBankStatementLine $line, Collection $candidates, array $excludedPayments): array
    {
        $available = $candidates->reject(static fn (FinPayment $payment): bool => in_array((int) $payment->id, $excludedPayments, true));

        $reference = trim((string) $line->reference);
        if ($reference !== '') {
            $byReference = $available->filter(function (FinPayment $payment) use ($reference): bool {
                return $this->sameValue($payment->reference, $reference)
                    || $this->sameValue($payment->business_key, $reference);
            });

            if ($byReference->count() === 1) {
                return [
                    'status' => 'matched',
                    'payment' => $byReference->first(),
                    'rule' => FinBankMatchRule::Reference,
                    'score' => 100,
                ];
            }
            if ($byReference->count() > 1) {
                return ['status' => 'ambiguous'];
            }
        }

        $lineTokens = $this->tokens((string) $line->description);
        $byDescription = $available->filter(function (FinPayment $payment) use ($lineTokens): bool {
            $candidateTokens = $this->tokens(
                ((string) ($payment->transaction_description ?? '')).' '.((string) ($payment->reference ?? '')),
            );

            return array_intersect($lineTokens, $candidateTokens) !== [];
        });

        if ($byDescription->count() === 1) {
            return [
                'status' => 'matched',
                'payment' => $byDescription->first(),
                'rule' => FinBankMatchRule::AmountDateDescription,
                'score' => 60,
            ];
        }
        if ($byDescription->count() > 1) {
            return ['status' => 'ambiguous'];
        }

        return ['status' => 'unmatched'];
    }

    private function applyMatch(
        FinBankStatementLine $line,
        FinPayment $payment,
        FinBankMatchRule $rule,
        int $score,
        ?User $actor,
        int $companyId,
    ): void {
        $line->forceFill([
            'status' => FinBankStatementLineStatus::Matched,
            'matched_payment_id' => (int) $payment->id,
            'matched_transaction_id' => (int) $payment->transaction_id,
            'match_rule' => $rule,
            'match_score' => $score,
            'matched_at' => now(),
            'notes' => null,
        ])->save();

        $this->audit->log($actor, 'finance.statement_line_matched', 'fin_bank_statement_line', $line->id, null, [
            'payment_id' => (int) $payment->id,
            'transaction_id' => (int) $payment->transaction_id,
            'rule' => $rule->value,
            'score' => $score,
        ], null, $companyId);
    }

    private function applyAmbiguous(FinBankStatementLine $line): void
    {
        $line->forceFill([
            'status' => FinBankStatementLineStatus::Unmatched,
            'matched_payment_id' => null,
            'matched_transaction_id' => null,
            'match_rule' => null,
            'match_score' => null,
            'matched_at' => null,
            'notes' => 'ambiguous',
        ])->save();
    }

    private function applyUnmatched(FinBankStatementLine $line): void
    {
        $line->forceFill(['notes' => null])->save();
    }

    private function refreshStatement(FinBankStatement $statement, int $companyId): void
    {
        $counts = FinBankStatementLine::query()
            ->where('company_id', $companyId)
            ->where('statement_id', $statement->id)
            ->selectRaw(
                "SUM(CASE WHEN status = 'unmatched' THEN 1 ELSE 0 END) as unmatched, "
                ."SUM(CASE WHEN status = 'matched' THEN 1 ELSE 0 END) as matched",
            )
            ->first();

        $unmatched = (int) ($counts?->getAttribute('unmatched') ?? 0);
        $matched = (int) ($counts?->getAttribute('matched') ?? 0);

        $statement->forceFill([
            'matched_count' => $matched,
            'status' => $unmatched === 0
                ? FinBankStatementStatus::Reconciled
                : FinBankStatementStatus::Draft,
        ])->save();
    }

    private function sameValue(mixed $actual, string $expected): bool
    {
        return $actual !== null && trim((string) $actual) === $expected;
    }

    /** @return list<string> */
    private function tokens(string $text): array
    {
        $parts = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter(
            $parts,
            static fn (string $token): bool => mb_strlen($token, 'UTF-8') >= 3,
        ));
    }
}
