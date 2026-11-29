<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * PROC-02: competitive quotes поставщиков по заявке на закупку.
     */
    public function up(): void
    {
        Schema::create('purchase_quotes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('requisition_id')->constrained('purchase_requisitions')->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained()->cascadeOnDelete();
            $table->string('number', 32);
            $table->string('status', 32)->default('draft');
            $table->date('quoted_at')->nullable();
            $table->date('valid_until')->nullable();
            $table->char('currency', 3)->default('TJS');
            $table->decimal('total', 14, 2)->default(0);
            $table->unsignedInteger('lead_time_days')->nullable();
            $table->string('payment_terms')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('selected_at')->nullable();
            $table->foreignId('selected_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('business_key')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->unique(['company_id', 'business_key']);
            $table->index(['company_id', 'requisition_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_quotes');
    }
};
