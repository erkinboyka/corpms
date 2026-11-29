<?php

declare(strict_types=1);

namespace App\Shared\Enums;

enum AiActionStepStatus: string
{
    case Draft = 'draft';
    case Pending = 'pending';
    case Approved = 'approved';
    case Queued = 'queued';
    case Running = 'running';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
    case Expired = 'expired';

    public function label(): string
    {
        return match ($this) {
            self::Draft => __('Черновик'),
            self::Pending => __('Ожидает согласования'),
            self::Approved => __('Согласовано'),
            self::Queued => __('В очереди'),
            self::Running => __('Выполняется'),
            self::Succeeded => __('Выполнено'),
            self::Failed => __('Ошибка'),
            self::Rejected => __('Отклонено'),
            self::Cancelled => __('Отменено'),
            self::Expired => __('Срок истёк'),
        };
    }
}
