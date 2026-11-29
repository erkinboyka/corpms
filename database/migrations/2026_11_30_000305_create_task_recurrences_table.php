<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('task_recurrences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('task_id')->constrained('tasks')->cascadeOnDelete();
            $table->string('frequency', 32);
            $table->unsignedInteger('interval')->default(1);
            $table->dateTime('next_due_at');
            $table->dateTime('end_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'task_id'], 'task_recurrence_company_task_unique');
            $table->index(['company_id', 'next_due_at'], 'task_recurrence_company_due_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_recurrences');
    }
};
