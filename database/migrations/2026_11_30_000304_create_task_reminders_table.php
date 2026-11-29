<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('task_reminders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('task_id')->constrained('tasks')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->dateTime('remind_at');
            $table->string('status', 32)->default('pending');
            $table->string('notification_key', 64);
            $table->timestamp('sent_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'notification_key'], 'task_reminder_company_key_unique');
            $table->index(['company_id', 'status', 'remind_at'], 'task_reminder_company_status_due_idx');
            $table->index('task_id', 'task_reminder_task_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_reminders');
    }
};
