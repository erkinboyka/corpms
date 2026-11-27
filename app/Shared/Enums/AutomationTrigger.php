<?php

declare(strict_types=1);

namespace App\Shared\Enums;

enum AutomationTrigger: string
{
    case TicketCreated = 'ticket_created';
    case TicketStatusChanged = 'ticket_status_changed';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
