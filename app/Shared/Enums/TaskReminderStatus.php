<?php

declare(strict_types=1);

namespace App\Shared\Enums;

enum TaskReminderStatus: string
{
    case Pending = 'pending';
    case Sent = 'sent';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Pending => __('Ожидает'),
            self::Sent => __('Отправлено'),
            self::Cancelled => __('Отменено'),
        };
    }
}
