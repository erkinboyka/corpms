<?php

declare(strict_types=1);

namespace App\Domains\Sales\Services;

use App\Domains\Analytics\Services\AnalyticsService;
use App\Domains\Crm\Services\CrmPipelineService;
use App\Models\CrmDeal;
use App\Models\CrmPipelineStage;
use App\Models\Employee;
use App\Models\FinInvoice;
use App\Models\FinPayment;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\SalesQuote;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Models\StockMovement;
use App\Models\User;
use App\Shared\Enums\CrmDealStage;
use App\Shared\Enums\ProductKind;
use App\Shared\Enums\SalesOrderStatus;
use App\Shared\Enums\SalesQuoteStatus;
use App\Shared\Enums\SalesReturnStatus;
use App\Support\PermissionService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Sales dashboard: scoped KPI, конверсия, forecast, stale deals и сверка цепочки.
 *
 * Все выборки начинаются с компании и scope права sales.view; CRM-блок
 * дополнительно проверяет crm.view. Денежные суммы не конвертируются:
 * базовая валюта продаж — TJS, сверка работает с документами одной компании.
 */
final class SalesDashboardService
{
    private const DEFAULT_PERIOD_DAYS = 90;

    private const DEFAULT_STALE_DAYS = 14;

    private const DEFAULT_LIMIT = 10;

    public function __construct(
        protected PermissionService $permissions,
        protected AnalyticsService $analytics,
        protected CrmPipelineService $pipeline,
    ) {}

    /**
     * Веб-отчёт: scope берётся из прав пользователя, CRM-блок — из crm.view.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function forUser(User $user, int $companyId, array $filters = []): array
    {
        $scope = $this->permissions->can($user, 'sales.view');
        if ($scope === false) {
            throw ValidationException::withMessages(['permission' => __('Недостаточно прав для просмотра продаж')]);
        }

        $employees = $this->analytics->accessibleEmployees($user, 'sales.view')['employees'];

        return $this->report(
            $companyId,
            $employees,
            $scope->value,
            $this->permissions->check($user, 'crm.view'),
            $filters,
        );
    }

    /**
     * API-отчёт: scope и CRM-доступ задаёт вызывающий код на основе abilities токена.
     *
     * @param  Collection<int, Employee>  $employees
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function forScope(int $companyId, Collection $employees, string $scope, bool $canViewCrm, array $filters = []): array
    {
        return $this->report($companyId, $employees, $scope, $canViewCrm, $filters);
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function report(int $companyId, Collection $employees, string $scope, bool $canViewCrm, array $filters): array
    {
        $now = CarbonImmutable::now();
        $periodDays = $this->intOption($filters['period_days'] ?? null, 7, 365, self::DEFAULT_PERIOD_DAYS);
        $staleDays = $this->intOption($filters['stale_days'] ?? null, 1, 365, self::DEFAULT_STALE_DAYS);
        $limit = $this->intOption($filters['limit'] ?? null, 1, 50, self::DEFAULT_LIMIT);

        $employeeIds = $employees->pluck('id')->map(static fn ($id): int => (int) $id)->filter()->values()->all();
        $userIds = $employees->pluck('user_id')->map(static fn ($id): int => (int) $id)->filter()->values()->all();

        $deals = $canViewCrm ? $this->dealQuery($companyId, $employeeIds, $userIds) : null;
        $quotes = $this->documentQuery(SalesQuote::query(), $companyId, $userIds);
        $orders = $this->documentQuery(SalesOrder::query(), $companyId, $userIds);
        $orderIds = (clone $orders)->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        $openDeals = $deals === null ? null : (clone $deals)->open();
        $staleCutoff = $now->subDays($staleDays);
        $staleQuery = $openDeals === null
            ? null
            : (clone $openDeals)->where('updated_at', '<', $staleCutoff);
        $slaBreached = $openDeals === null ? 0 : (clone $openDeals)->whereNotNull('sla_breached_at')->count();

        $paidAmount = (float) FinPayment::query()
            ->join('fin_invoices', 'fin_invoices.id', '=', 'fin_payments.invoice_id')
            ->where('fin_payments.company_id', $companyId)
            ->whereNotNull('fin_invoices.sales_order_id')
            ->when($orderIds === [], static fn (Builder $query) => $query->whereRaw('1 = 0'), static fn (Builder $query) => $query->whereIn('fin_invoices.sales_order_id', $orderIds))
            ->sum('fin_payments.amount');

        $returnsAmount = (float) SalesReturn::query()
            ->where('company_id', $companyId)
            ->whereIn('order_id', $orderIds)
            ->where('status', SalesReturnStatus::Confirmed->value)
            ->sum('amount');

        $kpis = [
            'open_deals' => $this->kpi(
                __('Открытые сделки'),
                $openDeals === null ? null : (clone $openDeals)->count(),
                'count',
            ),
            'open_deals_amount' => $this->kpi(
                __('Сумма открытых сделок'),
                $openDeals === null ? null : round((float) (clone $openDeals)->sum('amount'), 2),
                'money',
            ),
            'won_month' => $this->kpi(
                __('Выиграно за месяц'),
                $openDeals === null ? null : round((float) (clone $deals)
                    ->where('stage', CrmDealStage::Won->value)
                    ->whereBetween('closed_at', [$now->startOfMonth()->toDateString(), $now->endOfMonth()->toDateString()])
                    ->sum('amount'), 2),
                'money',
            ),
            'sla_breached' => $this->kpi(__('Нарушения SLA'), $deals === null ? null : $slaBreached, 'count'),
            'stale_deals' => $this->kpi(
                __('Застарелые сделки'),
                $staleQuery === null ? null : (clone $staleQuery)->count(),
                'count',
            ),
            'open_quotes' => $this->kpi(__('Открытые предложения'), (clone $quotes)->open()->count(), 'count'),
            'open_orders' => $this->kpi(__('Открытые заказы'), (clone $orders)->open()->count(), 'count'),
            'shipped_orders' => $this->kpi(
                __('Отгруженные заказы'),
                (clone $orders)->whereNotNull('shipped_at')->count(),
                'count',
            ),
            'paid_amount' => $this->kpi(__('Оплачено по заказам'), round($paidAmount, 2), 'money'),
            'returns_amount' => $this->kpi(__('Подтверждённые возвраты'), round($returnsAmount, 2), 'money'),
        ];

        return [
            'scope' => [
                'value' => $scope,
                'employees' => count($employeeIds),
                'label' => match ($scope) {
                    'company' => __('Вся компания'),
                    'department' => __('Отдел'),
                    default => __('Только я'),
                },
            ],
            'period_days' => $periodDays,
            'stale_days' => $staleDays,
            'can_view_crm' => $canViewCrm,
            'kpis' => $kpis,
            'conversion' => $this->conversion($companyId, $deals, $quotes, $orders, $orderIds, $now->subDays($periodDays)),
            'forecast' => $deals === null
                ? ['available' => false, 'weighted_total' => null, 'open_amount' => null, 'by_stage' => [], 'by_month' => []]
                : $this->forecast($companyId, $deals),
            'stale_deals' => $staleQuery === null ? [] : $this->staleDeals($staleQuery, $now, $limit),
            'reconciliation' => $this->reconciliation($companyId, $orders, $orderIds, $userIds, $limit),
        ];
    }

    /** @param array<int, int> $employeeIds @param array<int, int> $userIds */
    private function dealQuery(int $companyId, array $employeeIds, array $userIds): Builder
    {
        $query = CrmDeal::query()->where('company_id', $companyId);

        if ($employeeIds === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(static function (Builder $query) use ($employeeIds, $userIds): void {
            $query->whereIn('owner_id', $employeeIds);
            if ($userIds === []) {
                $query->whereRaw('1 = 0');

                return;
            }
            $query->orWhere(static function (Builder $sub) use ($userIds): void {
                $sub->whereNull('owner_id')->whereIn('created_by', $userIds);
            });
        });
    }

    /** @param array<int, int> $userIds */
    private function documentQuery(Builder $query, int $companyId, array $userIds): Builder
    {
        $query->where('company_id', $companyId);
        if ($userIds === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('created_by', $userIds);
    }

    /** @return array{label: string, value: int|float|null, unit: string} */
    private function kpi(string $label, int|float|null $value, string $unit): array
    {
        return ['label' => $label, 'value' => $value, 'unit' => $unit];
    }

    /**
     * @param  Builder<CrmDeal>|null  $deals
     * @param  Builder<SalesQuote>  $quotes
     * @param  Builder<SalesOrder>  $orders
     * @param  array<int, int>  $orderIds
     * @return array<string, array<string, mixed>>
     */
    private function conversion(
        int $companyId,
        ?Builder $deals,
        Builder $quotes,
        Builder $orders,
        array $orderIds,
        CarbonImmutable $from,
    ): array {
        $quoteRows = (clone $quotes)->where('created_at', '>=', $from)->get(['id', 'status']);
        $quoteConverted = $quoteRows->filter(static fn (SalesQuote $quote): bool => $quote->status === SalesQuoteStatus::Converted)->count();

        $periodOrderIds = (clone $orders)->where('created_at', '>=', $from)->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $invoiced = $periodOrderIds === [] ? 0 : FinInvoice::query()
            ->where('company_id', $companyId)
            ->whereIn('sales_order_id', $periodOrderIds)
            ->distinct()
            ->count('sales_order_id');

        $invoiceRows = FinInvoice::query()
            ->where('company_id', $companyId)
            ->whereIn('sales_order_id', $periodOrderIds)
            ->get(['id', 'amount']);
        $invoiceIds = $invoiceRows->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $paidSums = $invoiceIds === [] ? collect() : FinPayment::query()
            ->where('company_id', $companyId)
            ->whereIn('invoice_id', $invoiceIds)
            ->selectRaw('invoice_id, sum(amount) as paid')
            ->groupBy('invoice_id')
            ->pluck('paid', 'invoice_id');
        $paidInvoices = $invoiceRows->filter(static function (FinInvoice $invoice) use ($paidSums): bool {
            return (float) $invoice->amount > 0 && (float) ($paidSums->get($invoice->id, 0)) + 0.01 >= (float) $invoice->amount;
        })->count();

        $closed = $deals === null ? collect() : (clone $deals)
            ->whereNotNull('closed_at')
            ->where('closed_at', '>=', $from->toDateString())
            ->get(['stage']);
        $won = $closed->filter(static fn (CrmDeal $deal): bool => $deal->stage === CrmDealStage::Won)->count();

        return [
            'quote_to_order' => $this->rate(__('Предложение → заказ'), $quoteConverted, $quoteRows->count()),
            'order_to_invoice' => $this->rate(__('Заказ → счёт'), $invoiced, count($periodOrderIds)),
            'invoice_to_paid' => $this->rate(__('Счёт → оплата'), $paidInvoices, $invoiceRows->count()),
            'deal_win' => $this->rate(__('Сделка → выигрыш'), $won, $closed->count()),
        ];
    }

    /** @return array{label: string, converted: int, total: int, percent: float|null} */
    private function rate(string $label, int $converted, int $total): array
    {
        return [
            'label' => $label,
            'converted' => $converted,
            'total' => $total,
            'percent' => $total > 0 ? round(100 * $converted / $total, 1) : null,
        ];
    }

    /** @param Builder<CrmDeal> $deals @return array<string, mixed> */
    private function forecast(int $companyId, Builder $deals): array
    {
        $stages = $this->pipeline->stages($companyId)->keyBy(static fn (CrmPipelineStage $stage): string => $stage->code);
        $rows = (clone $deals)->open()->with('pipelineStage')->get(['id', 'title', 'amount', 'probability', 'expected_close_date', 'pipeline_stage_id', 'stage']);
        $byStage = [];
        $byMonth = [];
        $weightedTotal = 0.0;
        $openAmount = 0.0;

        foreach ($rows as $deal) {
            $code = $deal->pipelineStage?->code ?? $deal->stage->value;
            /** @var CrmPipelineStage|null $stage */
            $stage = $stages->get($code);
            $probability = $stage?->probability ?? (int) $deal->probability;
            $amount = round((float) $deal->amount, 2);
            $weighted = round($amount * $probability / 100, 2);
            $openAmount += $amount;
            $weightedTotal += $weighted;

            if (! isset($byStage[$code])) {
                $byStage[$code] = [
                    'code' => $code,
                    'name' => $stage?->name ?? $code,
                    'probability' => $probability,
                    'count' => 0,
                    'amount' => 0.0,
                    'weighted' => 0.0,
                ];
            }
            $byStage[$code]['count']++;
            $byStage[$code]['amount'] = round($byStage[$code]['amount'] + $amount, 2);
            $byStage[$code]['weighted'] = round($byStage[$code]['weighted'] + $weighted, 2);

            $month = $deal->expected_close_date?->format('Y-m') ?? 'unscheduled';
            if (! isset($byMonth[$month])) {
                $byMonth[$month] = ['month' => $month, 'count' => 0, 'amount' => 0.0, 'weighted' => 0.0];
            }
            $byMonth[$month]['count']++;
            $byMonth[$month]['amount'] = round($byMonth[$month]['amount'] + $amount, 2);
            $byMonth[$month]['weighted'] = round($byMonth[$month]['weighted'] + $weighted, 2);
        }

        $stageRows = array_values($byStage);
        usort($stageRows, static fn (array $a, array $b): int => $b['weighted'] <=> $a['weighted']);
        $monthRows = array_values($byMonth);
        usort($monthRows, static fn (array $a, array $b): int => strcmp((string) $a['month'], (string) $b['month']));

        return [
            'available' => true,
            'open_amount' => round($openAmount, 2),
            'weighted_total' => round($weightedTotal, 2),
            'by_stage' => $stageRows,
            'by_month' => $monthRows,
        ];
    }

    /** @param Builder<CrmDeal> $query @return array<int, array<string, mixed>> */
    private function staleDeals(Builder $query, CarbonImmutable $now, int $limit): array
    {
        return $query->with(['client', 'owner', 'pipelineStage'])
            ->orderBy('updated_at')
            ->limit($limit)
            ->get()
            ->map(static function (CrmDeal $deal) use ($now): array {
                $updated = $deal->updated_at;

                return [
                    'id' => (int) $deal->id,
                    'title' => $deal->title,
                    'client' => $deal->client?->name,
                    'owner' => $deal->owner === null
                        ? null
                        : (trim(($deal->owner->last_name ?? '').' '.($deal->owner->first_name ?? '')) ?: null),
                    'stage' => $deal->pipelineStage?->name ?? $deal->stage->value,
                    'amount' => round((float) $deal->amount, 2),
                    'days_stale' => $updated === null ? null : (int) $updated->diffInDays($now),
                    'sla_breached' => $deal->sla_breached_at !== null,
                ];
            })->all();
    }

    /**
     * @param  Builder<SalesOrder>  $orders
     * @param  array<int, int>  $orderIds
     * @param  array<int, int>  $userIds
     * @return array<string, mixed>
     */
    private function reconciliation(int $companyId, Builder $orders, array $orderIds, array $userIds, int $limit): array
    {
        if ($orderIds === []) {
            return [
                'total' => 0,
                'orders_without_invoice' => $this->check(__('Заказы без счёта'), 0, []),
                'invoice_total_mismatch' => $this->check(__('Сумма счёта не совпадает с заказом'), 0, []),
                'payment_overpaid' => $this->check(__('Оплата превышает сумму счёта'), 0, []),
                'shipped_without_stock' => $this->check(__('Отгрузка без движения склада'), 0, []),
                'returns_exceed_shipped' => $this->check(__('Возврат превышает отгрузку'), 0, []),
            ];
        }

        $orderRows = SalesOrder::query()->where('company_id', $companyId)->whereIn('id', $orderIds)->get(['id', 'number', 'total', 'status']);
        $orderNumbers = $orderRows->keyBy('id');

        $withoutInvoice = SalesOrder::query()
            ->where('company_id', $companyId)
            ->whereIn('id', $orderIds)
            ->whereNotIn('status', [SalesOrderStatus::Cancelled->value, SalesOrderStatus::Returned->value])
            ->whereDoesntHave('invoice')
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'number', 'total'])
            ->map(static fn (SalesOrder $order): array => [
                'id' => (int) $order->id,
                'number' => $order->number,
                'message' => __('Заказ :number не имеет счёта', ['number' => $order->number]),
            ])->all();

        $invoices = FinInvoice::query()
            ->where('company_id', $companyId)
            ->whereIn('sales_order_id', $orderIds)
            ->with('salesOrder')
            ->get(['id', 'number', 'amount', 'sales_order_id']);
        $mismatch = $invoices->filter(static function (FinInvoice $invoice): bool {
            return $invoice->salesOrder !== null
                && abs((float) $invoice->amount - (float) $invoice->salesOrder->total) > 0.01;
        })->take($limit)->map(static fn (FinInvoice $invoice): array => [
            'id' => (int) $invoice->id,
            'number' => $invoice->number,
            'message' => __('Счёт :number: :invoice против :order', [
                'number' => $invoice->number,
                'invoice' => number_format((float) $invoice->amount, 2, '.', ''),
                'order' => number_format((float) ($invoice->salesOrder?->total ?? 0), 2, '.', ''),
            ]),
        ])->all();

        $invoiceIds = $invoices->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $paidByInvoice = $invoiceIds === [] ? collect() : FinPayment::query()
            ->where('company_id', $companyId)
            ->whereIn('invoice_id', $invoiceIds)
            ->selectRaw('invoice_id, sum(amount) as paid')
            ->groupBy('invoice_id')
            ->pluck('paid', 'invoice_id');
        $overpaid = $invoices->filter(static function (FinInvoice $invoice) use ($paidByInvoice): bool {
            return (float) ($paidByInvoice->get($invoice->id, 0)) > (float) $invoice->amount + 0.01;
        })->take($limit)->map(static function (FinInvoice $invoice) use ($paidByInvoice): array {
            return [
                'id' => (int) $invoice->id,
                'number' => $invoice->number,
                'message' => __('Счёт :number: оплачено :paid при сумме :amount', [
                    'number' => $invoice->number,
                    'paid' => number_format((float) ($paidByInvoice->get($invoice->id, 0)), 2, '.', ''),
                    'amount' => number_format((float) $invoice->amount, 2, '.', ''),
                ]),
            ];
        })->all();

        $stockKeys = SalesOrderItem::query()
            ->join('products', 'products.id', '=', 'sales_order_items.product_id')
            ->whereIn('sales_order_items.order_id', $orderIds)
            ->where('sales_order_items.product_id', '!=', null)
            ->where('sales_order_items.shipped_quantity', '>', 0)
            ->where('products.kind', ProductKind::Goods->value)
            ->select('sales_order_items.id', 'sales_order_items.order_id', 'sales_order_items.product_id')
            ->get();
        $existingKeys = $stockKeys->isEmpty() ? collect() : StockMovement::query()
            ->where('company_id', $companyId)
            ->whereIn('business_key', $stockKeys->map(static fn (SalesOrderItem $item): string => 'sale_ship:'.$item->order_id.':'.$item->id)->all())
            ->pluck('business_key');
        $missingStock = $stockKeys->filter(static fn (SalesOrderItem $item): bool => ! $existingKeys->contains('sale_ship:'.$item->order_id.':'.$item->id))
            ->take($limit)
            ->map(static function (SalesOrderItem $item) use ($orderNumbers): array {
                return [
                    'id' => (int) $item->id,
                    'number' => (string) ($orderNumbers->get($item->order_id)?->number ?? ''),
                    'message' => __('Позиция :id заказа :number отгружена без движения склада', [
                        'id' => $item->id,
                        'number' => $orderNumbers->get($item->order_id)?->number ?? '#'.$item->order_id,
                    ]),
                ];
            })->all();

        $confirmedReturns = SalesReturn::query()
            ->where('company_id', $companyId)
            ->where('status', SalesReturnStatus::Confirmed->value)
            ->where(static function (Builder $query) use ($orderIds, $userIds): void {
                $query->whereIn('order_id', $orderIds);
                if ($userIds !== []) {
                    $query->orWhereIn('created_by', $userIds);
                }
            })
            ->get(['id', 'number']);
        $shippedByItem = SalesOrderItem::query()
            ->whereIn('order_id', $orderIds)
            ->get(['id', 'order_id', 'shipped_quantity'])
            ->keyBy('id');
        $returnedByItem = $confirmedReturns->isEmpty() ? collect() : SalesReturnItem::query()
            ->whereIn('return_id', $confirmedReturns->pluck('id')->all())
            ->selectRaw('order_item_id, sum(quantity) as returned')
            ->groupBy('order_item_id')
            ->pluck('returned', 'order_item_id');
        $overReturned = [];
        foreach ($returnedByItem as $itemId => $returned) {
            $item = $shippedByItem->get($itemId);
            if ($item === null || (float) $returned <= (float) $item->shipped_quantity + 0.001) {
                continue;
            }
            $overReturned[] = [
                'id' => (int) $itemId,
                'number' => (string) ($orderNumbers->get($item->order_id)?->number ?? ''),
                'message' => __('По позиции :id возвращено :returned при отгрузке :shipped', [
                    'id' => $itemId,
                    'returned' => (float) $returned,
                    'shipped' => (float) $item->shipped_quantity,
                ]),
            ];
            if (count($overReturned) >= $limit) {
                break;
            }
        }

        $checks = [
            'orders_without_invoice' => $this->check(__('Заказы без счёта'), count($withoutInvoice), $withoutInvoice),
            'invoice_total_mismatch' => $this->check(__('Сумма счёта не совпадает с заказом'), count($mismatch), $mismatch),
            'payment_overpaid' => $this->check(__('Оплата превышает сумму счёта'), count($overpaid), $overpaid),
            'shipped_without_stock' => $this->check(__('Отгрузка без движения склада'), count($missingStock), $missingStock),
            'returns_exceed_shipped' => $this->check(__('Возврат превышает отгрузку'), count($overReturned), $overReturned),
        ];
        $checks['total'] = array_sum(array_column($checks, 'count'));

        return $checks;
    }

    /** @param array<int, array<string, mixed>> $items @return array<string, mixed> */
    private function check(string $label, int $count, array $items): array
    {
        return ['label' => $label, 'count' => $count, 'items' => $items];
    }

    private function intOption(mixed $value, int $min, int $max, int $default): int
    {
        if (! is_numeric($value)) {
            return $default;
        }

        return (int) min($max, max($min, (int) $value));
    }
}
