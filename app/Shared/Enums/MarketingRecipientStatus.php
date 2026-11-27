<?php

declare(strict_types=1);

namespace App\Shared\Enums;

enum MarketingRecipientStatus: string
{
    case Planned = 'planned';
    case Excluded = 'excluded';
    case Invalid = 'invalid';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
