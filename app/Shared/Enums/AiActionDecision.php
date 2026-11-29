<?php

declare(strict_types=1);

namespace App\Shared\Enums;

enum AiActionDecision: string
{
    case Approved = 'approved';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Approved => __('Согласовано'),
            self::Rejected => __('Отклонено'),
        };
    }
}
