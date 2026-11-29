<?php

declare(strict_types=1);

namespace App\Shared\Enums;

use Carbon\CarbonImmutable;

enum TaskRecurrenceFrequency: string
{
    case Daily = 'daily';
    case Weekly = 'weekly';
    case Monthly = 'monthly';

    public function label(): string
    {
        return match ($this) {
            self::Daily => __('Ежедневно'),
            self::Weekly => __('Еженедельно'),
            self::Monthly => __('Ежемесячно'),
        };
    }

    public function nextAfter(CarbonImmutable $date, int $interval): CarbonImmutable
    {
        $interval = max(1, $interval);

        return match ($this) {
            self::Daily => $date->addDays($interval),
            self::Weekly => $date->addWeeks($interval),
            self::Monthly => $date->addMonthsNoOverflow($interval),
        };
    }
}
