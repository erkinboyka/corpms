<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * PRJ-01: зависимости задач должны быть tenant-scoped.
     *
     * Таблица task_dependencies существует с этапа задач, но не использовалась.
     * Добавляем company_id и бэкфилл из задачи-зависимости; сервис всегда
     * записывает company_id явно, чтобы запросы не смешивали компании.
     */
    public function up(): void
    {
        Schema::table('task_dependencies', function (Blueprint $table) {
            $table->foreignId('company_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
            $table->index(['company_id', 'task_id']);
            $table->index(['company_id', 'depends_on_task_id']);
        });

        DB::table('task_dependencies')
            ->select(['id', 'task_id'])
            ->orderBy('id')
            ->chunkById(500, function ($rows): void {
                $companies = DB::table('tasks')
                    ->whereIn('id', $rows->pluck('task_id')->all())
                    ->pluck('company_id', 'id');

                foreach ($rows as $row) {
                    $companyId = $companies[$row->task_id] ?? null;

                    if ($companyId !== null) {
                        DB::table('task_dependencies')
                            ->where('id', $row->id)
                            ->update(['company_id' => $companyId]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('task_dependencies', function (Blueprint $table) {
            $table->dropIndex(['company_id', 'task_id']);
            $table->dropIndex(['company_id', 'depends_on_task_id']);
            $table->dropConstrainedForeignId('company_id');
        });
    }
};
