<?php

declare(strict_types=1);

namespace App\Shared\Enums;

enum AiActionPlanStatus: string
{
    case Draft = 'draft';
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
    case Expired = 'expired';
    case Completed = 'completed';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Draft => __('Черновик'),
            self::Pending => __('Ожидает согласования'),
            self::Approved => __('Согласован'),
            self::Rejected => __('Отклонён'),
            self::Cancelled => __('Отменён'),
            self::Expired => __('Срок истёк'),
            self::Completed => __('Выполнен'),
            self::Failed => __('Ошибка выполнения'),
        };
    }
}
