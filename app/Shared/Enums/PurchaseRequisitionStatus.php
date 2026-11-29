<?php

declare(strict_types=1);

namespace App\Shared\Enums;

/**
 * PROC-02: статусы заявки на закупку.
 */
enum PurchaseRequisitionStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
    case Converted = 'converted';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Черновик',
            self::Submitted => 'На согласовании',
            self::Approved => 'Согласована',
            self::Rejected => 'Отклонена',
            self::Cancelled => 'Отменена',
            self::Converted => 'В заказ',
        };
    }

    /** @return array<int, self> */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Draft => [self::Submitted, self::Cancelled],
            self::Submitted => [self::Approved, self::Rejected, self::Cancelled],
            self::Approved => [self::Converted],
            self::Rejected, self::Cancelled, self::Converted => [],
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
