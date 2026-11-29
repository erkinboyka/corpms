<?php

declare(strict_types=1);

namespace App\Domains\Purchasing\Services;

use App\Models\FinInvoice;
use App\Shared\Enums\FinInvoiceStatus;
use Illuminate\Support\Collection;

/**
 * PROC-02: задолженность перед поставщиками читается из активного реестра
 * обязательств PROC-01 (fin_invoices). Новый ledger здесь не создаётся.
 */
final class SupplierDebtService
{
    /**
     * Открытые счета поставщиков компании с остатком в целых копейках.
     * Запрос всегда начинается с company_id — чужие данные в выборку не попадут.
     *
     * @return Collection<int, FinInvoice>
     */
    public function summary(int $companyId): Collection
    {
        return FinInvoice::query()
            ->where('company_id', $companyId)
            ->where('status', FinInvoiceStatus::Issued->value)
            ->whereNotNull('supplier_id')
            ->with(['supplier', 'purchaseOrder', 'payments'])
            ->orderByDesc('id')
            ->get()
            ->map(function (FinInvoice $invoice) use ($companyId): FinInvoice {
                // Источник сумм — реестр PROC-01 (fin_invoices + fin_payments),
                // но связь invoice_id сама по себе не скоупится по компании.
                // Поэтому платежи дополнительно фильтруются по company_id,
                // а все суммы складываются в целых копейках.
                $paidCents = 0;
                foreach ($invoice->payments as $payment) {
                    if ((int) $payment->company_id === $companyId) {
                        $paidCents += $this->toCents($payment->amount);
                    }
                }
                $remainingCents = max(0, $this->toCents($invoice->amount) - $paidCents);

                $invoice->setAttribute('remaining', $this->money($remainingCents));
                $invoice->setAttribute('overdue', $remainingCents > 0
                    && $invoice->due_date !== null
                    && $invoice->due_date->isPast());
                $invoice->setAttribute('supplier_name', $invoice->supplier?->name ?? '—');

                return $invoice;
            });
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
