<?php

declare(strict_types=1);

namespace App\Domains\Finance\Services;

use App\Models\Company;
use App\Models\FinAccount;
use App\Models\FinInvoice;
use App\Models\FinTransaction;
use App\Shared\Enums\FinDirection;
use App\Shared\Enums\FinInvoiceStatus;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Throwable;

/**
 * FIN-03: детерминированный прогноз денежного потока по месяцам и валютам.
 * Legacy-документы не получают валюту и не смешиваются с проводками; курс
 * берётся только на конец месяца, отсутствующий курс даёт null, а не старый.
 */
final class CashFlowForecastService
{
    public function __construct(protected ExchangeRateService $rates) {}

    /**
     * @return array<string, mixed>
     */
    public function forecast(int $companyId, ?string $from = null, int $months = 6): array
    {
        $months = max(1, min(12, $months));
        $start = $this->startMonth($from);
        $windowStart = $start->toDateString();
        $lastMonth = $start->addMonthsNoOverflow($months - 1);
        $windowEnd = $lastMonth->endOfMonth()->toDateString();

        $baseCurrency = strtoupper(trim((string) (Company::query()->whereKey($companyId)->value('base_currency') ?: 'TJS')));
        if (preg_match('/^[A-Z]{3}$/', $baseCurrency) !== 1) {
            $baseCurrency = 'TJS';
        }

        /** @var array<int, string> $currencyByAccount */
        $currencyByAccount = [];
        /** @var array<string, int> $openingCents */
        $openingCents = [];

        $accounts = FinAccount::query()
            ->where('company_id', $companyId)
            ->orderBy('id')
            ->get(['id', 'currency', 'opening_balance']);

        foreach ($accounts as $account) {
            $currency = strtoupper(trim((string) $account->currency));
            if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
                continue;
            }

            $currencyByAccount[(int) $account->id] = $currency;
            $openingCents[$currency] = ($openingCents[$currency] ?? 0) + $this->cents($account->opening_balance);
        }

        // Остатки на начало окна: проводки строго до from.
        $priorFlows = FinTransaction::query()
            ->where('company_id', $companyId)
            ->where('occurred_at', '<', $windowStart)
            ->orderBy('id')
            ->get(['account_id', 'direction', 'amount']);

        foreach ($priorFlows as $flow) {
            $currency = $currencyByAccount[(int) $flow->account_id] ?? null;
            if ($currency === null) {
                continue;
            }

            $openingCents[$currency] += $this->signedCents($flow);
        }

        /** @var array<string, array<string, array{income: int, expense: int}>> $flowCents */
        $flowCents = [];
        $flows = FinTransaction::query()
            ->where('company_id', $companyId)
            ->whereBetween('occurred_at', [$windowStart, $windowEnd])
            ->orderBy('id')
            ->get(['account_id', 'occurred_at', 'direction', 'amount']);

        foreach ($flows as $flow) {
            $currency = $currencyByAccount[(int) $flow->account_id] ?? null;
            if ($currency === null) {
                continue;
            }

            $month = substr($this->dateKey($flow->occurred_at), 0, 7);
            $direction = $this->directionValue($flow->direction);
            $field = $direction === FinDirection::Income->value ? 'income' : 'expense';
            $flowCents[$month][$currency] ??= ['income' => 0, 'expense' => 0];
            $flowCents[$month][$currency][$field] += $this->cents($flow->amount);
        }

        /** @var array<string, array{receipts: int, payments: int}> $legacyCents */
        $legacyCents = [];
        $invoices = FinInvoice::query()
            ->where('fin_invoices.company_id', $companyId)
            ->where('fin_invoices.status', FinInvoiceStatus::Issued->value)
            ->whereNotNull('fin_invoices.due_date')
            ->whereBetween('fin_invoices.due_date', [$windowStart, $windowEnd])
            ->withSum([
                'payments as paid_total' => static fn ($query) => $query->where('company_id', $companyId),
            ], 'amount')
            ->orderBy('fin_invoices.id')
            ->get(['fin_invoices.id', 'fin_invoices.due_date', 'fin_invoices.amount',
                'fin_invoices.supplier_id', 'fin_invoices.purchase_order_id']);

        foreach ($invoices as $invoice) {
            $remaining = max(0, $this->cents($invoice->amount) - $this->cents($invoice->paid_total ?? 0));
            if ($remaining === 0) {
                continue;
            }

            $month = substr($this->dateKey($invoice->due_date), 0, 7);
            $legacyCents[$month] ??= ['receipts' => 0, 'payments' => 0];
            $field = $invoice->supplier_id !== null || $invoice->purchase_order_id !== null ? 'payments' : 'receipts';
            $legacyCents[$month][$field] += $remaining;
        }

        /** @var array<string, int> $previousClosing */
        $previousClosing = $openingCents;
        /** @var array<string, array<string, mixed>> $result */
        $result = [];
        /** @var array<string, array<string, mixed>> $legacyResult */
        $legacyResult = [];

        for ($index = 0; $index < $months; $index++) {
            $cursor = $start->addMonthsNoOverflow($index);
            $key = $cursor->format('Y-m');
            $monthEnd = $cursor->endOfMonth()->toDateString();

            $currencies = array_keys($openingCents);
            foreach (array_keys($flowCents[$key] ?? []) as $currency) {
                if (! in_array($currency, $currencies, true)) {
                    $currencies[] = $currency;
                }
            }
            sort($currencies, SORT_STRING);

            /** @var array<string, array{opening: float, income: float, expense: float, net: float, closing: float}> $byCurrency */
            $byCurrency = [];
            /** @var array<string, int> $baseCents */
            $baseCents = [];
            $convertible = true;

            foreach ($currencies as $currency) {
                $opening = $previousClosing[$currency] ?? 0;
                $income = $flowCents[$key][$currency]['income'] ?? 0;
                $expense = $flowCents[$key][$currency]['expense'] ?? 0;
                $net = $income - $expense;
                $closing = $opening + $net;

                $values = [
                    'opening' => $this->amount($opening),
                    'income' => $this->amount($income),
                    'expense' => $this->amount($expense),
                    'net' => $this->amount($net),
                    'closing' => $this->amount($closing),
                ];
                $byCurrency[$currency] = $values;

                foreach ($values as $field => $value) {
                    $converted = $this->rates->convert($value, $currency, $baseCurrency, $monthEnd, $companyId);
                    if ($converted === null) {
                        $convertible = false;

                        continue;
                    }
                    $baseCents[$field] = ($baseCents[$field] ?? 0) + $this->cents($converted);
                }

                $previousClosing[$currency] = $closing;
            }

            $legacy = [
                'receipts' => $this->amount($legacyCents[$key]['receipts'] ?? 0),
                'payments' => $this->amount($legacyCents[$key]['payments'] ?? 0),
                'currency' => null,
                'converted' => null,
            ];
            $legacyResult[$key] = $legacy;

            $result[$key] = [
                'month' => $key,
                'start' => $cursor->startOfMonth()->toDateString(),
                'end' => $monthEnd,
                'by_currency' => $byCurrency,
                'base_currency_totals' => $convertible ? [
                    'opening' => $this->amount($baseCents['opening'] ?? 0),
                    'income' => $this->amount($baseCents['income'] ?? 0),
                    'expense' => $this->amount($baseCents['expense'] ?? 0),
                    'net' => $this->amount($baseCents['net'] ?? 0),
                    'closing' => $this->amount($baseCents['closing'] ?? 0),
                ] : null,
                'legacy_documents' => $legacy,
            ];
        }

        return [
            'from' => $windowStart,
            'months_count' => $months,
            'base_currency' => $baseCurrency,
            'currencies' => $this->sortedCurrencies($openingCents, $flowCents),
            'months' => $result,
            'legacy_documents' => $legacyResult,
            'limits' => [
                __('Реального банковского API нет: выписки загружаются только из CSV.'),
                __('Прогноз не создаёт проводки и не меняет баланс счетов.'),
                __('У legacy-документов нет валюты: они показаны отдельно, без конвертации.'),
                __('При отсутствии курса сумма в базовой валюте не подменяется старой и показывает «—».'),
            ],
        ];
    }

    private function startMonth(?string $from): CarbonImmutable
    {
        $start = CarbonImmutable::now()->startOfMonth();
        if ($from === null || trim($from) === '') {
            return $start;
        }

        $value = trim($from);
        if (preg_match('/^\d{4}-\d{2}$/', $value) === 1) {
            $value .= '-01';
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return $start;
        }

        try {
            $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $value);

            return $parsed !== false && $parsed->format('Y-m-d') === $value
                ? $parsed->startOfMonth()
                : $start;
        } catch (Throwable) {
            return $start;
        }
    }

    private function cents(mixed $value): int
    {
        return (int) round(((float) $value) * 100);
    }

    private function amount(int $cents): float
    {
        return round($cents / 100, 2);
    }

    private function signedCents(FinTransaction $flow): int
    {
        return $this->cents($flow->amount) * ($this->directionValue($flow->direction) === FinDirection::Income->value ? 1 : -1);
    }

    private function directionValue(mixed $direction): string
    {
        return $direction instanceof FinDirection ? $direction->value : (string) $direction;
    }

    private function dateKey(mixed $date): string
    {
        if ($date instanceof DateTimeInterface) {
            return $date->format('Y-m-d');
        }

        return substr((string) $date, 0, 10);
    }

    /**
     * @param  array<string, int>  $openingCents
     * @param  array<string, array<string, array{income: int, expense: int}>>  $flowCents
     * @return list<string>
     */
    private function sortedCurrencies(array $openingCents, array $flowCents): array
    {
        $currencies = array_keys($openingCents);
        foreach ($flowCents as $month) {
            foreach (array_keys($month) as $currency) {
                if (! in_array($currency, $currencies, true)) {
                    $currencies[] = $currency;
                }
            }
        }
        sort($currencies, SORT_STRING);

        return $currencies;
    }
}
