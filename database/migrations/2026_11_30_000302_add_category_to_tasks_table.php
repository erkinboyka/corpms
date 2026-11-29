<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->foreignId('category_id')
                ->nullable()
                ->constrained('task_categories')
                ->nullOnDelete();
            $table->index(['company_id', 'category_id'], 'tasks_company_category_idx');
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropIndex('tasks_company_category_idx');
            $table->dropForeign(['category_id']);
            $table->dropColumn('category_id');
        });
    }
};
