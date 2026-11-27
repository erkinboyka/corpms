<?php

declare(strict_types=1);

namespace App\Shared\Enums;

enum SupportTicketPriority: string
{
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';
    case Urgent = 'urgent';

    /** Базовый SLA ответа; конкретный срок хранится на тикете. */
    public function slaHours(): int
    {
        return match ($this) {
            self::Low => 48,
            self::Medium => 24,
            self::High => 8,
            self::Urgent => 2,
        };
    }

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
