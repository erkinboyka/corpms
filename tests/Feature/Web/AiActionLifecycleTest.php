<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use App\Domains\Ai\Jobs\ExecuteAiActionStep;
use App\Domains\Ai\Services\AiActionExecutor;
use App\Domains\Ai\Services\AiActionPlanService;
use App\Domains\Notifications\Services\NotificationService;
use App\Models\AiActionApproval;
use App\Models\AiActionPlan;
use App\Models\AiActionStep;
use App\Models\AppNotification;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use App\Shared\Enums\AiActionDecision;
use App\Shared\Enums\AiActionPlanStatus;
use App\Shared\Enums\AiActionStepStatus;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * AI-03: план действий создаётся как черновик, исполнение требует явного
 * разделённого согласования, повторы идемпотентны, tenant и права проверяются
 * и на решении, и перед каждой записью в бизнес-объекты.
 */
final class AiActionLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Company $otherCompany;

    protected Employee $author;

    protected Employee $approver;

    protected Employee $outsider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);
        $this->company = Company::create(['name' => 'Actions Co', 'code' => 'actionsco']);
        $this->otherCompany = Company::create(['name' => 'Other Co', 'code' => 'otherco']);

        $this->author = $this->superAdmin($this->company, 'A-1', 'Анна', 'Авторова');
        $this->approver = $this->superAdmin($this->company, 'A-2', 'Борис', 'Согласователь');
        $this->outsider = $this->superAdmin($this->otherCompany, 'B-1', 'Виктор', 'Другой');
    }

    protected function superAdmin(Company $company, string $no, string $first, string $last): Employee
    {
        $user = User::factory()->create();
        $employee = Employee::create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'employee_no' => $no,
            'first_name' => $first,
            'last_name' => $last,
            'status' => 'active',
        ]);
        EmployeeRole::create([
            'employee_id' => $employee->id,
            'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
        ]);

        return $employee;
    }

    /** @return array{plan: AiActionPlan, steps: array<int, AiActionStep>} */
    protected function draftPlan(): array
    {
        $created = app(AiActionPlanService::class)->createFromBlocks($this->author, [
            [
                'type' => 'task_draft',
                'title' => 'Подготовить отчёт за ноябрь',
                'description' => 'Собрать данные из доступных источников',
                'deadline' => '2026-12-01',
                'priority' => 'high',
            ],
        ], 'Создай задачу подготовить отчёт', 'test');

        self::assertNotNull($created);

        return $created;
    }

    public function test_draft_decoration_persists_only_plan_and_steps_without_business_write(): void
    {
        $draft = [
            'blocks' => [[
                'type' => 'task_draft',
                'title' => 'Подготовить отчёт за ноябрь',
                'deadline' => '2026-12-01',
                'priority' => 'high',
            ]],
        ];

        $decorated = app(AiActionPlanService::class)->decorateDraft($this->author, $draft, 'Создай задачу', 'test');
        $plan = AiActionPlan::query()->sole();
        $step = AiActionStep::query()->sole();

        self::assertSame($plan->id, $decorated['action_plan_id']);
        self::assertStringContainsString('/ai/actions/'.$plan->id, (string) $decorated['approval_url']);
        self::assertSame(AiActionPlanStatus::Draft->value, $decorated['action_plan_status']);
        self::assertSame(AiActionPlanStatus::Draft, $plan->status);
        self::assertSame(AiActionStepStatus::Draft, $step->status);
        self::assertSame('create_task', $step->tool);
        self::assertSame('Подготовить отчёт за ноябрь', $step->args['title']);
        self::assertSame(0, Task::query()->count(), 'черновик не создаёт бизнес-запись');
        self::assertDatabaseHas('audit_logs', [
            'action' => 'ai.action.plan_created',
            'object_type' => 'ai_action_plan',
            'object_id' => $plan->id,
        ]);
    }

    public function test_submit_approve_and_execute_creates_task_once_with_audit_and_app_notification(): void
    {
        Queue::fake();
        $created = $this->draftPlan();
        $plan = $created['plan'];
        $step = $created['steps'][0];

        $this->actingAs($this->author->user)
            ->post(route('ai.actions.submit', $plan))
            ->assertRedirect();

        self::assertSame(AiActionPlanStatus::Pending, $plan->fresh()->status);
        self::assertSame(AiActionStepStatus::Pending, $step->fresh()->status);

        $this->actingAs($this->approver->user)
            ->post(route('ai.actions.approve', $plan), ['reason' => 'Проверено'])
            ->assertRedirect();

        self::assertSame(AiActionPlanStatus::Approved, $plan->fresh()->status);
        self::assertSame(AiActionStepStatus::Approved, $step->fresh()->status);
        self::assertDatabaseHas('ai_action_approvals', [
            'plan_id' => $plan->id,
            'step_id' => $step->id,
            'decision' => AiActionDecision::Approved->value,
            'decided_by' => $this->approver->user_id,
        ]);
        Queue::assertPushed(ExecuteAiActionStep::class, 1);

        $result = app(AiActionExecutor::class)->execute($step->fresh());
        self::assertTrue($result['ok'], (string) ($result['reason'] ?? 'failed'));
        self::assertSame(AiActionStepStatus::Succeeded, $step->fresh()->status);
        self::assertSame(AiActionPlanStatus::Completed, $plan->fresh()->status);

        $task = Task::query()->sole();
        self::assertSame('Подготовить отчёт за ноябрь', $task->title);
        self::assertSame($this->company->id, $task->company_id);

        $again = app(AiActionExecutor::class)->execute($step->fresh());
        self::assertFalse($again['ok']);
        self::assertSame('not_approved', $again['reason'], 'завершённый план не запускается повторно');
        self::assertSame(1, Task::query()->count(), 'повтор не создаёт вторую задачу');

        self::assertDatabaseHas('audit_logs', ['action' => 'ai.action.executed', 'object_id' => $step->id]);
        self::assertTrue(AppNotification::query()
            ->where('channel', NotificationService::CHANNEL_APP)
            ->whereIn('type', ['ai.action.approved', 'ai.action.succeeded'])
            ->exists());
    }

    public function test_author_cannot_approve_and_other_tenant_cannot_view_or_decide(): void
    {
        Queue::fake();
        $created = $this->draftPlan();
        $plan = $created['plan'];

        $service = app(AiActionPlanService::class);

        $selfApproval = $service->approve($plan, $this->author->user);
        self::assertFalse($selfApproval['ok']);
        self::assertSame('approver_must_differ', $selfApproval['reason']);
        self::assertSame(AiActionPlanStatus::Draft, $plan->fresh()->status);

        $this->actingAs($this->author->user)->post(route('ai.actions.submit', $plan))->assertRedirect();

        $tenantApproval = $service->approve($plan, $this->outsider->user);
        self::assertFalse($tenantApproval['ok']);
        self::assertSame('tenant_mismatch', $tenantApproval['reason']);
        self::assertSame(0, AiActionApproval::query()->count());

        $this->actingAs($this->outsider->user)
            ->get(route('ai.actions.show', $plan))
            ->assertForbidden();
    }

    public function test_rejection_blocks_execution_and_is_audited(): void
    {
        Queue::fake();
        $created = $this->draftPlan();
        $plan = $created['plan'];
        $step = $created['steps'][0];

        $this->actingAs($this->author->user)->post(route('ai.actions.submit', $plan))->assertRedirect();
        $this->actingAs($this->approver->user)
            ->post(route('ai.actions.reject', $plan), ['reason' => 'Не актуально'])
            ->assertRedirect();

        self::assertSame(AiActionPlanStatus::Rejected, $plan->fresh()->status);
        self::assertSame(AiActionStepStatus::Rejected, $step->fresh()->status);
        self::assertDatabaseHas('ai_action_approvals', [
            'plan_id' => $plan->id,
            'step_id' => $step->id,
            'decision' => AiActionDecision::Rejected->value,
            'reason' => 'Не актуально',
        ]);

        $result = app(AiActionExecutor::class)->execute($step->fresh());
        self::assertFalse($result['ok']);
        self::assertSame('not_approved', $result['reason']);
        self::assertSame(0, Task::query()->count());
        self::assertDatabaseHas('audit_logs', ['action' => 'ai.action.rejected', 'object_id' => $plan->id]);
    }

    public function test_failed_step_can_be_retried_and_recovered_without_duplicate_task(): void
    {
        Queue::fake();
        $created = $this->draftPlan();
        $plan = $created['plan'];
        $step = $created['steps'][0];

        $this->actingAs($this->author->user)->post(route('ai.actions.submit', $plan))->assertRedirect();
        $this->actingAs($this->approver->user)->post(route('ai.actions.approve', $plan))->assertRedirect();

        $step->forceFill([
            'status' => AiActionStepStatus::Failed,
            'attempts' => 1,
            'last_error' => 'temporary failure',
        ])->save();
        $plan->forceFill(['status' => AiActionPlanStatus::Failed])->save();

        $this->actingAs($this->author->user)
            ->post(route('ai.actions.steps.retry', $step))
            ->assertRedirect();

        self::assertSame(AiActionStepStatus::Queued, $step->fresh()->status);
        Queue::assertPushed(ExecuteAiActionStep::class, 2);

        $this->artisan('corpms:ai-action-recover', ['--step' => (string) $step->id])->assertSuccessful();
        $this->artisan('corpms:ai-action-recover', ['--step' => (string) $step->id])->assertSuccessful();

        self::assertSame(AiActionStepStatus::Succeeded, $step->fresh()->status);
        self::assertSame(1, Task::query()->count(), 'восстановление не дублирует задачу');
    }

    public function test_dangerous_tools_are_never_executable(): void
    {
        $service = app(AiActionPlanService::class);

        foreach (['send_email', 'send_telegram', 'create_payment', 'sign_document', 'crm_update', 'emit_webhook'] as $tool) {
            self::assertFalse($service->isExecutableTool($tool), $tool.' должен быть запрещён');
        }
        self::assertTrue($service->isExecutableTool('create_task'));
        self::assertSame('tasks.create', $service->permissionFor('create_task'));
    }
}
