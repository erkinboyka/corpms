<?php

declare(strict_types=1);

namespace App\Shared\Enums;

enum CrmAssignmentStrategy: string
{
    case Manual = 'manual';
    case Owner = 'owner';
    case RoundRobin = 'round_robin';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
