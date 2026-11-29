<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Calculation;

use App\Shared\Enums\PayrollCalculation;
use App\Shared\Enums\PayrollComponentKind;

/**
 * REG-01: детерминированная арифметика зарплаты без SQL и без состояния.
 *
 * Все деньги считаются в целых ценах: это убирает накопление float-ошибки
 * и даёт проверяемые золотые примеры. Налоговые правила ТР не утверждены,
 * поэтому ставка налога сюда не подставляется: сумма приходит как данные документа.
 */
final class PayrollAmounts
{
    public static function cents(float|int|string $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    /**
     * @return array{quantity: float, rate: float, amount_cents: int}
     */
    public static function line(
        PayrollCalculation $calculation,
        PayrollComponentKind $kind,
        float $base,
        float $rate,
        float $workedHours,
        float $overtimeHours,
    ): array {
        $baseCents = self::cents($base);
        $rateCents = self::cents($rate);

        return match ($calculation) {
            PayrollCalculation::Fixed => [
                'quantity' => 1.0,
                'rate' => $kind === PayrollComponentKind::Earning ? $base : $rate,
                'amount_cents' => $kind === PayrollComponentKind::Earning ? $baseCents : $rateCents,
            ],
            PayrollCalculation::Hourly => [
                'quantity' => round($workedHours, 2),
                'rate' => $rate,
                'amount_cents' => (int) round(round($workedHours, 2) * $rateCents),
            ],
            PayrollCalculation::Overtime => [
                'quantity' => round($overtimeHours, 2),
                'rate' => $rate,
                'amount_cents' => (int) round(round($overtimeHours, 2) * $rateCents),
            ],
            PayrollCalculation::Percent => [
                'quantity' => 1.0,
                'rate' => $rate,
                'amount_cents' => (int) round($baseCents * $rate / 100),
            ],
            PayrollCalculation::Manual => [
                'quantity' => 1.0,
                'rate' => $rate,
                'amount_cents' => $rateCents,
            ],
        };
    }

    public static function net(int $grossCents, int $deductionCents): int
    {
        return $grossCents - $deductionCents;
    }
}
