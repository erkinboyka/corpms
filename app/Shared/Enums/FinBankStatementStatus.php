<?php

declare(strict_types=1);

namespace App\Shared\Enums;

enum FinBankStatementStatus: string
{
    case Draft = 'draft';
    case Reconciled = 'reconciled';
    case Closed = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::Draft => __('Черновик'),
            self::Reconciled => __('Сверена'),
            self::Closed => __('Закрыта'),
        };
    }
}
