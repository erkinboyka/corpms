<?php

declare(strict_types=1);

namespace App\Shared\Enums;

enum MarketingCampaignStatus: string
{
    case Draft = 'draft';
    case Prepared = 'prepared';
    case Cancelled = 'cancelled';

    public function isEditable(): bool
    {
        return $this === self::Draft;
    }

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
