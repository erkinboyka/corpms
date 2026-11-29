<?php

declare(strict_types=1);

namespace App\Domains\Purchasing\Services;

use App\Domains\Audit\Services\AuditService;
use App\Domains\Finance\Services\FinanceService;
use App\Models\FinAccount;
use App\Models\FinCategory;
use App\Models\FinInvoice;
use App\Models\FinPayment;
use App\Models\FinTransaction;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\User;
use App\Shared\Enums\FinDirection;
use App\Shared\Enums\FinInvoiceKind;
use App\Shared\Enums\FinInvoiceStatus;
use App\Shared\Enums\FinPaymentMethod;
use App\Shared\Enums\FinTransactionSource;
use App\Shared\Enums\PurchaseOrderStatus;
use App\Support\NumberGenerator;
use App\Support\TenantGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * PROC-01: обязательство перед поставщиком — это обычный счёт fin_invoices
 * (supplier_id + purchase_order_id), оплачиваемый через fin_payments и
 * расход fin_transactions. Отдельная таблица обязательств в активной цепочке
 * не участвует и сохраняется только как legacy.
 *
 * Все суммы считаются в целых копейках; повторы останавливаются уникальными
 * purchase_order_id / business_key, а не только проверкой статуса.
 */
final class PurchaseInvoiceService
{
    public function __construct(
        protected FinanceService $finance,
        protected AuditService $audit,
        protected NumberGenerator $numbers,
    ) {}

    /** Счёт поставщика создаётся ровно один раз на заказ и сразу выставляется. */
    public function ensureForOrder(PurchaseOrder $order, ?User $actor): FinInvoice
    {
        $this->ensureTenant($order, $actor);

        return DB::transaction(function () use ($order, $actor): FinInvoice {
            $locked = PurchaseOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $companyId = (int) $locked->company_id;
            $businessKey = 'purchase_invoice:'.$locked->id;

            $existing = FinInvoice::query()
                ->where('company_id', $companyId)
                ->where(static function ($query) use ($locked, $businessKey): void {
                    $query->where('purchase_order_id', $locked->id)
                        ->orWhere('business_key', $businessKey);
                })
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            if (! in_array($locked->status, [PurchaseOrderStatus::Draft, PurchaseOrderStatus::Ordered], true)) {
                throw ValidationException::withMessages(['status' => __('Счёт можно выставить только по активному заказу')]);
            }
            if ($locked->supplier_id === null || ! Supplier::query()->where('company_id', $companyId)->whereKey((int) $locked->supplier_id)->exists()) {
                throw ValidationException::withMessages(['supplier_id' => __('Поставщик не найден в компании')]);
            }
            if ($this->toCents($locked->total) <= 0) {
                throw ValidationException::withMessages(['total' => __('Сумма заказа должна быть больше нуля')]);
            }

            try {
                $invoice = FinInvoice::query()->create([
                    'company_id' => $companyId,
                    'supplier_id' => (int) $locked->supplier_id,
                    'purchase_order_id' => (int) $locked->id,
                    'business_key' => $businessKey,
                    'client_id' => null,
                    'counterparty_name' => Supplier::query()->where('company_id', $companyId)
                        ->whereKey((int) $locked->supplier_id)->value('name'),
                    'number' => $this->nextNumber($companyId),
                    'kind' => FinInvoiceKind::Invoice,
                    'status' => FinInvoiceStatus::Draft,
                    'issue_date' => $locked->order_date?->toDateString() ?? now()->toDateString(),
                    'due_date' => null,
                    'amount' => $this->money($this->toCents($locked->total)),
                    'tax_amount' => 0,
                    'vat_rate' => 0,
                    'notes' => __('Счёт по заказу ').$locked->number,
                    'created_by' => $actor?->id,
                ]);
                $invoice = $this->finance->issue($invoice);
            } catch (LogicException $exception) {
                throw ValidationException::withMessages(['status' => $exception->getMessage()]);
            } catch (QueryException $exception) {
                $existing = FinInvoice::query()->where('company_id', $companyId)
                    ->where('purchase_order_id', $locked->id)->first();
                if ($existing !== null) {
                    return $existing;
                }

                throw $exception;
            }

            $this->audit->log($actor, 'purchase.invoice_created', 'fin_invoice', $invoice->id, null, [
                'number' => $invoice->number,
                'purchase_order_id' => (int) $locked->id,
                'amount' => (string) $invoice->amount,
            ], null, $companyId);

            return $invoice;
        });
    }

    /**
     * Оплата счёта поставщика расходом из журнала финансов.
     *
     * @param  array<string, mixed>  $data
     */
    public function pay(FinInvoice $invoice, array $data, ?User $actor): FinPayment
    {
        $this->ensureTenant($invoice, $actor);

        $companyId = (int) $invoice->company_id;
        $reference = trim((string) ($data['reference'] ?? ''));
        if ($reference === '') {
            throw ValidationException::withMessages(['reference' => __('Укажите номер платёжки')]);
        }

        $businessKey = 'purchase_invoice_payment:'.$invoice->id.':'.$reference;
        if (strlen($businessKey) > 128) {
            throw ValidationException::withMessages(['reference' => __('Номер платёжки слишком длинный')]);
        }

        $existing = FinPayment::query()->where('company_id', $companyId)
            ->where('business_key', $businessKey)->first();
        if ($existing !== null) {
            return $existing;
        }

        $accountId = (int) ($data['account_id'] ?? 0);
        $categoryId = isset($data['category_id']) && $data['category_id'] !== '' ? (int) $data['category_id'] : null;
        $this->ensureReference('fin_accounts', $accountId, $actor);
        if ($categoryId !== null) {
            $this->ensureReference('fin_categories', $categoryId, $actor);
        }

        try {
            return DB::transaction(function () use (
                $invoice,
                $actor,
                $companyId,
                $data,
                $accountId,
                $categoryId,
                $reference,
                $businessKey,
            ): FinPayment {
                $locked = FinInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
                if ($locked->supplier_id === null || $locked->status !== FinInvoiceStatus::Issued) {
                    throw ValidationException::withMessages(['status' => __('Оплатить можно только выставленный счёт поставщика')]);
                }

                $currency = strtoupper((string) config('corpms.sales.currency', 'TJS'));
                $account = FinAccount::query()->where('company_id', $companyId)->whereKey($accountId)
                    ->active()->first();
                if ($account === null || strtoupper((string) $account->currency) !== $currency) {
                    throw ValidationException::withMessages(['account_id' => __('Счёт должен быть активным и в валюте закупок')]);
                }

                if ($categoryId !== null) {
                    $category = FinCategory::query()->where('company_id', $companyId)->whereKey($categoryId)
                        ->active()->first();
                    if ($category === null || $category->direction !== FinDirection::Expense) {
                        throw ValidationException::withMessages(['category_id' => __('Нужна активная статья расхода')]);
                    }
                }

                $method = FinPaymentMethod::tryFrom((string) ($data['method'] ?? ''));
                if ($method === null) {
                    throw ValidationException::withMessages(['method' => __('Неизвестный способ оплаты')]);
                }

                $duplicate = FinPayment::query()->where('company_id', $companyId)
                    ->where('business_key', $businessKey)->first();
                if ($duplicate !== null) {
                    return $duplicate;
                }

                $amountCents = $this->toCents($data['amount'] ?? 0);
                $remainingCents = $this->remainingCents($locked);
                if ($amountCents <= 0 || $amountCents > $remainingCents) {
                    throw ValidationException::withMessages(['amount' => __('Сумма оплаты превышает задолженность или неположительна')]);
                }

                $payment = $this->recordPayment($locked, [
                    'company_id' => $companyId,
                    'account_id' => $accountId,
                    'category_id' => $categoryId,
                    'amount' => $this->money($amountCents),
                    'occurred_at' => (string) ($data['paid_at'] ?? now()->toDateString()),
                    'method' => $method,
                    'reference' => $reference,
                    'business_key' => $businessKey,
                    'notes' => $data['notes'] ?? null,
                ], $actor);

                if ($this->remainingCents($locked) === 0) {
                    $locked->status = FinInvoiceStatus::Paid;
                    $locked->save();
                }

                $this->audit->log($actor, 'purchase.invoice_paid', 'fin_payment', $payment->id, null, [
                    'fin_invoice_id' => (int) $locked->id,
                    'number' => $locked->number,
                    'reference' => $reference,
                    'amount' => (string) $payment->amount,
                ], null, $companyId);

                return $payment;
            });
        } catch (QueryException $exception) {
            // Уникальный business_key: параллельная оплата уже записана.
            // Вложенная транзакция recordPayment откатила свой журнал, аудит ниже не писался.
            $existing = FinPayment::query()->where('company_id', $companyId)
                ->where('business_key', $businessKey)->first();
            if ($existing !== null) {
                return $existing;
            }

            throw $exception;
        }
    }

    /** Отмена счёта поставщика возможна только без оплат. */
    public function cancel(FinInvoice $invoice, ?User $actor): FinInvoice
    {
        $this->ensureTenant($invoice, $actor);

        return DB::transaction(function () use ($invoice, $actor): FinInvoice {
            $locked = FinInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($locked->supplier_id === null) {
                throw ValidationException::withMessages(['status' => __('Нельзя отменить непоставщический счёт')]);
            }

            try {
                $cancelled = $this->finance->cancel($locked);
            } catch (LogicException $exception) {
                throw ValidationException::withMessages(['status' => $exception->getMessage()]);
            }

            $this->audit->log($actor, 'purchase.invoice_cancelled', 'fin_invoice', $cancelled->id, [
                'status' => FinInvoiceStatus::Issued->value,
            ], [
                'status' => FinInvoiceStatus::Cancelled->value,
                'number' => $cancelled->number,
            ], null, (int) $locked->company_id);

            return $cancelled;
        });
    }

    /**
     * Journal + payment are written in a nested transaction: on a unique-key
     * race the whole pair is rolled back before the caller returns the existing
     * payment, so there is no duplicate expense transaction.
     *
     * @param  array<string, mixed>  $data
     */
    private function recordPayment(FinInvoice $invoice, array $data, ?User $actor): FinPayment
    {
        return DB::transaction(function () use ($invoice, $data, $actor): FinPayment {
            $transaction = FinTransaction::query()->create([
                'company_id' => $data['company_id'],
                'account_id' => $data['account_id'],
                'category_id' => $data['category_id'],
                'project_id' => null,
                'direction' => FinDirection::Expense,
                'amount' => $data['amount'],
                'occurred_at' => $data['occurred_at'],
                'description' => __('Оплата счёта поставщика ').$invoice->number,
                'source' => FinTransactionSource::SupplierInvoicePayment,
                'created_by' => $actor?->id,
            ]);

            return FinPayment::query()->create([
                'company_id' => $data['company_id'],
                'invoice_id' => $invoice->id,
                'account_id' => $data['account_id'],
                'transaction_id' => $transaction->id,
                'amount' => $data['amount'],
                'paid_at' => $data['occurred_at'],
                'method' => $data['method'],
                'reference' => $data['reference'],
                'business_key' => $data['business_key'],
                'notes' => $data['notes'],
                'created_by' => $actor?->id,
            ]);
        });
    }

    private function ensureTenant(Model $model, ?User $actor): void
    {
        if ($actor?->employee !== null) {
            TenantGuard::ensure($model, $actor->employee);
        }
    }

    private function ensureReference(string $table, int $id, ?User $actor): void
    {
        if ($actor?->employee !== null) {
            TenantGuard::ensureReference($table, $id, $actor->employee);
        }
    }

    private function nextNumber(int $companyId): string
    {
        $year = (int) now()->format('Y');
        $prefix = 'POINV-'.$year.'-';
        $used = DB::table('fin_invoices')->where('company_id', $companyId)
            ->where('number', 'like', $prefix.'%')->pluck('number');
        $next = $this->numbers->next(
            'purchase_invoice:'.$companyId,
            $year,
            fn (): int => $this->numbers->maxSuffix($prefix, $used),
        );

        return $prefix.str_pad((string) $next, 5, '0', STR_PAD_LEFT);
    }

    private function remainingCents(FinInvoice $invoice): int
    {
        $paidCents = $this->toCents($invoice->payments()->sum('amount'));

        return max(0, $this->toCents($invoice->amount) - $paidCents);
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
