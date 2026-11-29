<?php

declare(strict_types=1);

namespace App\Shared\Enums;

/**
 * PROC-02: статусы competitive quote поставщика.
 */
enum PurchaseQuoteStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case Selected = 'selected';
    case Rejected = 'rejected';
    case Expired = 'expired';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Черновик',
            self::Submitted => 'Подано',
            self::Selected => 'Выбрано',
            self::Rejected => 'Отклонено',
            self::Expired => 'Истекло',
        };
    }

    /** @return array<int, self> */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Draft => [self::Submitted, self::Rejected],
            self::Submitted => [self::Selected, self::Rejected, self::Expired],
            self::Selected, self::Rejected, self::Expired => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedTransitions(), true);
    }

    public function isEditable(): bool
    {
        return $this === self::Draft;
    }
}
