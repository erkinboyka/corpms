<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PROC-01: обязательство перед поставщиком отражается существующей цепочкой
 * fin_invoices + fin_payments + fin_transactions.
 *
 * Supplier invoices are ordinary invoices with supplier_id present; no new
 * obligation table is introduced. purchase_order_id is unique, so an order
 * produces exactly one supplier invoice. The legacy purchase_obligations*
 * tables are intentionally left in place (not dropped) but are no longer
 * used by the active purchasing chain.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fin_invoices', static function (Blueprint $table): void {
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->foreignId('purchase_order_id')->nullable()->constrained('purchase_orders')->nullOnDelete();
            $table->string('business_key', 64)->nullable();

            $table->unique('purchase_order_id');
            $table->unique(['company_id', 'business_key']);
            $table->index(['company_id', 'supplier_id']);
            // Existing sales_order_id unique index is preserved as-is.
        });

        // Supplier payment keys include the full payment reference.
        Schema::table('fin_payments', static function (Blueprint $table): void {
            $table->string('business_key', 128)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('fin_invoices', static function (Blueprint $table): void {
            $table->dropUnique(['purchase_order_id']);
            $table->dropUnique(['company_id', 'business_key']);
            $table->dropIndex(['company_id', 'supplier_id']);
            $table->dropForeign(['supplier_id']);
            $table->dropForeign(['purchase_order_id']);
            $table->dropColumn(['supplier_id', 'purchase_order_id', 'business_key']);
        });

        Schema::table('fin_payments', static function (Blueprint $table): void {
            $table->string('business_key', 64)->nullable()->change();
        });
    }
};
