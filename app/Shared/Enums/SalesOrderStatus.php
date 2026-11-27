<?php

declare(strict_types=1);

namespace App\Shared\Enums;

enum SalesOrderStatus: string
{
    case Draft = 'draft';
    case Confirmed = 'confirmed';
    case Invoiced = 'invoiced';
    case Shipped = 'shipped';
    case Paid = 'paid';
    case Cancelled = 'cancelled';
    case Returned = 'returned';

    public function isEditable(): bool
    {
        return $this === self::Draft;
    }

    public function isClosed(): bool
    {
        return in_array($this, [self::Cancelled, self::Returned], true);
    }

    public function canInvoice(): bool
    {
        return in_array($this, [self::Confirmed, self::Invoiced], true);
    }

    public function canShip(): bool
    {
        return in_array($this, [self::Invoiced, self::Shipped, self::Paid], true);
    }

    public function canPay(): bool
    {
        return in_array($this, [self::Invoiced, self::Shipped, self::Paid], true);
    }
}
