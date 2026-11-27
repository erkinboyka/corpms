<?php

declare(strict_types=1);

use App\Shared\Enums\FinTransactionSource;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sales loop: коммерческое предложение → заказ → счёт → отгрузка → оплата → возврат.
 *
 * Базовая валюта — TJS (2 знака). Суммы и ставки хранятся на документах;
 * автоматический расчёт НДС не применяется, пока правила ТР не утверждены.
 * Повторная отгрузка/оплата/возврат останавливаются уникальным business_key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fin_transactions', static function (Blueprint $table): void {
            $table->enum('source', array_column(FinTransactionSource::cases(), 'value'))
                ->default(FinTransactionSource::Manual->value)
                ->change();
        });

        // TJS — базовая валюта продаж; старые компании сохраняют свои счета.
        Schema::table('fin_accounts', static function (Blueprint $table): void {
            $table->string('currency', 3)->default('TJS')->change();
        });

        Schema::create('sales_quotes', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->nullable()->constrained('crm_clients')->nullOnDelete();
            $table->foreignId('deal_id')->nullable()->constrained('crm_deals')->nullOnDelete();
            $table->string('number', 32);
            $table->string('currency', 3)->default('TJS');
            $table->enum('status', ['draft', 'sent', 'accepted', 'rejected', 'converted'])->default('draft');
            $table->date('issue_date');
            $table->date('valid_until')->nullable();
            $table->decimal('subtotal', 14, 2)->default(0);
            $table->decimal('discount_amount', 14, 2)->default(0);
            $table->decimal('tax_amount', 14, 2)->default(0);
            $table->decimal('total', 14, 2)->default(0);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->index(['company_id', 'status']);
        });

        Schema::create('sales_quote_items', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('quote_id')->constrained('sales_quotes')->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('name', 255);
            $table->decimal('quantity', 14, 3);
            $table->decimal('unit_price', 14, 2);
            $table->decimal('discount_percent', 5, 2)->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->decimal('line_total', 14, 2)->default(0);
            $table->timestamps();

            $table->index('quote_id');
        });

        Schema::create('sales_orders', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->nullable()->constrained('crm_clients')->nullOnDelete();
            $table->foreignId('quote_id')->nullable()->constrained('sales_quotes')->nullOnDelete();
            $table->foreignId('deal_id')->nullable()->constrained('crm_deals')->nullOnDelete();
            $table->foreignId('warehouse_id')->nullable()->constrained('warehouses')->nullOnDelete();
            $table->string('number', 32);
            $table->string('currency', 3)->default('TJS');
            $table->enum('status', ['draft', 'confirmed', 'invoiced', 'shipped', 'paid', 'cancelled', 'returned'])->default('draft');
            $table->date('order_date');
            $table->date('expected_close_date')->nullable();
            $table->timestamp('shipped_at')->nullable();
            $table->decimal('subtotal', 14, 2)->default(0);
            $table->decimal('discount_amount', 14, 2)->default(0);
            $table->decimal('tax_amount', 14, 2)->default(0);
            $table->decimal('total', 14, 2)->default(0);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->unique('quote_id');
            $table->index(['company_id', 'status']);
        });

        Schema::create('sales_order_items', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('sales_orders')->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('name', 255);
            $table->decimal('quantity', 14, 3);
            $table->decimal('unit_price', 14, 2);
            $table->decimal('discount_percent', 5, 2)->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->decimal('line_total', 14, 2)->default(0);
            $table->decimal('shipped_quantity', 14, 3)->default(0);
            $table->timestamps();

            $table->index('order_id');
        });

        Schema::create('sales_returns', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->constrained('sales_orders')->cascadeOnDelete();
            $table->string('number', 32);
            $table->string('business_key', 64)->nullable();
            $table->enum('status', ['draft', 'confirmed', 'cancelled'])->default('draft');
            $table->text('reason')->nullable();
            $table->decimal('amount', 14, 2)->default(0);
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->unique(['company_id', 'business_key']);
            $table->index(['company_id', 'status']);
        });

        Schema::create('sales_return_items', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('return_id')->constrained('sales_returns')->cascadeOnDelete();
            $table->foreignId('order_item_id')->constrained('sales_order_items')->cascadeOnDelete();
            $table->decimal('quantity', 14, 3);
            $table->decimal('unit_price', 14, 2);
            $table->decimal('line_total', 14, 2)->default(0);
            $table->timestamps();

            $table->index('return_id');
        });

        Schema::table('fin_invoices', static function (Blueprint $table): void {
            $table->foreignId('sales_order_id')->nullable()->constrained('sales_orders')->nullOnDelete();
            $table->decimal('tax_amount', 14, 2)->default(0);
            $table->unique('sales_order_id');
        });

        Schema::table('fin_payments', static function (Blueprint $table): void {
            $table->string('business_key', 64)->nullable();
            $table->unique(['company_id', 'business_key']);
        });

        Schema::table('stock_movements', static function (Blueprint $table): void {
            $table->string('source_type', 32)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('business_key', 64)->nullable();
            $table->unique(['company_id', 'business_key']);
            $table->index(['company_id', 'source_type', 'source_id']);
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', static function (Blueprint $table): void {
            $table->dropUnique(['company_id', 'business_key']);
            $table->dropIndex(['company_id', 'source_type', 'source_id']);
            $table->dropColumn(['source_type', 'source_id', 'business_key']);
        });
        Schema::table('fin_payments', static function (Blueprint $table): void {
            $table->dropUnique(['company_id', 'business_key']);
            $table->dropColumn('business_key');
        });
        Schema::table('fin_invoices', static function (Blueprint $table): void {
            $table->dropUnique(['sales_order_id']);
            $table->dropColumn(['sales_order_id', 'tax_amount']);
        });

        Schema::dropIfExists('sales_return_items');
        Schema::dropIfExists('sales_returns');
        Schema::dropIfExists('sales_order_items');
        Schema::dropIfExists('sales_orders');
        Schema::dropIfExists('sales_quote_items');
        Schema::dropIfExists('sales_quotes');

        Schema::table('fin_transactions', static function (Blueprint $table): void {
            $table->enum('source', ['manual', 'invoice_payment', 'purchase_obligation_payment'])
                ->default(FinTransactionSource::Manual->value)
                ->change();
        });

        Schema::table('fin_accounts', static function (Blueprint $table): void {
            $table->string('currency', 3)->default('RUB')->change();
        });
    }
};
