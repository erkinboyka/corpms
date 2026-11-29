<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI Actions (AI-03): устойчивый черновик плана, шаги и история решений.
 *
 * Ни один бизнес-объект не создаётся на этапе черновика — здесь хранится только
 * намерение, отпечаток аргументов и явное решение пользователя. company_id
 * дублируется во всех таблицах: это граница тенанта для TenantGuard и HTTP-middleware.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_action_plans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 20)->default('draft');
            $table->string('source', 20)->default('panel');
            $table->text('question')->nullable();
            $table->string('summary', 255)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'status', 'id'], 'ai_action_plans_tenant_status_idx');
            $table->index(['company_id', 'employee_id', 'id'], 'ai_action_plans_tenant_author_idx');
        });

        Schema::create('ai_action_steps', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained('ai_action_plans')->cascadeOnDelete();
            $table->string('tool', 64);
            $table->string('permission', 64)->nullable();
            $table->json('args');
            $table->string('fingerprint', 64);
            $table->string('status', 20)->default('draft');
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedInteger('max_attempts')->default(3);
            $table->timestamp('next_attempt_at')->nullable();
            $table->string('idempotency_key', 64)->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->json('result')->nullable();
            $table->json('undo_metadata')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->unique('idempotency_key', 'ai_action_steps_idempotency_key_unique');
            $table->index(['company_id', 'status', 'id'], 'ai_action_steps_tenant_status_idx');
            $table->index(['plan_id', 'status'], 'ai_action_steps_plan_status_idx');
            $table->index(['company_id', 'fingerprint'], 'ai_action_steps_tenant_fingerprint_idx');
        });

        Schema::create('ai_action_approvals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained('ai_action_plans')->cascadeOnDelete();
            $table->foreignId('step_id')->nullable()->constrained('ai_action_steps')->cascadeOnDelete();
            $table->string('decision', 20);
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at');
            $table->string('fingerprint', 64)->nullable();
            $table->string('reason', 500)->nullable();
            $table->string('idempotency_key', 64);
            $table->timestamps();

            $table->unique('idempotency_key', 'ai_action_approvals_idempotency_key_unique');
            $table->index(['company_id', 'plan_id', 'id'], 'ai_action_approvals_tenant_plan_idx');
            $table->index(['company_id', 'decision', 'id'], 'ai_action_approvals_tenant_decision_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_action_approvals');
        Schema::dropIfExists('ai_action_steps');
        Schema::dropIfExists('ai_action_plans');
    }
};
