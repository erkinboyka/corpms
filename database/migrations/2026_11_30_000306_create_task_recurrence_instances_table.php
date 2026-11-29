<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('task_recurrence_instances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('recurrence_id')->constrained('task_recurrences')->cascadeOnDelete();
            // Задача может быть удалена — ключ идемпотентности сохраняется.
            $table->foreignId('task_id')->nullable()->constrained('tasks')->nullOnDelete();
            $table->string('occurrence_key', 64);
            $table->timestamp('generated_at');
            $table->timestamps();

            $table->unique(['company_id', 'recurrence_id', 'occurrence_key'], 'task_recurrence_instance_key_unique');
            $table->index('recurrence_id', 'task_recurrence_instance_recurrence_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_recurrence_instances');
    }
};
