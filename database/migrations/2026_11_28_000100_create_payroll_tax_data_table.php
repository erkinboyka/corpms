<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * REG-01: ставки и суммы налогов хранятся как данные документа.
     * Никакого автоматического расчёта по неподтверждённым правилам ТР.
     */
    public function up(): void
    {
        Schema::create('payroll_tax_data', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('period_id')->constrained('payroll_periods')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->foreignId('component_id')->constrained('salary_components')->restrictOnDelete();
            $table->decimal('rate', 5, 2)->nullable();
            $table->decimal('amount', 14, 2);
            $table->string('note')->nullable();
            $table->foreignId('provided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('provided_at')->nullable();
            $table->timestamps();

            $table->unique(['period_id', 'employee_id', 'component_id'], 'payroll_tax_data_unique');
            $table->index(['company_id', 'period_id'], 'payroll_tax_data_company_period');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_tax_data');
    }
};
