<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FIN-03: приватные заголовки выписок банка. Строки лежат в отдельной таблице,
 * импорт не создаёт проводок — сверка только помечает совпадения.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fin_bank_statements', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fin_account_id')->constrained('fin_accounts')->cascadeOnDelete();
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            $table->string('currency', 3);
            $table->decimal('opening_balance', 14, 2)->nullable();
            $table->decimal('closing_balance', 14, 2)->nullable();
            $table->string('source_path', 255);
            $table->string('fingerprint', 64);
            $table->string('status')->default('draft');
            $table->unsignedInteger('row_count')->default(0);
            $table->unsignedInteger('matched_count')->default(0);
            $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'fingerprint']);
            $table->index(['company_id', 'fin_account_id', 'period_start']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fin_bank_statements');
    }
};
