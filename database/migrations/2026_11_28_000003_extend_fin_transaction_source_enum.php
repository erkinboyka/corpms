<?php

declare(strict_types=1);

use App\Shared\Enums\FinTransactionSource;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PROC-01: supplier invoice payments get their own fin_transactions.source.
 *
 * Older migrations rebuild the enum from FinTransactionSource::cases(), so
 * fresh installs already contain the new value. On MySQL an existing enum
 * constraint must nevertheless be extended in place; SQLite stores the enum
 * as plain text and needs no DDL here.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->applyValues(array_column(FinTransactionSource::cases(), 'value'));
    }

    public function down(): void
    {
        $previous = array_values(array_filter(
            array_column(FinTransactionSource::cases(), 'value'),
            static fn (string $value): bool => $value !== FinTransactionSource::SupplierInvoicePayment->value,
        ));

        $this->applyValues($previous);
    }

    /** @param array<int, string> $values */
    private function applyValues(array $values): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return;
        }

        $quoted = implode(', ', array_map(
            static fn (string $value): string => "'".str_replace("'", "''", $value)."'",
            $values,
        ));

        DB::statement("ALTER TABLE `fin_transactions` MODIFY `source` ENUM({$quoted}) NOT NULL DEFAULT 'manual'");
    }
};
