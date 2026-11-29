<?php

declare(strict_types=1);

namespace App\Shared\Enums;

enum FinTransactionSource: string
{
    case Manual = 'manual';
    case InvoicePayment = 'invoice_payment';
    case PurchaseObligationPayment = 'purchase_obligation_payment';
    case SaleRefund = 'sale_refund';
    case SupplierInvoicePayment = 'supplier_invoice_payment';
}
