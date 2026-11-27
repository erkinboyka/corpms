<?php

declare(strict_types=1);

namespace App\Shared\Enums;

enum SalesReturnStatus: string
{
    case Draft = 'draft';
    case Confirmed = 'confirmed';
    case Cancelled = 'cancelled';

    public function isEditable(): bool
    {
        return $this === self::Draft;
    }
}
