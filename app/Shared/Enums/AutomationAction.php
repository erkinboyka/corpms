<?php

declare(strict_types=1);

namespace App\Shared\Enums;

enum AutomationAction: string
{
    case SetPriority = 'set_priority';
    case SetStatus = 'set_status';
    case AssignTo = 'assign_to';
    case Notify = 'notify';
    case CreateTask = 'create_task';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
