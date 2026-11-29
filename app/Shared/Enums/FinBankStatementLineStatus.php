<?php

declare(strict_types=1);

namespace App\Shared\Enums;

enum FinBankStatementLineStatus: string
{
    case Unmatched = 'unmatched';
    case Matched = 'matched';
    case Ignored = 'ignored';

    public function label(): string
    {
        return match ($this) {
            self::Unmatched => __('Не сопоставлена'),
            self::Matched => __('Сопоставлена'),
            self::Ignored => __('Игнорируется'),
        };
    }
}
