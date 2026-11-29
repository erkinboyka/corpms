<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FIN-03: строки выписки. line_hash сохраняет повторяющиеся строки (разный
 * row_number), а ссылки на платёж/проводку делают сверку одно-к-одному.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fin_bank_statement_lines', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('statement_id')->constrained('fin_bank_statements')->cascadeOnDelete();
            $table->string('line_hash', 64);
            $table->unsignedInteger('row_number');
            $table->date('booked_at');
            $table->string('description', 255);
            $table->string('counterparty', 255)->nullable();
            $table->string('reference', 128)->nullable();
            $table->decimal('amount', 14, 2);
            $table->string('direction');
            $table->string('status')->default('unmatched');
            $table->foreignId('matched_payment_id')->nullable()->constrained('fin_payments')->nullOnDelete();
            $table->foreignId('matched_transaction_id')->nullable()->constrained('fin_transactions')->nullOnDelete();
            $table->string('match_rule')->nullable();
            $table->unsignedInteger('match_score')->nullable();
            $table->timestamp('matched_at')->nullable();
            $table->string('notes', 255)->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'statement_id', 'line_hash'], 'fbsl_company_statement_hash_unique');
            $table->index(['company_id', 'booked_at']);
            $table->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fin_bank_statement_lines');
    }
};
