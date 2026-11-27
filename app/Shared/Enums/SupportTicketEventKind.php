<?php

declare(strict_types=1);

namespace App\Shared\Enums;

enum SupportTicketEventKind: string
{
    case Created = 'created';
    case StatusChanged = 'status_changed';
    case PriorityChanged = 'priority_changed';
    case Assigned = 'assigned';
    case MessageAdded = 'message_added';
    case SlaBreached = 'sla_breached';
    case AutomationApplied = 'automation_applied';
}
