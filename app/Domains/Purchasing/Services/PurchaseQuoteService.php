<?php

declare(strict_types=1);

namespace App\Domains\Purchasing\Services;

use App\Domains\Audit\Services\AuditService;
use App\Domains\Notifications\Services\NotificationService;
use App\Models\Employee;
use App\Models\PurchaseQuote;
use App\Models\PurchaseQuoteItem;
use App\Models\PurchaseRequisition;
use App\Models\PurchaseRequisitionItem;
use App\Models\User;
use App\Shared\Enums\PurchaseQuoteStatus;
use App\Support\NumberGenerator;
use App\Support\TenantGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * PROC-02: competitive quotes по заявке на закупку.
 *
 * Логика только здесь: сумма строки считается в целых копейках (округление
 * до копеек), выбор победителя детерминирован и блокирует заявку,
 * чужие справочники отклоняются TenantGuard.
 */
final class PurchaseQuoteService
{
    public function __construct(
        protected AuditService $audit,
        protected NotificationService $notifications,
        protected NumberGenerator $numbers,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(Employee $me, PurchaseRequisition $requisition, array $data): PurchaseQuote
    {
        TenantGuard::ensure($requisition, $me);

        $validated = Validator::make($data, [
            'supplier_id' => ['required', 'integer', 'min:1'],
            'number' => ['sometimes', 'nullable', 'string', 'max:32'],
            'quoted_at' => ['sometimes', 'nullable', 'date'],
            'valid_until' => ['sometimes', 'nullable', 'date'],
            'currency' => ['sometimes', 'nullable', 'string', 'size:3'],
            'lead_time_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:36500'],
            'payment_terms' => ['sometimes', 'nullable', 'string', 'max:255'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.requisition_item_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'items.*.product_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'items.*.name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'items.*.quantity' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:999999999'],
            'items.*.unit_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999999'],
        ])->validate();

        $supplierId = (int) $validated['supplier_id'];
        TenantGuard::ensureReference('suppliers', $supplierId, $me);

        /** @var Collection<int, PurchaseRequisitionItem> $requisitionItems */
        $requisitionItems = $requisition->items()->get()->keyBy('id');

        $prepared = [];
        foreach ($validated['items'] as $input) {
            $requisitionItemId = isset($input['requisition_item_id']) ? (int) $input['requisition_item_id'] : null;
            $productId = isset($input['product_id']) ? (int) $input['product_id'] : null;

            $linked = $requisitionItemId !== null ? $requisitionItems->get($requisitionItemId) : null;
            if ($requisitionItemId !== null && $linked === null) {
                throw ValidationException::withMessages([
                    'items' => __('Позиция заявки не найдена'),
                ]);
            }

            if ($productId === null && $linked?->product_id !== null) {
                $productId = (int) $linked->product_id;
            }
            if ($productId !== null) {
                TenantGuard::ensureReference('products', $productId, $me);
            }

            $quantity = $input['quantity'] ?? $linked?->quantity ?? null;
            $unitPrice = $input['unit_price'] ?? 0;
            if ($quantity === null || (float) $quantity <= 0) {
                throw ValidationException::withMessages(['items' => __('Укажите количество позиции')]);
            }

            $name = trim((string) ($input['name'] ?? ''));
            if ($name === '') {
                $name = $linked?->name ?? 'Позиция';
            }

            $lineCents = $this->lineCents($quantity, $unitPrice);
            $prepared[] = [
                'requisition_item_id' => $requisitionItemId,
                'product_id' => $productId,
                'name' => mb_substr($name, 0, 150),
                'quantity' => (string) $quantity,
                'unit_price' => $this->money($this->toCents($unitPrice)),
                'line_total' => $this->money($lineCents),
                '_cents' => $lineCents,
            ];
        }

        $totalCents = 0;
        foreach ($prepared as $item) {
            $totalCents += $item['_cents'];
        }

        $companyId = (int) $requisition->company_id;
        $year = (int) now()->format('Y');

        $quote = DB::transaction(function () use (
            $requisition,
            $me,
            $validated,
            $prepared,
            $supplierId,
            $companyId,
            $year,
            $totalCents,
        ): PurchaseQuote {
            $locked = PurchaseRequisition::query()->whereKey($requisition->id)->lockForUpdate()->firstOrFail();
            TenantGuard::ensure($locked, $me);

            $number = trim((string) ($validated['number'] ?? ''));
            if ($number === '') {
                $number = $this->nextNumber($companyId, $year);
            } elseif (PurchaseQuote::query()->where('company_id', $companyId)->where('number', $number)->exists()) {
                throw ValidationException::withMessages(['number' => __('Предложение с таким номером уже существует')]);
            }

            $quote = PurchaseQuote::query()->create([
                'company_id' => $companyId,
                'requisition_id' => (int) $locked->id,
                'supplier_id' => $supplierId,
                'number' => mb_substr($number, 0, 32),
                'status' => PurchaseQuoteStatus::Draft,
                'quoted_at' => $validated['quoted_at'] ?? now()->toDateString(),
                'valid_until' => $validated['valid_until'] ?? null,
                'currency' => strtoupper((string) ($validated['currency'] ?? 'TJS')),
                'total' => $this->money($totalCents),
                'lead_time_days' => $validated['lead_time_days'] ?? null,
                'payment_terms' => $validated['payment_terms'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'business_key' => 'purchase_quote:'.$locked->id.':'.$supplierId.':'.$number,
                'created_by' => $me->user_id,
            ]);

            foreach ($prepared as $item) {
                PurchaseQuoteItem::query()->create([
                    'quote_id' => $quote->id,
                    'requisition_item_id' => $item['requisition_item_id'],
                    'product_id' => $item['product_id'],
                    'name' => $item['name'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'line_total' => $item['line_total'],
                ]);
            }

            $this->audit->log($me->user, 'purchase_quote.created', 'purchase_quote', $quote->id, null, [
                'number' => $quote->number,
                'requisition_id' => (int) $locked->id,
                'supplier_id' => $supplierId,
                'total' => $quote->total,
            ], null, $companyId);

            return $quote;
        });

        return $quote->fresh('items');
    }

    public function submit(PurchaseQuote $quote, ?User $actor): PurchaseQuote
    {
        $this->ensureTenant($quote, $actor);

        return DB::transaction(function () use ($quote, $actor): PurchaseQuote {
            $locked = PurchaseQuote::query()->whereKey($quote->id)->lockForUpdate()->firstOrFail();
            $this->ensureTenant($locked, $actor);

            if ($locked->status === PurchaseQuoteStatus::Submitted) {
                return $locked;
            }
            if ($locked->status !== PurchaseQuoteStatus::Draft) {
                throw ValidationException::withMessages(['status' => __('Подать можно только черновик предложения')]);
            }

            $from = $locked->status;
            $locked->status = PurchaseQuoteStatus::Submitted;
            $locked->submitted_at = now();
            $locked->save();

            $this->audit->log($actor, 'purchase_quote.submitted', 'purchase_quote', $locked->id, [
                'status' => $from->value,
            ], [
                'status' => $locked->status->value,
                'number' => $locked->number,
            ], null, (int) $locked->company_id);

            return $locked->fresh('items');
        });
    }

    public function selectWinner(PurchaseQuote $quote, ?User $actor): PurchaseQuote
    {
        $this->ensureTenant($quote, $actor);

        return DB::transaction(function () use ($quote, $actor): PurchaseQuote {
            $locked = PurchaseQuote::query()->whereKey($quote->id)->lockForUpdate()->firstOrFail();
            $this->ensureTenant($locked, $actor);

            $requisition = PurchaseRequisition::query()
                ->whereKey($locked->requisition_id)
                ->lockForUpdate()
                ->firstOrFail();
            $this->ensureTenant($requisition, $actor);

            if ($requisition->status->value !== 'submitted') {
                throw ValidationException::withMessages(['status' => __('Выбор поставщика возможен только для отправленной на согласование заявки')]);
            }
            if ($locked->status === PurchaseQuoteStatus::Selected) {
                return $locked;
            }
            if ($locked->status !== PurchaseQuoteStatus::Submitted) {
                throw ValidationException::withMessages(['status' => __('Выбрать можно только поданное предложение')]);
            }

            $companyId = (int) $requisition->company_id;
            PurchaseQuote::query()
                ->where('company_id', $companyId)
                ->where('requisition_id', $requisition->id)
                ->lockForUpdate()
                ->get();

            $locked->status = PurchaseQuoteStatus::Selected;
            $locked->selected_at = now();
            $locked->selected_by_user_id = $actor?->id;
            $locked->save();

            PurchaseQuote::query()
                ->where('company_id', $companyId)
                ->where('requisition_id', $requisition->id)
                ->whereKeyNot($locked->id)
                ->where('status', PurchaseQuoteStatus::Submitted->value)
                ->update([
                    'status' => PurchaseQuoteStatus::Rejected->value,
                ]);

            $this->audit->log($actor, 'purchase_quote.selected', 'purchase_quote', $locked->id, [
                'status' => PurchaseQuoteStatus::Submitted->value,
            ], [
                'status' => PurchaseQuoteStatus::Selected->value,
                'number' => $locked->number,
                'requisition_id' => (int) $requisition->id,
            ], null, $companyId);

            $this->notifyRequester(
                $requisition,
                __('Выбрано предложение поставщика'),
                $locked->number,
            );

            return $locked->fresh('items');
        });
    }

    public function reject(PurchaseQuote $quote, ?User $actor): PurchaseQuote
    {
        $this->ensureTenant($quote, $actor);

        return DB::transaction(function () use ($quote, $actor): PurchaseQuote {
            $locked = PurchaseQuote::query()->whereKey($quote->id)->lockForUpdate()->firstOrFail();
            $this->ensureTenant($locked, $actor);

            if (! in_array($locked->status, [PurchaseQuoteStatus::Draft, PurchaseQuoteStatus::Submitted], true)) {
                throw ValidationException::withMessages(['status' => __('Отклонить можно черновик или поданное предложение')]);
            }

            $from = $locked->status;
            $locked->status = PurchaseQuoteStatus::Rejected;
            $locked->save();

            $this->audit->log($actor, 'purchase_quote.rejected', 'purchase_quote', $locked->id, [
                'status' => $from->value,
            ], [
                'status' => $locked->status->value,
                'number' => $locked->number,
            ], null, (int) $locked->company_id);

            return $locked->fresh('items');
        });
    }

    private function ensureTenant(Model $model, ?User $actor): void
    {
        $employee = $actor?->employee;
        if ($employee instanceof Employee) {
            TenantGuard::ensure($model, $employee);
        }
    }

    private function notifyRequester(PurchaseRequisition $requisition, string $title, string $body): void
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
        $prefix = 'PQ-'.$year.'-';
        $used = DB::table('purchase_quotes')
            ->where('company_id', $companyId)
            ->where('number', 'like', $prefix.'%')
            ->pluck('number');

        $next = $this->numbers->next(
            'purchase_quote:'.$companyId,
            $year,
            fn (): int => $this->numbers->maxSuffix($prefix, $used),
        );

        return $prefix.str_pad((string) $next, 6, '0', STR_PAD_LEFT);
    }

    /** Сумма строки в копейках: округление до 2 знаков, затем сложение целых. */
    private function lineCents(mixed $quantity, mixed $unitPrice): int
    {
        $line = round((float) $quantity * (float) $unitPrice, 2);

        return $this->toCents($line);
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
}
