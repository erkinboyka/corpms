<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P2-4: неизменяемый (на уровне моделей) архив журнала аудита.
 *
 * company_id обязателен: строки журнала без компании в архив не попадают.
 * Хэш-цепочка ведётся по записям внутри компании, манифест батча подписывает
 * границы батча и крайние хэши цепочки. Удаление просроченных батчей делает
 * только сервис retention через query builder (модели запрещают update/delete).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_archive_batches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('batch_key', 32)->unique();
            $table->unsignedInteger('entry_count');
            $table->dateTime('from_created_at');
            $table->dateTime('to_created_at');
            $table->char('first_entry_hash', 64);
            $table->char('last_entry_hash', 64);
            $table->char('prev_batch_hash', 64)->nullable();
            $table->char('manifest_hash', 64);
            $table->timestamp('created_at');
            $table->index(['company_id', 'created_at'], 'audit_archive_batches_company_created_index');
        });

        Schema::create('audit_archive_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('batch_id')->constrained('audit_archive_batches')->cascadeOnDelete();
            // Идемпотентность: одну и ту же строку audit_logs нельзя заархивировать дважды.
            $table->unsignedBigInteger('audit_log_id')->unique();
            $table->dateTime('source_created_at');
            $table->string('action', 64);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('object_type', 64)->nullable();
            $table->unsignedBigInteger('object_id')->nullable();
            $table->text('payload');
            $table->char('payload_hash', 64);
            $table->char('prev_hash', 64)->nullable();
            $table->char('entry_hash', 64);
            $table->timestamp('created_at');
            $table->index(['company_id', 'id'], 'audit_archive_entries_company_id_index');
            $table->index(['batch_id', 'id'], 'audit_archive_entries_batch_id_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_archive_entries');
        Schema::dropIfExists('audit_archive_batches');
    }
};
