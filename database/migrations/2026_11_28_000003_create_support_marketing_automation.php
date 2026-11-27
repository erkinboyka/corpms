<?php

declare(strict_types=1);

use App\Shared\Enums\AutomationAction;
use App\Shared\Enums\AutomationTrigger;
use App\Shared\Enums\MarketingCampaignStatus;
use App\Shared\Enums\MarketingRecipientStatus;
use App\Shared\Enums\SupportTicketChannel;
use App\Shared\Enums\SupportTicketEventKind;
use App\Shared\Enums\SupportTicketPriority;
use App\Shared\Enums\SupportTicketStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Support/helpdesk, настраиваемые автоматизации и планирование рассылок.
 *
 * Автоматизации используют только внутренние действия и in-app уведомления.
 * Кампании хранят аудиторию и состояние подготовки; реальная отправка email
 * не выполняется и не заявляется.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_tickets', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('number', 32);
            $table->string('subject', 255);
            $table->text('description');
            $table->enum('status', array_column(SupportTicketStatus::cases(), 'value'))->default(SupportTicketStatus::New->value);
            $table->enum('priority', array_column(SupportTicketPriority::cases(), 'value'))->default(SupportTicketPriority::Medium->value);
            $table->enum('channel', array_column(SupportTicketChannel::cases(), 'value'));
            $table->foreignId('client_id')->nullable()->constrained('crm_clients')->nullOnDelete();
            $table->foreignId('deal_id')->nullable()->constrained('crm_deals')->nullOnDelete();
            $table->foreignId('assignee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->string('requester_name', 255)->nullable();
            $table->string('requester_email', 255)->nullable();
            $table->string('requester_phone', 32)->nullable();
            $table->unsignedInteger('sla_hours')->default(0);
            $table->timestamp('sla_due_at')->nullable();
            $table->timestamp('sla_breached_at')->nullable();
            $table->timestamp('first_response_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->string('business_key', 128)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->unique(['company_id', 'business_key']);
            $table->index(['company_id', 'status']);
            $table->index(['company_id', 'assignee_id']);
            $table->index(['company_id', 'sla_due_at']);
        });

        Schema::create('support_ticket_messages', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ticket_id')->constrained('support_tickets')->cascadeOnDelete();
            $table->foreignId('author_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->text('body');
            $table->boolean('is_internal')->default(false);
            $table->timestamps();

            $table->index(['ticket_id', 'created_at']);
        });

        Schema::create('support_ticket_events', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ticket_id')->constrained('support_tickets')->cascadeOnDelete();
            $table->enum('kind', array_column(SupportTicketEventKind::cases(), 'value'));
            $table->json('payload')->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->timestamps();

            $table->index(['ticket_id', 'created_at']);
        });

        Schema::create('automation_rules', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->enum('trigger', array_column(AutomationTrigger::cases(), 'value'));
            $table->json('conditions')->nullable();
            $table->json('actions');
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'name']);
            $table->index(['company_id', 'trigger', 'is_active']);
        });

        Schema::create('automation_rule_runs', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('rule_id')->constrained('automation_rules')->cascadeOnDelete();
            $table->foreignId('ticket_id')->constrained('support_tickets')->cascadeOnDelete();
            $table->string('event_key', 160);
            $table->enum('status', ['applied', 'skipped', 'failed']);
            $table->json('details')->nullable();
            $table->timestamps();

            $table->unique(['rule_id', 'event_key']);
            $table->index(['company_id', 'ticket_id']);
        });

        Schema::create('marketing_campaigns', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('number', 32);
            $table->string('name', 120);
            $table->enum('status', array_column(MarketingCampaignStatus::cases(), 'value'))
                ->default(MarketingCampaignStatus::Draft->value);
            $table->string('subject', 255)->nullable();
            $table->text('body')->nullable();
            $table->json('audience')->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->index(['company_id', 'status']);
        });

        Schema::create('marketing_campaign_recipients', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('campaign_id')->constrained('marketing_campaigns')->cascadeOnDelete();
            $table->foreignId('client_id')->constrained('crm_clients')->cascadeOnDelete();
            $table->string('email', 255);
            $table->enum('status', array_column(MarketingRecipientStatus::cases(), 'value'))
                ->default(MarketingRecipientStatus::Planned->value);
            $table->timestamps();

            $table->unique(['campaign_id', 'client_id']);
            $table->index(['company_id', 'campaign_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_campaign_recipients');
        Schema::dropIfExists('marketing_campaigns');
        Schema::dropIfExists('automation_rule_runs');
        Schema::dropIfExists('automation_rules');
        Schema::dropIfExists('support_ticket_events');
        Schema::dropIfExists('support_ticket_messages');
        Schema::dropIfExists('support_tickets');
    }
};
