<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AI tenant isolation: история AI-диалога хранит company_id и читается только
 * в пределах компании спрашивающего. Существующие строки бэкфилятся через
 * сотрудника (корреляционный подзапрос работает и на MySQL, и на SQLite).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_conversations', function (Blueprint $table): void {
            $table->foreignId('company_id')->nullable()->after('employee_id')
                ->constrained('companies')->nullOnDelete();
        });

        DB::table('ai_conversations')
            ->whereNull('company_id')
            ->update([
                'company_id' => DB::raw(
                    '(select employees.company_id from employees '
                    .'where employees.id = ai_conversations.employee_id limit 1)',
                ),
            ]);

        Schema::table('ai_conversations', function (Blueprint $table): void {
            $table->index(['company_id', 'employee_id', 'id'], 'ai_conversations_tenant_history_index');
        });
    }

    public function down(): void
    {
        Schema::table('ai_conversations', function (Blueprint $table): void {
            $table->dropIndex('ai_conversations_tenant_history_index');
            $table->dropForeign(['company_id']);
            $table->dropColumn('company_id');
        });
    }
};
