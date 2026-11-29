<?php

declare(strict_types=1);

namespace App\Shared\Enums;

enum TerminalAcceptanceStatus: string
{
    case Accepted = 'accepted';
    case Rejected = 'rejected';
}
