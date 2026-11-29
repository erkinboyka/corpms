<?php

declare(strict_types=1);

namespace App\Shared\Enums;

enum FinBankMatchRule: string
{
    case Reference = 'reference';
    case AmountDateDescription = 'amount_date_description';

    public function label(): string
    {
        return match ($this) {
            self::Reference => __('По ссылке'),
            self::AmountDateDescription => __('По сумме, дате и описанию'),
        };
    }
}
