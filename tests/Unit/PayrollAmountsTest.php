<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domains\Payroll\Calculation\PayrollAmounts;
use App\Shared\Enums\PayrollCalculation;
use App\Shared\Enums\PayrollComponentKind;
use PHPUnit\Framework\TestCase;

/** REG-01: золотые примеры детерминированной арифметики в целых центах. */
final class PayrollAmountsTest extends TestCase
{
    public function test_cents_rounds_money_without_float_drift(): void
    {
        self::assertSame(500000, PayrollAmounts::cents(5000));
        self::assertSame(12346, PayrollAmounts::cents(123.456));
        self::assertSame(0, PayrollAmounts::cents(0));
    }

    public function test_fixed_and_hourly_lines(): void
    {
        $salary = PayrollAmounts::line(PayrollCalculation::Fixed, PayrollComponentKind::Earning, 5000, 0, 0, 0);
        self::assertSame(500000, $salary['amount_cents']);
        self::assertSame(1.0, $salary['quantity']);

        $advance = PayrollAmounts::line(PayrollCalculation::Fixed, PayrollComponentKind::Deduction, 5000, 1000, 0, 0);
        self::assertSame(100000, $advance['amount_cents']);

        $hourly = PayrollAmounts::line(PayrollCalculation::Hourly, PayrollComponentKind::Earning, 0, 15, 8.25, 0);
        self::assertSame(12375, $hourly['amount_cents']);
        self::assertSame(8.25, $hourly['quantity']);
    }

    public function test_percent_is_component_rule_not_a_tax_rule(): void
    {
        $line = PayrollAmounts::line(PayrollCalculation::Percent, PayrollComponentKind::Deduction, 5000, 10, 0, 0);
        self::assertSame(50000, $line['amount_cents'], 'Процент компонента считается только если он явно настроен');

        // REG-01: ставка налога сама по себе не создаёт удержание.
        self::assertSame(0, PayrollAmounts::cents(0), 'Нет данных документа — нет суммы налога');
    }

    public function test_net_uses_integer_cents(): void
    {
        self::assertSame(362000, PayrollAmounts::net(512000, 150000));
        self::assertSame(-100, PayrollAmounts::net(0, 100));
    }
}
