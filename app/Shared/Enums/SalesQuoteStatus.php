<?php

declare(strict_types=1);

namespace App\Shared\Enums;

enum SalesQuoteStatus: string
{
    case Draft = 'draft';
    case Sent = 'sent';
    case Accepted = 'accepted';
    case Rejected = 'rejected';
    case Converted = 'converted';

    public function isEditable(): bool
    {
        return $this === self::Draft;
    }

    public function isConverted(): bool
    {
        return $this === self::Converted;
    }
}
