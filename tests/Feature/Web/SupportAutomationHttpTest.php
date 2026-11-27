<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use App\Domains\Support\Services\SupportTicketService;
use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\AutomationRule;
use App\Models\AutomationRuleRun;
use App\Models\Company;
use App\Models\CrmClient;
use App\Models\Employee;
use App\Models\EmployeePermissionOverride;
use App\Models\EmployeeRole;
use App\Models\MarketingCampaign;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SupportTicket;
use App\Models\User;
use App\Shared\Enums\PermissionScope;
use App\Support\Sidebar;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Helpdesk, автоматизации и кампании через веб: SLA, история, аудит, уведомления, tenant-изоляция. */
final class SupportAutomationHttpTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Company $foreign;

    private User $admin;

    private Employee $adminEmployee;

    private User $viewer;

    private Employee $viewerEmployee;

    private CrmClient $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);

        $this->company = Company::create(['name' => 'Support Co', 'code' => 'supportco']);
        $this->foreign = Company::create(['name' => 'Support Foreign', 'code' => 'supportforeign']);

        $this->admin = User::factory()->create(['email' => 'support-admin@corpms.demo']);
        $this->adminEmployee = $this->employee($this->company, 'SUP-1', 'Админ', 'Поддержки', $this->admin, 'super_admin');

        $this->viewer = User::factory()->create(['email' => 'support-viewer@corpms.demo']);
        $this->viewerEmployee = $this->employee($this->company, 'SUP-2', 'Иван', 'Наблюдатель', $this->viewer, 'employee');
        $this->override($this->viewerEmployee, 'support.view', PermissionScope::Company);

        $this->client = CrmClient::create([
            'company_id' => $this->company->id,
            'name' => 'Клиент поддержки',
            'kind' => 'company',
            'status' => 'active',
            'email' => 'client@corpms.demo',
        ]);

        $this->actingAs($this->admin);
    }

    public function test_helpdesk_flow_sets_sla_history_audit_and_in_app_notification(): void
    {
        $this->post('/support/tickets', [
            'subject' => 'Не работает вход',
            'description' => 'Ошибка после обновления пароля',
            'channel' => 'website',
            'priority' => 'high',
            'assignee_id' => $this->adminEmployee->id,
            'client_id' => $this->client->id,
        ])->assertRedirect();

        $ticket = SupportTicket::query()->where('company_id', $this->company->id)->firstOrFail();
        self::assertSame('new', $ticket->status->value);
        self::assertSame('high', $ticket->priority->value);
        self::assertSame(8, (int) $ticket->sla_hours);
        self::assertNotNull($ticket->sla_due_at);
        self::assertSame(1, $ticket->events()->where('kind', 'created')->count());
        self::assertTrue(AuditLog::query()->where('action', 'support.ticket_created')
            ->where('company_id', $this->company->id)->exists());
        self::assertTrue(AppNotification::query()->where('recipient_id', $this->adminEmployee->id)
            ->where('type', 'support.ticket_created')->exists());

        $this->post('/support/tickets/'.$ticket->id.'/messages', [
            'body' => 'Ответили пользователю',
        ])->assertRedirect();

        $ticket->refresh();
        self::assertSame('open', $ticket->status->value);
        self::assertNotNull($ticket->first_response_at);
        self::assertSame(1, $ticket->events()->where('kind', 'message_added')->count());

        $this->post('/support/tickets/'.$ticket->id.'/status', ['status' => 'resolved'])->assertRedirect();
        $ticket->refresh();
        self::assertSame('resolved', $ticket->status->value);
        self::assertNotNull($ticket->resolved_at);

        $this->get('/support/tickets/'.$ticket->id)->assertOk()->assertSee('История');
    }

    public function test_sla_breach_is_marked_once_with_event_audit_and_notification(): void
    {
        $ticket = SupportTicket::query()->create([
            'company_id' => $this->company->id,
            'number' => 'TK-SLA-1',
            'subject' => 'Просроченный тикет',
            'description' => 'Проверка SLA',
            'channel' => 'website',
            'status' => 'open',
            'priority' => 'high',
            'sla_hours' => 8,
            'sla_due_at' => now()->subHour(),
            'assignee_id' => $this->adminEmployee->id,
            'created_by' => $this->admin->id,
        ]);

        $service = app(SupportTicketService::class);
        self::assertSame(1, $service->markBreached($this->company->id));
        self::assertSame(0, $service->markBreached($this->company->id));

        $ticket->refresh();
        self::assertNotNull($ticket->sla_breached_at);
        self::assertSame(1, $ticket->events()->where('kind', 'sla_breached')->count());
        self::assertTrue(AuditLog::query()->where('action', 'support.ticket_sla_breached')
            ->where('company_id', $this->company->id)->exists());
        self::assertTrue(AppNotification::query()->where('recipient_id', $this->adminEmployee->id)
            ->where('type', 'support.sla_breached')->exists());
    }

    public function test_tenant_isolation_and_company_scope_permissions_are_enforced(): void
    {
        $foreignTicket = SupportTicket::query()->create([
            'company_id' => $this->foreign->id,
            'number' => 'TK-FOREIGN-1',
            'subject' => 'Чужой тикет',
            'description' => 'Не должен быть виден',
            'channel' => 'website',
            'status' => 'new',
            'priority' => 'medium',
            'sla_hours' => 24,
        ]);

        $this->get('/support/tickets/'.$foreignTicket->id)->assertForbidden();
        $this->post('/support/tickets/'.$foreignTicket->id.'/status', ['status' => 'open'])->assertForbidden();

        $this->actingAs($this->viewer);
        $this->get('/support/tickets')->assertOk();
        $this->post('/support/tickets', [
            'subject' => 'Нет права',
            'description' => 'Только чтение',
            'channel' => 'website',
        ])->assertForbidden();

        $narrow = User::factory()->create(['email' => 'support-narrow@corpms.demo']);
        $narrowEmployee = $this->employee($this->company, 'SUP-3', 'Узкий', 'Сотрудник', $narrow, 'employee');
        $this->override($narrowEmployee, 'support.view', PermissionScope::Company);
        $this->override($narrowEmployee, 'automation.manage', PermissionScope::Own);

        $this->actingAs($narrow);
        $this->get('/support/automation')->assertForbidden();
    }

    public function test_automation_applies_internal_actions_and_records_runs(): void
    {
        $this->post('/support/automation', [
            'name' => 'Срочные заявки сайта',
            'trigger' => 'ticket_created',
            'conditions' => json_encode(['channel' => 'website'], JSON_THROW_ON_ERROR),
            'actions' => json_encode([
                ['type' => 'set_priority', 'value' => 'urgent'],
                ['type' => 'notify', 'value' => [$this->adminEmployee->id]],
            ], JSON_THROW_ON_ERROR),
            'is_active' => '1',
        ])->assertRedirect();

        $rule = AutomationRule::query()->firstOrFail();
        self::assertTrue($rule->is_active);
        self::assertSame(['channel' => 'website'], $rule->conditions);
        self::assertSame('set_priority', $rule->actions[0]['type'] ?? null);

        $this->post('/support/tickets', [
            'subject' => 'Срочная заявка',
            'description' => 'Нужна автоматизация',
            'channel' => 'website',
        ])->assertRedirect();

        $ticket = SupportTicket::query()->where('subject', 'Срочная заявка')->firstOrFail();
        self::assertSame('urgent', $ticket->priority->value);
        self::assertSame(2, (int) $ticket->sla_hours);
        self::assertSame(1, AutomationRuleRun::query()->where('ticket_id', $ticket->id)->where('status', 'applied')->count());
        self::assertSame(1, $ticket->events()->where('kind', 'automation_applied')->count());
        self::assertTrue(AuditLog::query()->where('action', 'support.automation_applied')->exists());
        self::assertTrue(AppNotification::query()->where('type', 'support.automation')->exists());

        $this->get('/support/tickets/'.$ticket->id)->assertSee('Запуски автоматизаций');
    }

    public function test_marketing_campaign_prepares_audience_without_sending_email(): void
    {
        Mail::fake();

        $this->post('/marketing/campaigns', [
            'name' => 'Кампания ноября',
            'subject' => 'Новости',
            'body' => 'Только подготовка',
            'audience' => [$this->client->id],
        ])->assertRedirect();

        $campaign = MarketingCampaign::query()->where('name', 'Кампания ноября')->firstOrFail();
        self::assertSame('draft', $campaign->status->value);
        self::assertSame(1, $campaign->recipients()->where('status', 'planned')->count());

        $this->post('/marketing/campaigns/'.$campaign->id.'/prepare')->assertRedirect();
        $campaign->refresh();
        self::assertSame('prepared', $campaign->status->value);
        self::assertTrue(AuditLog::query()->where('action', 'marketing.campaign_prepared')->exists());
        self::assertTrue(AppNotification::query()->where('type', 'marketing.prepared')->exists());
        Mail::assertNothingSent();

        $this->get('/marketing/campaigns/'.$campaign->id)->assertSee('Подготовка кампании не отправляет письма');
    }

    public function test_sidebar_exposes_support_modules_by_permission(): void
    {
        $routes = [];
        foreach (Sidebar::build($this->admin) as $item) {
            $routes[] = $item['route'] ?? null;
            foreach ($item['children'] ?? [] as $child) {
                $routes[] = $child['route'] ?? null;
            }
        }
        $routes = array_filter($routes);

        self::assertContains('support.tickets.index', $routes);
        self::assertContains('support.automation.index', $routes);
        self::assertContains('marketing.campaigns.index', $routes);
    }

    private function employee(Company $company, string $number, string $first, string $last, User $user, string $role): Employee
    {
        $employee = Employee::create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'employee_no' => $number,
            'first_name' => $first,
            'last_name' => $last,
            'hired_at' => '2025-01-01',
            'status' => 'active',
        ]);
        EmployeeRole::create([
            'employee_id' => $employee->id,
            'role_id' => Role::query()->where('slug', $role)->value('id'),
        ]);

        return $employee;
    }

    private function override(Employee $employee, string $slug, PermissionScope $scope): void
    {
        EmployeePermissionOverride::create([
            'employee_id' => $employee->id,
            'permission_id' => Permission::query()->where('slug', $slug)->value('id'),
            'scope' => $scope->value,
        ]);
    }
}
