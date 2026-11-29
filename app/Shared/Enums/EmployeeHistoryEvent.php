<?php

declare(strict_types=1);

namespace App\Shared\Enums;

enum EmployeeHistoryEvent: string
{
    case Hired = 'hired';
    case Transfer = 'transfer';
    case EmploymentTypeChanged = 'employment_type_changed';
    case StatusChanged = 'status_changed';
}
