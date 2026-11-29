<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Позиции competitive quote: сумма строки хранится в копейках через decimal(14,2).
     */
    public function up(): void
    {
        Schema::create('purchase_quote_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('quote_id')->constrained('purchase_quotes')->cascadeOnDelete();
            $table->foreignId('requisition_item_id')->nullable()->constrained('purchase_requisition_items')->nullOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 150);
            $table->decimal('quantity', 14, 3);
            $table->decimal('unit_price', 14, 2);
            $table->decimal('line_total', 14, 2);
            $table->timestamps();

            $table->index('quote_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_quote_items');
    }
};
