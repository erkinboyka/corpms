<?php

declare(strict_types=1);

namespace App\Domains\Sales\Services;

use App\Domains\Audit\Services\AuditService;
use App\Domains\Crm\Services\CrmService;
use App\Domains\Finance\Services\FinanceService;
use App\Domains\Inventory\Services\InventoryService;
use App\Domains\Notifications\Services\NotificationService;
use App\Models\CrmDeal;
use App\Models\Employee;
use App\Models\FinAccount;
use App\Models\FinCategory;
use App\Models\FinInvoice;
use App\Models\FinPayment;
use App\Models\FinTransaction;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\SalesQuote;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Models\StockMovement;
use App\Models\User;
use App\Shared\Enums\CrmDealStage;
use App\Shared\Enums\FinDirection;
use App\Shared\Enums\FinInvoiceKind;
use App\Shared\Enums\FinInvoiceStatus;
use App\Shared\Enums\FinPaymentMethod;
use App\Shared\Enums\FinTransactionSource;
use App\Shared\Enums\ProductKind;
use App\Shared\Enums\SalesOrderStatus;
use App\Shared\Enums\SalesQuoteStatus;
use App\Shared\Enums\SalesReturnStatus;
use App\Shared\Enums\StockMovementType;
use App\Support\NumberGenerator;
use App\Support\TenantGuard;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Sales loop: предложение → заказ → счёт → отгрузка → оплата → возврат.
 *
 * Деньги и остатки меняются только в транзакции с блокировкой документа.
 * Повтор отгрузки/оплаты/возврата останавливается бизнес-ключом в БД, а не
 * только проверкой статуса. Ставки налогов хранятся как данные документа:
 * никаких неподтверждённых правил начисления НДС здесь нет.
 */
final class SalesService
{
    public function __construct(
        protected InventoryService $inventory,
        protected FinanceService $finance,
        protected CrmService $crm,
        protected AuditService $audit,
        protected NotificationService $notifications,
        protected NumberGenerator $numbers,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function validateQuote(array $input, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return Validator::make($input, [
            'client_id' => [$required, 'integer', 'min:1'],
            'deal_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'issue_date' => [$required, 'date'],
            'valid_until' => ['sometimes', 'nullable', 'date', 'after_or_equal:issue_date'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'items' => [$required, 'array', 'min:1'],
            'items.*.product_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'items.*.name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0', 'max:999999999999'],
            'items.*.discount_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'items.*.tax_rate' => ['sometimes', 'numeric', 'min:0', 'max:100'],
        ])->validate();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function validateOrder(array $input, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return Validator::make($input, [
            'client_id' => [$required, 'integer', 'min:1'],
            'quote_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'deal_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'warehouse_id' => [$required, 'integer', 'min:1'],
            'order_date' => ['sometimes', 'date'],
            'expected_close_date' => ['sometimes', 'nullable', 'date'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'items' => [$required, 'array', 'min:1'],
            'items.*.product_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'items.*.name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0', 'max:999999999999'],
            'items.*.discount_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'items.*.tax_rate' => ['sometimes', 'numeric', 'min:0', 'max:100'],
        ])->validate();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function validateConvert(array $input): array
    {
        return Validator::make($input, [
            'warehouse_id' => ['required', 'integer', 'min:1'],
            'order_date' => ['sometimes', 'date'],
            'expected_close_date' => ['sometimes', 'nullable', 'date'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ])->validate();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function validatePayment(array $input): array
    {
        return Validator::make($input, [
            'account_id' => ['required', 'integer', 'min:1'],
            'category_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999999'],
            'paid_at' => ['required', 'date'],
            'method' => ['required', Rule::enum(FinPaymentMethod::class)],
            'reference' => ['required', 'string', 'max:64'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ])->validate();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function validateReturn(array $input): array
    {
        return Validator::make($input, [
            'number' => ['required', 'string', 'max:32'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.order_item_id' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999999'],
        ])->validate();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function validateRefund(array $input): array
    {
        return Validator::make($input, [
            'account_id' => ['required', 'integer', 'min:1'],
            'category_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'occurred_at' => ['sometimes', 'date'],
        ])->validate();
    }

    /** @param array<string, mixed> $filters */
    public function quotes(int $companyId, array $filters = []): LengthAwarePaginator
    {
        $status = (string) ($filters['status'] ?? 'open');
        $query = SalesQuote::query()
            ->where('company_id', $companyId)
            ->with(['client', 'deal', 'creator'])
            ->when($status === 'open', static fn ($q) => $q->open())
            ->when(! in_array($status, ['open', 'all'], true), static fn ($q) => $q->where('status', $status));

        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            $query->where(static function ($q) use ($search): void {
                $q->where('number', 'like', '%'.$search.'%')
                    ->orWhereHas('client', static fn ($c) => $c->where('name', 'like', '%'.$search.'%'));
            });
        }

        return $query->orderByDesc('id')->paginate($this->perPage($filters))->withQueryString();
    }

    /** @param array<string, mixed> $filters */
    public function orders(int $companyId, array $filters = []): LengthAwarePaginator
    {
        $status = (string) ($filters['status'] ?? 'open');
        $query = SalesOrder::query()
            ->where('company_id', $companyId)
            ->with(['client', 'warehouse', 'deal'])
            ->when($status === 'open', static fn ($q) => $q->open())
            ->when(! in_array($status, ['open', 'all'], true), static fn ($q) => $q->where('status', $status));

        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            $query->where(static function ($q) use ($search): void {
                $q->where('number', 'like', '%'.$search.'%')
                    ->orWhereHas('client', static fn ($c) => $c->where('name', 'like', '%'.$search.'%'));
            });
        }

        return $query->orderByDesc('id')->paginate($this->perPage($filters))->withQueryString();
    }

    /** @param array<string, mixed> $filters */
    public function returns(int $companyId, array $filters = []): LengthAwarePaginator
    {
        $query = SalesReturn::query()
            ->where('company_id', $companyId)
            ->with('order')
            ->when(
                isset($filters['status']) && $filters['status'] !== '' && $filters['status'] !== 'all',
                static fn ($q) => $q->where('status', $filters['status']),
            );

        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            $query->where(static function ($q) use ($search): void {
                $q->where('number', 'like', '%'.$search.'%')
                    ->orWhereHas('order', static fn ($o) => $o->where('number', 'like', '%'.$search.'%'));
            });
        }

        return $query->orderByDesc('id')
            ->paginate($this->perPage($filters))
            ->withQueryString();
    }

    public function quote(int $companyId, int $id): SalesQuote
    {
        /** @var SalesQuote $quote */
        $quote = SalesQuote::query()->where('company_id', $companyId)->with('items.product')->whereKey($id)->firstOrFail();

        return $quote;
    }

    public function order(int $companyId, int $id): SalesOrder
    {
        /** @var SalesOrder $order */
        $order = SalesOrder::query()->where('company_id', $companyId)->whereKey($id)->firstOrFail();

        return $order;
    }

    public function returnDocument(int $companyId, int $id): SalesReturn
    {
        /** @var SalesReturn $return */
        $return = SalesReturn::query()->where('company_id', $companyId)->whereKey($id)->firstOrFail();

        return $return;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function createQuote(Employee $me, User $actor, array $validated): SalesQuote
    {
        TenantGuard::ensureCompany($me->company_id === null ? null : (int) $me->company_id, $me);
        $companyId = (int) $me->company_id;
        $clientId = $this->reference($validated['client_id'], 'crm_clients', $me);
        $dealId = $this->reference($validated['deal_id'] ?? null, 'crm_deals', $me);
        $lines = $this->calculateLines($validated['items'], $companyId);

        $quote = DB::transaction(function () use ($companyId, $clientId, $dealId, $validated, $lines, $actor): SalesQuote {
            $quote = SalesQuote::query()->create([
                'company_id' => $companyId,
                'client_id' => $clientId,
                'deal_id' => $dealId,
                'number' => $this->nextNumber('sales_quote', 'QUO', $companyId),
                'currency' => (string) config('corpms.sales.currency', 'TJS'),
                'status' => SalesQuoteStatus::Draft,
                'issue_date' => $validated['issue_date'],
                'valid_until' => $validated['valid_until'] ?? null,
                'subtotal' => $lines['subtotal'],
                'discount_amount' => 0,
                'tax_amount' => $lines['tax'],
                'total' => $lines['total'],
                'notes' => $validated['notes'] ?? null,
                'created_by' => $actor->id,
            ]);

            foreach ($lines['items'] as $item) {
                $quote->items()->create($item);
            }

            return $quote;
        });

        $this->audit->log($actor, 'sales.quote_created', 'sales_quote', $quote->id, null, [
            'number' => $quote->number,
            'total' => (string) $quote->total,
            'client_id' => $clientId,
        ], null, $companyId);

        return $quote;
    }

    public function changeQuoteStatus(Employee $me, User $actor, SalesQuote $quote, SalesQuoteStatus $status): SalesQuote
    {
        TenantGuard::ensure($quote, $me);

        return DB::transaction(function () use ($actor, $quote, $status): SalesQuote {
            $locked = SalesQuote::query()->whereKey($quote->id)->lockForUpdate()->firstOrFail();
            $current = $locked->status;
            $allowed = match ($status) {
                SalesQuoteStatus::Sent => [SalesQuoteStatus::Draft],
                SalesQuoteStatus::Accepted => [SalesQuoteStatus::Sent],
                SalesQuoteStatus::Rejected => [SalesQuoteStatus::Draft, SalesQuoteStatus::Sent],
                default => [],
            };

            if (! in_array($current, $allowed, true)) {
                throw ValidationException::withMessages(['status' => __('Недопустимый переход статуса предложения')]);
            }

            $locked->status = $status;
            $locked->save();

            $this->audit->log($actor, 'sales.quote_status_changed', 'sales_quote', $locked->id, [
                'status' => $current->value,
            ], [
                'status' => $status->value,
            ], null, (int) $locked->company_id);

            return $locked;
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function convertQuote(Employee $me, User $actor, SalesQuote $quote, array $validated): SalesOrder
    {
        TenantGuard::ensure($quote, $me);
        $warehouseId = $this->reference($validated['warehouse_id'], 'warehouses', $me);

        return DB::transaction(function () use ($me, $actor, $quote, $validated, $warehouseId): SalesOrder {
            $locked = SalesQuote::query()->whereKey($quote->id)->lockForUpdate()->firstOrFail();

            $existing = SalesOrder::query()->where('quote_id', $locked->id)->first();
            if ($existing !== null) {
                return $existing;
            }

            if (! in_array($locked->status, [SalesQuoteStatus::Sent, SalesQuoteStatus::Accepted], true)) {
                throw ValidationException::withMessages(['status' => __('В заказ можно преобразовать только отправленное или принятое предложение')]);
            }

            $previousStatus = $locked->status;
            $order = $this->createOrderRecord(
                $me,
                $actor,
                (int) $locked->company_id,
                [
                    'client_id' => (int) $locked->client_id,
                    'quote_id' => (int) $locked->id,
                    'deal_id' => $locked->deal_id === null ? null : (int) $locked->deal_id,
                    'warehouse_id' => $warehouseId,
                    'order_date' => $validated['order_date'] ?? now()->toDateString(),
                    'expected_close_date' => $validated['expected_close_date'] ?? null,
                    'notes' => $validated['notes'] ?? $locked->notes,
                    'subtotal' => (float) $locked->subtotal,
                    'tax_amount' => (float) $locked->tax_amount,
                    'total' => (float) $locked->total,
                ],
                $locked->items->map(static fn ($item): array => [
                    'product_id' => $item->product_id,
                    'name' => $item->name,
                    'quantity' => (float) $item->quantity,
                    'unit_price' => (float) $item->unit_price,
                    'discount_percent' => (float) $item->discount_percent,
                    'tax_rate' => (float) $item->tax_rate,
                    'line_total' => (float) $item->line_total,
                ])->all(),
            );

            $locked->status = SalesQuoteStatus::Converted;
            $locked->save();

            $this->audit->log($actor, 'sales.quote_converted', 'sales_quote', $locked->id, [
                'status' => $previousStatus->value,
            ], [
                'status' => SalesQuoteStatus::Converted->value,
                'sales_order_id' => $order->id,
            ], null, (int) $locked->company_id);

            $this->audit->log($actor, 'sales.order_created', 'sales_order', $order->id, null, [
                'number' => $order->number,
                'total' => (string) $order->total,
                'quote_id' => (int) $locked->id,
            ], null, (int) $order->company_id);

            $this->notifyCreator($order->created_by, (int) $order->company_id, 'sales.order_created',
                __('Создан заказ продажи'), $order->number.' · '.$order->total, $order);

            return $order;
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function createOrder(Employee $me, User $actor, array $validated): SalesOrder
    {
        TenantGuard::ensureCompany($me->company_id === null ? null : (int) $me->company_id, $me);
        $companyId = (int) $me->company_id;
        $clientId = $this->reference($validated['client_id'], 'crm_clients', $me);
        $quoteId = $this->reference($validated['quote_id'] ?? null, 'sales_quotes', $me);
        $dealId = $this->reference($validated['deal_id'] ?? null, 'crm_deals', $me);
        $warehouseId = $this->reference($validated['warehouse_id'], 'warehouses', $me);
        $lines = $this->calculateLines($validated['items'], $companyId);

        return DB::transaction(function () use ($me, $actor, $companyId, $clientId, $quoteId, $dealId, $warehouseId, $validated, $lines): SalesOrder {
            if ($quoteId !== null) {
                $quote = SalesQuote::query()->where('company_id', $companyId)->whereKey($quoteId)->lockForUpdate()->firstOrFail();
                if (SalesOrder::query()->where('quote_id', $quote->id)->exists()) {
                    throw ValidationException::withMessages(['quote_id' => __('По этому предложению уже создан заказ')]);
                }
                $quote->status = SalesQuoteStatus::Converted;
                $quote->save();
            }

            $order = $this->createOrderRecord($me, $actor, $companyId, [
                'client_id' => $clientId,
                'quote_id' => $quoteId,
                'deal_id' => $dealId,
                'warehouse_id' => $warehouseId,
                'order_date' => $validated['order_date'] ?? now()->toDateString(),
                'expected_close_date' => $validated['expected_close_date'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'subtotal' => $lines['subtotal'],
                'tax_amount' => $lines['tax'],
                'total' => $lines['total'],
            ], $lines['items']);

            $this->audit->log($actor, 'sales.order_created', 'sales_order', $order->id, null, [
                'number' => $order->number,
                'total' => (string) $order->total,
                'quote_id' => $quoteId,
            ], null, $companyId);

            return $order;
        });
    }

    public function confirmOrder(Employee $me, User $actor, SalesOrder $order): SalesOrder
    {
        TenantGuard::ensure($order, $me);

        return DB::transaction(function () use ($actor, $order): SalesOrder {
            $locked = SalesOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== SalesOrderStatus::Draft) {
                throw ValidationException::withMessages(['status' => __('Подтвердить можно только черновик заказа')]);
            }
            if ($locked->items()->count() === 0) {
                throw ValidationException::withMessages(['items' => __('В заказе нет позиций')]);
            }

            $before = $locked->status;
            $locked->status = SalesOrderStatus::Confirmed;
            $locked->save();

            $this->audit->log($actor, 'sales.order_confirmed', 'sales_order', $locked->id, [
                'status' => $before->value,
            ], [
                'status' => SalesOrderStatus::Confirmed->value,
            ], null, (int) $locked->company_id);

            $this->notifyCreator($locked->created_by, (int) $locked->company_id, 'sales.order_confirmed',
                __('Заказ подтверждён'), $locked->number, $locked);

            return $locked;
        });
    }

    /** Счёт создаётся один раз и сразу выставляется; повтор возвращает тот же счёт. */
    public function invoiceOrder(Employee $me, User $actor, SalesOrder $order): FinInvoice
    {
        TenantGuard::ensure($order, $me);

        return DB::transaction(function () use ($actor, $order): FinInvoice {
            $locked = SalesOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            $existing = FinInvoice::query()->where('sales_order_id', $locked->id)->first();
            if ($existing !== null) {
                return $existing;
            }

            if (! $locked->status->canInvoice()) {
                throw ValidationException::withMessages(['status' => __('Счёт можно выставить только по подтверждённому заказу')]);
            }
            if ((float) $locked->total <= 0) {
                throw ValidationException::withMessages(['total' => __('Сумма заказа должна быть больше нуля')]);
            }

            $locked->loadMissing('client');
            try {
                $invoice = FinInvoice::query()->create([
                    'company_id' => $locked->company_id,
                    'client_id' => $locked->client_id,
                    'counterparty_name' => $locked->client?->name,
                    'sales_order_id' => $locked->id,
                    'number' => $this->nextNumber('sales_invoice', 'INV', (int) $locked->company_id),
                    'kind' => FinInvoiceKind::Invoice,
                    'status' => FinInvoiceStatus::Draft,
                    'issue_date' => $locked->order_date ?? now()->toDateString(),
                    'due_date' => null,
                    'amount' => $locked->total,
                    'tax_amount' => $locked->tax_amount,
                    'vat_rate' => 0,
                    'notes' => __('Счёт по заказу ').$locked->number,
                    'created_by' => $actor->id,
                ]);
                $this->finance->issue($invoice);
            } catch (LogicException $exception) {
                throw ValidationException::withMessages(['status' => $exception->getMessage()]);
            } catch (QueryException $exception) {
                $existing = FinInvoice::query()->where('sales_order_id', $locked->id)->first();
                if ($existing !== null) {
                    return $existing;
                }

                throw $exception;
            }

            $before = $locked->status;
            $locked->status = SalesOrderStatus::Invoiced;
            $locked->save();

            $this->audit->log($actor, 'sales.order_invoiced', 'sales_order', $locked->id, [
                'status' => $before->value,
            ], [
                'status' => SalesOrderStatus::Invoiced->value,
                'fin_invoice_id' => $invoice->id,
                'number' => $invoice->number,
            ], null, (int) $locked->company_id);

            $this->notifyCreator($locked->created_by, (int) $locked->company_id, 'sales.invoice_created',
                __('Выставлен счёт по заказу'), $invoice->number.' · '.$invoice->amount, $invoice);

            return $invoice;
        });
    }

    /** Отгрузка всех ещё не отгруженных позиций; services не попадают в склад. */
    public function shipOrder(Employee $me, User $actor, SalesOrder $order): SalesOrder
    {
        TenantGuard::ensure($order, $me);
        $companyId = (int) $order->company_id;

        return DB::transaction(function () use ($actor, $order, $companyId): SalesOrder {
            $locked = SalesOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (! $locked->status->canShip()) {
                throw ValidationException::withMessages(['status' => __('Отгрузка доступна только по выставленному счёту')]);
            }
            if ($locked->warehouse_id === null) {
                throw ValidationException::withMessages(['warehouse_id' => __('У заказа не указан склад')]);
            }

            DB::table('warehouses')->where('id', $locked->warehouse_id)->where('company_id', $companyId)->lockForUpdate()->first();
            $items = SalesOrderItem::query()->where('order_id', $locked->id)->orderBy('id')->get();
            $shippedAnything = false;

            foreach ($items as $item) {
                $remaining = round((float) $item->quantity - (float) $item->shipped_quantity, 3);
                if ($remaining <= 0) {
                    continue;
                }

                $product = $item->product_id === null ? null : Product::query()->where('company_id', $companyId)->find($item->product_id);
                // Услуги и произвольные позиции не хранятся на складе: отгрузка
                // для них — отметка о выполнении, без движения остатков.
                if ($product === null || $product->kind === ProductKind::Service) {
                    $item->shipped_quantity = (float) $item->quantity;
                    $item->save();
                    $shippedAnything = true;

                    continue;
                }

                $businessKey = 'sale_ship:'.$locked->id.':'.$item->id;
                if (StockMovement::query()->where('company_id', $companyId)->where('business_key', $businessKey)->exists()) {
                    continue;
                }

                try {
                    $this->inventory->move([
                        'type' => StockMovementType::Out,
                        'company_id' => $companyId,
                        'warehouse_id' => (int) $locked->warehouse_id,
                        'product_id' => (int) $item->product_id,
                        'quantity' => $remaining,
                        'unit_price' => $item->unit_price,
                        'reference' => $locked->number,
                        'source_type' => 'sales_order',
                        'source_id' => (int) $locked->id,
                        'business_key' => $businessKey,
                        'note' => __('Отгрузка по заказу ').$locked->number,
                        'created_by' => $actor->id,
                        'moved_at' => now(),
                    ]);
                } catch (LogicException $exception) {
                    throw ValidationException::withMessages(['items' => $exception->getMessage()]);
                } catch (QueryException $exception) {
                    if (StockMovement::query()->where('company_id', $companyId)->where('business_key', $businessKey)->exists()) {
                        continue;
                    }

                    throw $exception;
                }

                $item->shipped_quantity = round((float) $item->shipped_quantity + $remaining, 3);
                $item->save();
                $shippedAnything = true;
            }

            // Повторная отгрузка с новым ключом не должна дублировать аудит/уведомления.
            if (! $shippedAnything) {
                return $locked;
            }

            $before = $locked->status;
            if ($before !== SalesOrderStatus::Paid) {
                $locked->status = SalesOrderStatus::Shipped;
            }
            $locked->shipped_at = $locked->shipped_at ?? now();
            $locked->save();

            $this->audit->log($actor, 'sales.order_shipped', 'sales_order', $locked->id, [
                'status' => $before->value,
            ], [
                'status' => $locked->status->value,
                'shipped_at' => $locked->shipped_at?->toIso8601String(),
            ], null, $companyId);

            $this->notifyCreator($locked->created_by, $companyId, 'sales.order_shipped',
                __('Заказ отгружен'), $locked->number, $locked);

            return $locked;
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function payOrder(Employee $me, User $actor, SalesOrder $order, array $validated): FinPayment
    {
        TenantGuard::ensure($order, $me);
        $companyId = (int) $order->company_id;
        $accountId = $this->reference($validated['account_id'], 'fin_accounts', $me);
        $categoryId = $this->reference($validated['category_id'] ?? null, 'fin_categories', $me);

        $account = FinAccount::query()->where('company_id', $companyId)->whereKey($accountId)->active()->first();
        if ($account === null || strtoupper((string) $account->currency) !== strtoupper((string) config('corpms.sales.currency', 'TJS'))) {
            throw ValidationException::withMessages(['account_id' => __('Счёт должен быть активным и в валюте продаж (TJS)')]);
        }
        if ($categoryId !== null) {
            $category = FinCategory::query()->where('company_id', $companyId)->whereKey($categoryId)->active()->first();
            if ($category === null || $category->direction !== FinDirection::Income) {
                throw ValidationException::withMessages(['category_id' => __('Нужна активная статья дохода')]);
            }
        }

        $businessKey = 'sale_payment:'.$order->id.':'.trim((string) $validated['reference']);
        $duplicate = FinPayment::query()->where('company_id', $companyId)->where('business_key', $businessKey)->first();
        if ($duplicate !== null) {
            return $duplicate;
        }

        return DB::transaction(function () use ($actor, $order, $companyId, $validated, $accountId, $categoryId, $businessKey): FinPayment {
            $locked = SalesOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (! $locked->status->canPay()) {
                throw ValidationException::withMessages(['status' => __('Оплата доступна только по выставленному счёту')]);
            }

            $invoice = FinInvoice::query()->where('sales_order_id', $locked->id)->lockForUpdate()->firstOrFail();

            try {
                $payment = $this->finance->registerPayment($invoice, [
                    ...$validated,
                    'account_id' => $accountId,
                    'category_id' => $categoryId,
                    'business_key' => $businessKey,
                ], $actor->id);
            } catch (LogicException $exception) {
                throw ValidationException::withMessages(['amount' => $exception->getMessage()]);
            } catch (QueryException $exception) {
                $existing = FinPayment::query()->where('company_id', $companyId)->where('business_key', $businessKey)->first();
                if ($existing !== null) {
                    return $existing;
                }

                throw $exception;
            }

            if ($invoice->fresh()->status === FinInvoiceStatus::Paid && $locked->status !== SalesOrderStatus::Paid) {
                $locked->status = SalesOrderStatus::Paid;
                $locked->save();

                if ($locked->deal_id !== null) {
                    $deal = CrmDeal::query()->where('company_id', $companyId)->whereKey($locked->deal_id)->first();
                    if ($deal !== null && $deal->stage !== CrmDealStage::Won) {
                        $this->crm->moveDeal($deal, CrmDealStage::Won);
                    }
                }
            }

            $this->audit->log($actor, 'sales.payment_received', 'fin_payment', $payment->id, null, [
                'sales_order_id' => $locked->id,
                'reference' => $payment->reference,
                'amount' => (string) $payment->amount,
            ], null, $companyId);

            $this->notifyCreator($locked->created_by, $companyId, 'sales.payment_received',
                __('Платёж по заказу принят'), $locked->number.' · '.$payment->amount, $payment);

            return $payment;
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function createReturn(Employee $me, User $actor, SalesOrder $order, array $validated): SalesReturn
    {
        TenantGuard::ensure($order, $me);
        $companyId = (int) $order->company_id;
        $businessKey = 'sale_return:'.$order->id.':'.trim((string) $validated['number']);

        return DB::transaction(function () use ($actor, $order, $companyId, $validated, $businessKey): SalesReturn {
            $locked = SalesOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, [SalesOrderStatus::Shipped, SalesOrderStatus::Paid, SalesOrderStatus::Returned], true)) {
                throw ValidationException::withMessages(['status' => __('Возврат доступен только по отгруженному заказу')]);
            }

            $existing = SalesReturn::query()->where('company_id', $companyId)->where('business_key', $businessKey)->first();
            if ($existing !== null) {
                return $existing;
            }
            if (SalesReturn::query()->where('company_id', $companyId)->where('number', $validated['number'])->exists()) {
                throw ValidationException::withMessages(['number' => __('Номер возврата уже используется')]);
            }

            $prepared = [];
            $amount = 0.0;
            foreach ($validated['items'] as $item) {
                /** @var SalesOrderItem|null $orderItem */
                $orderItem = SalesOrderItem::query()
                    ->where('order_id', $locked->id)->whereKey((int) $item['order_item_id'])->first();

                if ($orderItem === null) {
                    throw ValidationException::withMessages(['items' => __('Позиция не найдена в заказе')]);
                }

                $already = $this->returnedQuantity($companyId, (int) $orderItem->id);
                $available = round((float) $orderItem->shipped_quantity - $already, 3);
                $quantity = round((float) $item['quantity'], 3);

                if ($quantity <= 0 || $quantity > $available) {
                    throw ValidationException::withMessages(['items' => __('Количество возврата превышает отгруженное остаток')]);
                }

                $lineTotal = round($quantity * (float) $orderItem->unit_price, 2);
                $amount = round($amount + $lineTotal, 2);
                $prepared[] = [
                    'order_item_id' => (int) $orderItem->id,
                    'quantity' => $quantity,
                    'unit_price' => $orderItem->unit_price,
                    'line_total' => $lineTotal,
                ];
            }

            $return = SalesReturn::query()->create([
                'company_id' => $companyId,
                'order_id' => $locked->id,
                'number' => $validated['number'],
                'business_key' => $businessKey,
                'status' => SalesReturnStatus::Draft,
                'reason' => $validated['reason'] ?? null,
                'amount' => $amount,
                'created_by' => $actor->id,
            ]);

            foreach ($prepared as $item) {
                $return->items()->create($item);
            }

            $this->audit->log($actor, 'sales.return_created', 'sales_return', $return->id, null, [
                'number' => $return->number,
                'order_id' => $locked->id,
                'amount' => (string) $return->amount,
            ], null, $companyId);

            return $return;
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function confirmReturn(Employee $me, User $actor, SalesReturn $return, array $validated): SalesReturn
    {
        TenantGuard::ensure($return, $me);
        $companyId = (int) $return->company_id;
        $accountId = $this->reference($validated['account_id'], 'fin_accounts', $me);
        $categoryId = $this->reference($validated['category_id'] ?? null, 'fin_categories', $me);

        $account = FinAccount::query()->where('company_id', $companyId)->whereKey($accountId)->active()->first();
        if ($account === null || strtoupper((string) $account->currency) !== strtoupper((string) config('corpms.sales.currency', 'TJS'))) {
            throw ValidationException::withMessages(['account_id' => __('Счёт должен быть активным и в валюте продаж (TJS)')]);
        }
        if ($categoryId !== null) {
            $category = FinCategory::query()->where('company_id', $companyId)->whereKey($categoryId)->active()->first();
            if ($category === null || $category->direction !== FinDirection::Expense) {
                throw ValidationException::withMessages(['category_id' => __('Нужна активная статья расхода')]);
            }
        }

        return DB::transaction(function () use ($actor, $return, $companyId, $validated, $accountId, $categoryId): SalesReturn {
            $locked = SalesReturn::query()->whereKey($return->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== SalesReturnStatus::Draft) {
                throw ValidationException::withMessages(['status' => __('Возврат уже обработан или отменён')]);
            }

            $locked->loadMissing('items.orderItem.product', 'order');
            foreach ($locked->items as $item) {
                $product = $item->orderItem?->product;
                if ($product === null || $product->isService()) {
                    continue;
                }

                $businessKey = 'sale_return:'.$locked->id.':'.$item->id;
                if (StockMovement::query()->where('company_id', $companyId)->where('business_key', $businessKey)->exists()) {
                    continue;
                }

                try {
                    $this->inventory->move([
                        'type' => StockMovementType::In,
                        'company_id' => $companyId,
                        'warehouse_id' => (int) $locked->order->warehouse_id,
                        'product_id' => (int) $product->id,
                        'quantity' => (float) $item->quantity,
                        'unit_price' => $item->unit_price,
                        'reference' => $locked->number,
                        'source_type' => 'sales_return',
                        'source_id' => (int) $locked->id,
                        'business_key' => $businessKey,
                        'note' => __('Возврат по заказу ').$locked->order->number,
                        'created_by' => $actor->id,
                        'moved_at' => now(),
                    ]);
                } catch (LogicException $exception) {
                    throw ValidationException::withMessages(['items' => $exception->getMessage()]);
                }
            }

            FinTransaction::query()->create([
                'company_id' => $companyId,
                'account_id' => $accountId,
                'category_id' => $categoryId,
                'project_id' => null,
                'direction' => FinDirection::Expense,
                'amount' => $locked->amount,
                'occurred_at' => $validated['occurred_at'] ?? now()->toDateString(),
                'description' => __('Возврат по заказу ').$locked->order->number.' ('.$locked->number.')',
                'source' => FinTransactionSource::SaleRefund,
                'created_by' => $actor->id,
            ]);

            $locked->status = SalesReturnStatus::Confirmed;
            $locked->confirmed_at = now();
            $locked->save();

            $order = $locked->order;
            $fullyReturned = true;
            foreach ($order->items as $orderItem) {
                if ($this->returnedQuantity($companyId, (int) $orderItem->id) < (float) $orderItem->shipped_quantity - 0.0001) {
                    $fullyReturned = false;
                    break;
                }
            }
            if ($fullyReturned && $order->status !== SalesOrderStatus::Returned) {
                $order->status = SalesOrderStatus::Returned;
                $order->save();
            }

            $this->audit->log($actor, 'sales.return_confirmed', 'sales_return', $locked->id, [
                'status' => SalesReturnStatus::Draft->value,
            ], [
                'status' => SalesReturnStatus::Confirmed->value,
                'amount' => (string) $locked->amount,
                'order_status' => $order->status->value,
            ], null, $companyId);

            $this->notifyCreator($locked->created_by, $companyId, 'sales.return_confirmed',
                __('Возврат проведён'), $locked->number.' · '.$locked->amount, $locked);

            return $locked;
        });
    }

    public function cancelReturn(Employee $me, User $actor, SalesReturn $return): SalesReturn
    {
        TenantGuard::ensure($return, $me);

        return DB::transaction(function () use ($actor, $return): SalesReturn {
            $locked = SalesReturn::query()->whereKey($return->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== SalesReturnStatus::Draft) {
                throw ValidationException::withMessages(['status' => __('Отменить можно только черновик возврата')]);
            }

            $before = $locked->status;
            $locked->status = SalesReturnStatus::Cancelled;
            $locked->save();

            $this->audit->log($actor, 'sales.return_cancelled', 'sales_return', $locked->id, [
                'status' => $before->value,
            ], [
                'status' => SalesReturnStatus::Cancelled->value,
            ], null, (int) $locked->company_id);

            return $locked;
        });
    }

    /** @return array<string, float|int> */
    public function metrics(int $companyId): array
    {
        $paid = (float) FinPayment::query()
            ->join('fin_invoices', 'fin_invoices.id', '=', 'fin_payments.invoice_id')
            ->where('fin_payments.company_id', $companyId)
            ->whereNotNull('fin_invoices.sales_order_id')
            ->sum('fin_payments.amount');

        return [
            'open_quotes' => (int) SalesQuote::query()->where('company_id', $companyId)->open()->count(),
            'open_orders' => (int) SalesOrder::query()->where('company_id', $companyId)->open()->count(),
            'shipped_orders' => (int) SalesOrder::query()->where('company_id', $companyId)->whereNotNull('shipped_at')->count(),
            'paid_amount' => round($paid, 2),
            'returns_amount' => round((float) SalesReturn::query()->where('company_id', $companyId)
                ->where('status', SalesReturnStatus::Confirmed->value)->sum('amount'), 2),
            'draft_returns' => (int) SalesReturn::query()->where('company_id', $companyId)
                ->where('status', SalesReturnStatus::Draft->value)->count(),
        ];
    }

    /** @param array<string, mixed> $model */
    public function presentQuote(SalesQuote $quote): array
    {
        return [
            'id' => (int) $quote->id,
            'number' => $quote->number,
            'client_id' => $quote->client_id === null ? null : (int) $quote->client_id,
            'deal_id' => $quote->deal_id === null ? null : (int) $quote->deal_id,
            'currency' => $quote->currency,
            'status' => $quote->status->value,
            'issue_date' => $quote->issue_date?->toDateString(),
            'valid_until' => $quote->valid_until?->toDateString(),
            'subtotal' => (float) $quote->subtotal,
            'tax_amount' => (float) $quote->tax_amount,
            'total' => (float) $quote->total,
            'notes' => $quote->notes,
            'items' => $quote->relationLoaded('items') ? $quote->items->map(fn ($item): array => [
                'id' => (int) $item->id,
                'product_id' => $item->product_id === null ? null : (int) $item->product_id,
                'name' => $item->name,
                'quantity' => (float) $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'discount_percent' => (float) $item->discount_percent,
                'tax_rate' => (float) $item->tax_rate,
                'line_total' => (float) $item->line_total,
            ])->all() : [],
        ];
    }

    /** @return array<string, mixed> */
    public function presentOrder(SalesOrder $order): array
    {
        return [
            'id' => (int) $order->id,
            'number' => $order->number,
            'quote_id' => $order->quote_id === null ? null : (int) $order->quote_id,
            'client_id' => $order->client_id === null ? null : (int) $order->client_id,
            'deal_id' => $order->deal_id === null ? null : (int) $order->deal_id,
            'warehouse_id' => $order->warehouse_id === null ? null : (int) $order->warehouse_id,
            'currency' => $order->currency,
            'status' => $order->status->value,
            'order_date' => $order->order_date?->toDateString(),
            'shipped_at' => $order->shipped_at?->toIso8601String(),
            'subtotal' => (float) $order->subtotal,
            'tax_amount' => (float) $order->tax_amount,
            'total' => (float) $order->total,
            'paid_amount' => $order->paidAmount(),
            'remaining_amount' => $order->remainingAmount(),
            'notes' => $order->notes,
            'invoice_id' => $order->relationLoaded('invoice') && $order->invoice !== null ? (int) $order->invoice->id : null,
            'items' => $order->relationLoaded('items') ? $order->items->map(fn ($item): array => [
                'id' => (int) $item->id,
                'product_id' => $item->product_id === null ? null : (int) $item->product_id,
                'name' => $item->name,
                'quantity' => (float) $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'line_total' => (float) $item->line_total,
                'shipped_quantity' => (float) $item->shipped_quantity,
            ])->all() : [],
        ];
    }

    /** @return array<string, mixed> */
    public function presentReturn(SalesReturn $return): array
    {
        return [
            'id' => (int) $return->id,
            'number' => $return->number,
            'order_id' => (int) $return->order_id,
            'status' => $return->status->value,
            'reason' => $return->reason,
            'amount' => (float) $return->amount,
            'confirmed_at' => $return->confirmed_at?->toIso8601String(),
            'items' => $return->relationLoaded('items') ? $return->items->map(fn ($item): array => [
                'id' => (int) $item->id,
                'order_item_id' => (int) $item->order_item_id,
                'quantity' => (float) $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'line_total' => (float) $item->line_total,
            ])->all() : [],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, int>
     */
    public function meta(LengthAwarePaginator $paginator, array $filters): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'filter_page' => isset($filters['page']) ? (int) $filters['page'] : 1,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<string, mixed>  $lines
     * @return array{items: array<int, array<string, mixed>>, subtotal: float, tax: float, total: float}
     */
    private function calculateLines(array $items, int $companyId): array
    {
        $prepared = [];
        $subtotal = 0.0;
        $tax = 0.0;

        foreach ($items as $item) {
            $productId = isset($item['product_id']) && $item['product_id'] !== '' ? (int) $item['product_id'] : null;
            $product = null;
            if ($productId !== null) {
                /** @var Product|null $product */
                $product = Product::query()->where('company_id', $companyId)->find($productId);
                if ($product === null) {
                    throw ValidationException::withMessages(['items' => __('Товар не найден в компании')]);
                }
            }

            $name = trim((string) ($item['name'] ?? ($product?->name ?? '')));
            if ($name === '') {
                throw ValidationException::withMessages(['items' => __('У позиции должно быть название')]);
            }

            $quantity = round((float) $item['quantity'], 3);
            $price = round((float) $item['unit_price'], 2);
            $discount = round((float) ($item['discount_percent'] ?? 0), 2);
            $rate = round((float) ($item['tax_rate'] ?? 0), 2);

            $base = round($quantity * $price * (1 - $discount / 100), 2);
            $lineTax = round($base * $rate / 100, 2);
            $lineTotal = round($base + $lineTax, 2);

            $subtotal = round($subtotal + $base, 2);
            $tax = round($tax + $lineTax, 2);
            $prepared[] = [
                'product_id' => $productId,
                'name' => $name,
                'quantity' => $quantity,
                'unit_price' => $price,
                'discount_percent' => $discount,
                'tax_rate' => $rate,
                'line_total' => $lineTotal,
            ];
        }

        return [
            'items' => $prepared,
            'subtotal' => $subtotal,
            'tax' => $tax,
            'total' => round($subtotal + $tax, 2),
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int, array<string, mixed>>  $items
     */
    private function createOrderRecord(
        Employee $me,
        User $actor,
        int $companyId,
        array $attributes,
        array $items,
    ): SalesOrder {
        $order = SalesOrder::query()->create([
            'company_id' => $companyId,
            'client_id' => $attributes['client_id'],
            'quote_id' => $attributes['quote_id'] ?? null,
            'deal_id' => $attributes['deal_id'] ?? null,
            'warehouse_id' => $attributes['warehouse_id'],
            'number' => $this->nextNumber('sales_order', 'SO', $companyId),
            'currency' => (string) config('corpms.sales.currency', 'TJS'),
            'status' => SalesOrderStatus::Draft,
            'order_date' => $attributes['order_date'],
            'expected_close_date' => $attributes['expected_close_date'] ?? null,
            'subtotal' => $attributes['subtotal'],
            'discount_amount' => 0,
            'tax_amount' => $attributes['tax_amount'],
            'total' => $attributes['total'],
            'notes' => $attributes['notes'] ?? null,
            'created_by' => $actor->id,
        ]);

        foreach ($items as $item) {
            $order->items()->create($item);
        }

        return $order;
    }

    private function returnedQuantity(int $companyId, int $orderItemId): float
    {
        return (float) SalesReturnItem::query()
            ->join('sales_returns', 'sales_returns.id', '=', 'sales_return_items.return_id')
            ->where('sales_returns.company_id', $companyId)
            ->where('sales_returns.status', '!=', SalesReturnStatus::Cancelled->value)
            ->where('sales_return_items.order_item_id', $orderItemId)
            ->sum('sales_return_items.quantity');
    }

    private function reference(mixed $id, string $table, Employee $me): ?int
    {
        if ($id === null || $id === '') {
            return null;
        }

        TenantGuard::ensureReference($table, (int) $id, $me);

        return (int) $id;
    }

    private function nextNumber(string $type, string $prefix, int $companyId): string
    {
        $year = (int) now()->format('Y');
        $table = match ($type) {
            'sales_quote' => 'sales_quotes',
            'sales_order' => 'sales_orders',
            'sales_invoice' => 'fin_invoices',
            'sales_return' => 'sales_returns',
            default => throw new LogicException('Unknown sales sequence: '.$type),
        };

        $prefixYear = $prefix.'-'.$year.'-';
        $used = DB::table($table)->where('company_id', $companyId)->where('number', 'like', $prefixYear.'%')->pluck('number');
        $next = $this->numbers->next($type.':'.$companyId, $year, fn (): int => $this->numbers->maxSuffix($prefixYear, $used));

        return $prefixYear.str_pad((string) $next, 5, '0', STR_PAD_LEFT);
    }

    /** @param array<string, mixed> $filters */
    private function perPage(array $filters): int
    {
        $perPage = isset($filters['per_page']) ? (int) $filters['per_page'] : 25;

        return max(1, min(100, $perPage));
    }

    private function notifyCreator(
        ?int $userId,
        int $companyId,
        string $type,
        string $title,
        string $body,
        object $subject,
    ): void {
        if ($userId === null) {
            return;
        }

        /** @var Employee|null $employee */
        $employee = Employee::query()->where('company_id', $companyId)->where('user_id', $userId)->first();
        if ($employee === null) {
            return;
        }

        $this->notifications->notify($employee, $type, $title, $body, $subject);
    }
}
