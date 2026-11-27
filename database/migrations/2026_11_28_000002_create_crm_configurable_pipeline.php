<?php

declare(strict_types=1);

use App\Shared\Enums\CrmDealStage;
use App\Shared\Enums\CrmAssignmentStrategy;
use App\Shared\Enums\CrmPipelineFieldType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Configurable CRM pipeline: свои стадии, переходы, поля, скоринг, SLA,
 * назначение и проверка дублей. Legacy crm_deals.stage сохраняется как
 * группирующая стадия для BI/AI/Sales и существующих отчётов.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_pipeline_stages', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 64);
            $table->string('name', 120);
            $table->unsignedInteger('sort_order')->default(0);
            $table->unsignedTinyInteger('probability')->default(0);
            $table->enum('legacy_stage', array_column(CrmDealStage::cases(), 'value'));
            $table->boolean('is_closed')->default(false);
            $table->boolean('is_won')->default(false);
            $table->unsignedInteger('sla_hours')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['company_id', 'code']);
            $table->index(['company_id', 'sort_order']);
        });

        Schema::create('crm_pipeline_transitions', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('from_stage_id')->constrained('crm_pipeline_stages')->cascadeOnDelete();
            $table->foreignId('to_stage_id')->constrained('crm_pipeline_stages')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['from_stage_id', 'to_stage_id']);
            $table->index(['company_id', 'from_stage_id']);
        });

        Schema::create('crm_pipeline_fields', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 64);
            $table->string('label', 120);
            $table->enum('type', array_column(CrmPipelineFieldType::cases(), 'value'));
            $table->json('options')->nullable();
            $table->boolean('is_required')->default(false);
            $table->decimal('score_weight', 5, 2)->default(0);
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['company_id', 'code']);
            $table->index(['company_id', 'sort_order']);
        });

        Schema::create('crm_pipeline_rules', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained()->cascadeOnDelete();
            $table->enum('assignment_strategy', array_column(CrmAssignmentStrategy::cases(), 'value'))
                ->default(CrmAssignmentStrategy::Manual->value);
            $table->foreignId('default_owner_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->unsignedSmallInteger('duplicate_window_days')->default(30);
            $table->boolean('match_title')->default(true);
            $table->boolean('match_amount')->default(true);
            $table->decimal('score_stage_weight', 4, 2)->default(1.00);
            $table->timestamps();
        });

        Schema::table('crm_deals', static function (Blueprint $table): void {
            $table->foreignId('pipeline_stage_id')->nullable()->after('stage')
                ->constrained('crm_pipeline_stages')->nullOnDelete();
            $table->json('metadata')->nullable()->after('notes');
            $table->unsignedTinyInteger('score')->default(0)->after('probability');
            $table->timestamp('sla_due_at')->nullable()->after('score');
            $table->timestamp('sla_breached_at')->nullable()->after('sla_due_at');

            $table->index(['company_id', 'pipeline_stage_id']);
            $table->index(['company_id', 'sla_due_at']);
        });
    }

    public function down(): void
    {
        Schema::table('crm_deals', static function (Blueprint $table): void {
            $table->dropForeign(['pipeline_stage_id']);
            $table->dropIndex(['company_id', 'pipeline_stage_id']);
            $table->dropIndex(['company_id', 'sla_due_at']);
            $table->dropColumn(['pipeline_stage_id', 'metadata', 'score', 'sla_due_at', 'sla_breached_at']);
        });

        Schema::dropIfExists('crm_pipeline_rules');
        Schema::dropIfExists('crm_pipeline_fields');
        Schema::dropIfExists('crm_pipeline_transitions');
        Schema::dropIfExists('crm_pipeline_stages');
    }
};
