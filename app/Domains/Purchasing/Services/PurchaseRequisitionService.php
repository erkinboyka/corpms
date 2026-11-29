<?php

declare(strict_types=1);

namespace App\Domains\Purchasing\Services;

use App\Domains\Audit\Services\AuditService;
use App\Domains\Inventory\Services\InventoryService;
use App\Domains\Notifications\Services\NotificationService;
use App\Models\Employee;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseQuote;
use App\Models\PurchaseQuoteItem;
use App\Models\PurchaseRequisition;
use App\Models\PurchaseRequisitionItem;
use App\Models\User;
use App\Models\Warehouse;
use App\Shared\Enums\PurchaseOrderStatus;
use App\Shared\Enums\PurchaseQuoteStatus;
use App\Shared\Enums\PurchaseRequisitionStatus;
use App\Support\NumberGenerator;
use App\Support\TenantGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * PROC-02: заявки на закупку с детерминированным согласованием.
 *
 * Все переходы статуса и конвертация в заказ выполняются только здесь, в
 * транзакции с блокировкой заявки. Деньги считаются в целых копейках.
 */
final class PurchaseRequisitionService
{
    public function __construct(
        protected AuditService $audit,
        protected NotificationService $notifications,
        protected NumberGenerator $numbers,
        protected InventoryService $inventory,
        protected PurchaseQuoteService $quotes,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(Employee $me, array $data): PurchaseRequisition
    {
        if ($me->company_id === null) {
            throw ValidationException::withMessages(['company_id' => __('У сотрудника не указана компания')]);
        }
        $companyId = (int) $me->company_id;

        $validated = Validator::make($data, [
            'number' => ['sometimes', 'nullable', 'string', 'max:32'],
            'title' => ['required', 'string', 'max:150'],
            'warehouse_id' => ['required', 'integer', 'min:1'],
            'department_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'requester_employee_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'needed_by_date' => ['sometimes', 'nullable', 'date'],
            'currency' => ['sometimes', 'nullable', 'string', 'size:3'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'single_source_reason' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'items.*.name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'items.*.specification' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'items.*.quantity' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:999999999'],
            'items.*.unit' => ['sometimes', 'nullable', 'string', 'max:32'],
            'items.*.estimated_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999999'],
            'items.*.notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ])->validate();

        $warehouseId = (int) $validated['warehouse_id'];
        $departmentId = isset($validated['department_id']) ? (int) $validated['department_id'] : null;
        TenantGuard::ensureReference('warehouses', $warehouseId, $me);
        if ($departmentId !== null) {
            TenantGuard::ensureReference('departments', $departmentId, $me);
        }

        $requester = $me;
        if (! empty($validated['requester_employee_id'])) {
            /** @var Employee $requester */
            $requester = Employee::query()->whereKey((int) $validated['requester_employee_id'])->firstOrFail();
            TenantGuard::ensureEmployee($requester, $me);
        }

        $prepared = [];
        foreach ($validated['items'] as $input) {
            $productId = isset($input['product_id']) ? (int) $input['product_id'] : null;
            if ($productId !== null) {
                TenantGuard::ensureReference('products', $productId, $me);
            }

            $quantity = $input['quantity'] ?? null;
            if ($quantity === null || (float) $quantity <= 0) {
                throw ValidationException::withMessages(['items' => __('Укажите количество позиции')]);
            }

            $product = $productId !== null
                ? Product::query()->where('company_id', $companyId)->find($productId)
                : null;
            $name = trim((string) ($input['name'] ?? ''));
            if ($name === '') {
                $name = $product?->name ?? __('Позиция');
            }

            $prepared[] = [
                'product_id' => $productId,
                'name' => mb_substr($name, 0, 150),
                'specification' => $input['specification'] ?? null,
                'quantity' => (string) $quantity,
                'unit' => $input['unit'] ?? $product?->unit ?? null,
                'estimated_price' => $this->money($this->toCents($input['estimated_price'] ?? 0)),
                'notes' => $input['notes'] ?? null,
            ];
        }

        $requisition = DB::transaction(function () use (
            $me,
            $requester,
            $companyId,
            $validated,
            $prepared,
            $warehouseId,
            $departmentId,
        ): PurchaseRequisition {
            Warehouse::query()
                ->where('company_id', $companyId)
                ->whereKey($warehouseId)
                ->lockForUpdate()
                ->firstOrFail();

            $number = trim((string) ($validated['number'] ?? ''));
            if ($number === '') {
                $number = $this->nextNumber($companyId, (int) now()->format('Y'));
            } elseif (PurchaseRequisition::query()->where('company_id', $companyId)->where('number', $number)->exists()) {
                throw ValidationException::withMessages(['number' => __('Заявка с таким номером уже существует')]);
            }

            $requisition = PurchaseRequisition::query()->create([
                'company_id' => $companyId,
                'requester_employee_id' => (int) $requester->id,
                'department_id' => $departmentId,
                'warehouse_id' => $warehouseId,
                'number' => mb_substr($number, 0, 32),
                'title' => $validated['title'],
                'status' => PurchaseRequisitionStatus::Draft,
                'needed_by_date' => $validated['needed_by_date'] ?? null,
                'currency' => strtoupper((string) ($validated['currency'] ?? 'TJS')),
                'notes' => $validated['notes'] ?? null,
                'single_source_reason' => $this->blankToNull($validated['single_source_reason'] ?? null),
                'created_by' => $me->user_id,
            ]);

            foreach ($prepared as $item) {
                PurchaseRequisitionItem::query()->create([
                    'requisition_id' => $requisition->id,
                    ...$item,
                ]);
            }

            $this->audit->log($me->user, 'purchase_requisition.created', 'purchase_requisition', $requisition->id, null, [
                'number' => $requisition->number,
                'title' => $requisition->title,
                'items' => count($prepared),
            ], null, $companyId);

            return $requisition;
        });

        return $requisition->fresh('items');
    }

    public function submit(PurchaseRequisition $requisition, ?User $actor): PurchaseRequisition
    {
        $this->ensureTenant($requisition, $actor);

        return DB::transaction(function () use ($requisition, $actor): PurchaseRequisition {
            $locked = $this->lock($requisition, $actor);
            if ($locked->status !== PurchaseRequisitionStatus::Draft) {
                throw ValidationException::withMessages(['status' => __('Отправить можно только черновик заявки')]);
            }

            $from = $locked->status;
            $locked->status = PurchaseRequisitionStatus::Submitted;
            $locked->save();

            $this->audit->log(
                $actor,
                'purchase_requisition.submitted',
                'purchase_requisition',
                $locked->id,
                ['status' => $from->value],
                ['status' => $locked->status->value, 'number' => $locked->number],
                null,
                (int) $locked->company_id,
            );
            $this->notifyRequester($locked, __('Заявка отправлена на согласование'), $locked->number);

            return $locked->fresh(['items', 'quotes']);
        });
    }

    /**
     * Согласование: ровно один выбранный поставщик и минимум два
     * поданных/выбранных предложения (или непустая причина единственного поставщика).
     */
    public function approve(PurchaseRequisition $requisition, ?User $actor): PurchaseRequisition
    {
        $this->ensureTenant($requisition, $actor);

        return DB::transaction(function () use ($requisition, $actor): PurchaseRequisition {
            $locked = $this->lock($requisition, $actor);

            // Идемпотентность: повторное согласование не пишет второй аудит.
            if ($locked->status === PurchaseRequisitionStatus::Approved) {
                return $locked;
            }
            if ($locked->status !== PurchaseRequisitionStatus::Submitted) {
                throw ValidationException::withMessages(['status' => __('Согласовать можно только отправленную заявку')]);
            }

            $quotes = PurchaseQuote::query()
                ->where('company_id', $locked->company_id)
                ->where('requisition_id', $locked->id)
                ->lockForUpdate()
                ->get();

            $selected = $quotes->where('status', PurchaseQuoteStatus::Selected);
            if ($selected->count() !== 1) {
                throw ValidationException::withMessages([
                    'quotes' => __('Для согласования выберите ровно одного поставщика'),
                ]);
            }

            // Проигравшие предложения после выбора получают статус rejected,
            // поэтому они тоже считаются участвовавшими в конкуренции.
            $competing = $quotes->filter(static fn (PurchaseQuote $quote): bool => in_array(
                $quote->status,
                [PurchaseQuoteStatus::Submitted, PurchaseQuoteStatus::Selected, PurchaseQuoteStatus::Rejected],
                true,
            ))->count();

            if ($competing < 2 && $this->blankToNull($locked->single_source_reason) === null) {
                throw ValidationException::withMessages([
                    'quotes' => __('Нужно минимум два предложения поставщиков или указать причину единственного поставщика'),
                ]);
            }

            $from = $locked->status;
            $locked->status = PurchaseRequisitionStatus::Approved;
            $locked->approved_by_user_id = $actor?->id;
            $locked->approved_at = now();
            $locked->save();

            $this->audit->log(
                $actor,
                'purchase_requisition.approved',
                'purchase_requisition',
                $locked->id,
                ['status' => $from->value],
                [
                    'status' => $locked->status->value,
                    'number' => $locked->number,
                    'selected_quote_id' => (int) $selected->first()->id,
                ],
                null,
                (int) $locked->company_id,
            );
            $this->notifyRequester($locked, __('Заявка согласована'), $locked->number);

            return $locked->fresh(['items', 'quotes']);
        });
    }

    public function reject(PurchaseRequisition $requisition, ?User $actor, ?string $reason = null): PurchaseRequisition
    {
        $this->ensureTenant($requisition, $actor);

        return DB::transaction(function () use ($requisition, $actor, $reason): PurchaseRequisition {
            $locked = $this->lock($requisition, $actor);
            if ($locked->status !== PurchaseRequisitionStatus::Submitted) {
                throw ValidationException::withMessages(['status' => __('Отклонить можно только отправленную заявку')]);
            }

            $from = $locked->status;
            $locked->status = PurchaseRequisitionStatus::Rejected;
            $locked->rejected_reason = $this->blankToNull($reason);
            $locked->save();

            $this->audit->log(
                $actor,
                'purchase_requisition.rejected',
                'purchase_requisition',
                $locked->id,
                ['status' => $from->value],
                [
                    'status' => $locked->status->value,
                    'number' => $locked->number,
                    'reason' => $locked->rejected_reason,
                ],
                null,
                (int) $locked->company_id,
            );
            $this->notifyRequester($locked, __('Заявка отклонена'), $locked->rejected_reason ?? $locked->number);

            return $locked->fresh(['items', 'quotes']);
        });
    }

    public function cancel(PurchaseRequisition $requisition, ?User $actor): PurchaseRequisition
    {
        $this->ensureTenant($requisition, $actor);

        return DB::transaction(function () use ($requisition, $actor): PurchaseRequisition {
            $locked = $this->lock($requisition, $actor);
            if (! in_array($locked->status, [PurchaseRequisitionStatus::Draft, PurchaseRequisitionStatus::Submitted], true)) {
                throw ValidationException::withMessages(['status' => __('Отменить можно черновик или отправленную заявку')]);
            }

            $from = $locked->status;
            $locked->status = PurchaseRequisitionStatus::Cancelled;
            $locked->save();

            $this->audit->log(
                $actor,
                'purchase_requisition.cancelled',
                'purchase_requisition',
                $locked->id,
                ['status' => $from->value],
                ['status' => $locked->status->value, 'number' => $locked->number],
                null,
                (int) $locked->company_id,
            );
            $this->notifyRequester($locked, __('Заявка отменена'), $locked->number);

            return $locked->fresh(['items', 'quotes']);
        });
    }

    /**
     * Конвертация согласованной заявки в черновик заказа поставщику.
     * Ни счёт, ни платёж, ни складские движения здесь не создаются.
     */
    public function convertToPurchaseOrder(PurchaseRequisition $requisition, ?User $actor): PurchaseOrder
    {
        $this->ensureTenant($requisition, $actor);

        return DB::transaction(function () use ($requisition, $actor): PurchaseOrder {
            $locked = $this->lock($requisition, $actor);
            $companyId = (int) $locked->company_id;

            if ($locked->converted_purchase_order_id !== null) {
                $existing = PurchaseOrder::query()->whereKey($locked->converted_purchase_order_id)->firstOrFail();
                $this->ensureTenant($existing, $actor);

                return $existing;
            }
            if ($locked->status !== PurchaseRequisitionStatus::Approved) {
                throw ValidationException::withMessages(['status' => __('В заказ можно преобразовать только согласованную заявку')]);
            }

            $quote = PurchaseQuote::query()
                ->where('company_id', $companyId)
                ->where('requisition_id', $locked->id)
                ->where('status', PurchaseQuoteStatus::Selected->value)
                ->lockForUpdate()
                ->first();

            if ($quote === null) {
                throw ValidationException::withMessages(['status' => __('У заявки нет выбранного предложения поставщика')]);
            }
            $this->ensureTenant($quote, $actor);

            // Дочерние строки не имеют company_id: скоуп идёт через уже
            // проверенного родителя (quote + requisition).
            $quoteItems = PurchaseQuoteItem::query()
                ->where('quote_id', $quote->id)
                ->lockForUpdate()
                ->get();

            if ($quoteItems->isEmpty()) {
                throw ValidationException::withMessages(['status' => __('В выбранном предложении нет позиций')]);
            }

            $prepared = [];
            $totalCents = 0;
            foreach ($quoteItems as $item) {
                if ($item->product_id === null) {
                    throw ValidationException::withMessages([
                        'items' => __('Все позиции выбранного предложения должны содержать товар'),
                    ]);
                }

                $employee = $actor?->employee;
                if ($employee instanceof Employee) {
                    TenantGuard::ensureReference('products', (int) $item->product_id, $employee);
                }

                $lineCents = $this->lineCents($item->quantity, $item->unit_price);
                $totalCents += $lineCents;
                $prepared[] = [
                    'product_id' => (int) $item->product_id,
                    'quantity' => (string) $item->quantity,
                    'unit_price' => $this->money($this->toCents($item->unit_price)),
                ];
            }

            $year = (int) now()->format('Y');
            $prefix = 'PO-'.$year.'-';
            $used = DB::table('purchase_orders')
                ->where('company_id', $companyId)
                ->where('number', 'like', $prefix.'%')
                ->pluck('number');
            $next = $this->numbers->next(
                'purchase_order:'.$companyId,
                $year,
                fn (): int => $this->numbers->maxSuffix($prefix, $used),
            );
            $number = $prefix.str_pad((string) $next, 6, '0', STR_PAD_LEFT);

            $order = PurchaseOrder::query()->create([
                'company_id' => $companyId,
                'supplier_id' => (int) $quote->supplier_id,
                'warehouse_id' => (int) $locked->warehouse_id,
                'number' => $number,
                'status' => PurchaseOrderStatus::Draft,
                'total' => 0,
                'order_date' => now()->toDateString(),
                'expected_at' => $locked->needed_by_date,
                'notes' => __('Заявка ').$locked->number,
                'created_by' => $actor?->id,
            ]);

            foreach ($prepared as $item) {
                PurchaseOrderItem::query()->create([
                    'purchase_order_id' => $order->id,
                    ...$item,
                ]);
            }

            $this->inventory->recalcTotal($order);
            // Итог заказа фиксируется из целых копеек, а не из SUM(decimal).
            $order->total = $this->money($totalCents);
            $order->save();

            $locked->status = PurchaseRequisitionStatus::Converted;
            $locked->converted_purchase_order_id = $order->id;
            $locked->save();

            $this->audit->log(
                $actor,
                'purchase_requisition.converted',
                'purchase_requisition',
                $locked->id,
                ['status' => PurchaseRequisitionStatus::Approved->value],
                [
                    'status' => $locked->status->value,
                    'number' => $locked->number,
                    'purchase_order_id' => (int) $order->id,
                    'purchase_order_number' => $order->number,
                ],
                null,
                $companyId,
            );
            $this->notifyRequester($locked, __('Заявка преобразована в заказ'), $order->number);

            return $order->fresh('items');
        });
    }

    private function lock(PurchaseRequisition $requisition, ?User $actor): PurchaseRequisition
    {
        /** @var PurchaseRequisition $locked */
        $locked = PurchaseRequisition::query()
            ->whereKey($requisition->id)
            ->lockForUpdate()
            ->firstOrFail();
        $this->ensureTenant($locked, $actor);

        return $locked;
    }

    private function ensureTenant(Model $model, ?User $actor): void
    {
        $employee = $actor?->employee;
        if ($employee instanceof Employee) {
            TenantGuard::ensure($model, $employee);
        }
    }

    private function notifyRequester(PurchaseRequisition $requisition, string $title, ?string $body): void
    {
        /** @var Employee|null $employee */
        $employee = Employee::query()
            ->where('company_id', $requisition->company_id)
            ->whereKey($requisition->requester_employee_id)
            ->first();

        if ($employee === null) {
            return;
        }

        $this->notifications->notify(
            $employee,
            'purchase.requisition.status',
            $title,
            $body,
            $requisition,
            NotificationService::CHANNEL_APP,
        );
    }

    private function nextNumber(int $companyId, int $year): string
    {
        $prefix = 'PR-'.$year.'-';
        $used = DB::table('purchase_requisitions')
            ->where('company_id', $companyId)
            ->where('number', 'like', $prefix.'%')
            ->pluck('number');

        $next = $this->numbers->next(
            'purchase_requisition:'.$companyId,
            $year,
            fn (): int => $this->numbers->maxSuffix($prefix, $used),
        );

        return $prefix.str_pad((string) $next, 6, '0', STR_PAD_LEFT);
    }

    private function lineCents(mixed $quantity, mixed $unitPrice): int
    {
        return $this->toCents(round((float) $quantity * (float) $unitPrice, 2));
    }

    private function toCents(mixed $amount): int
    {
        $value = (float) $amount;

        return is_finite($value) ? (int) round($value * 100) : 0;
    }

    private function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    private function blankToNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
