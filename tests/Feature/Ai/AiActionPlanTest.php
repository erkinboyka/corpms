<?php

declare(strict_types=1);

namespace Tests\Feature\Ai;

use App\Domains\Ai\Services\AiActionExecutor;
use App\Domains\Ai\Services\AiActionPlanService;
use App\Models\AiActionApproval;
use App\Models\AiActionPlan;
use App\Models\AiActionStep;
use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use App\Shared\Enums\AiActionPlanStatus;
use App\Shared\Enums\AiActionStepStatus;
use App\Shared\Enums\EmployeeStatus;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

/**
 * AI-03: черновик Bumi не меняет бизнес-данные; задача создаётся только после
 * явного согласования другим сотрудником и повторной проверки прав/отпечатка.
 */
class AiActionPlanTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected User $author;

    protected Employee $authorEmployee;

    protected User $approver;

    protected Employee $approverEmployee;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        $this->seed(RbacSeeder::class);

        $this->company = Company::create([
            'name' => 'AI Actions Co',
            'code' => 'aiactions',
            'onboarding_completed_at' => now(),
        ]);

        $this->author = User::factory()->create(['email' => 'ai-author@corpms.demo']);
        $this->authorEmployee = $this->employee('AI-A', 'Автор', 'Плана', $this->author->id, $this->company->id);
        $this->assignRole($this->authorEmployee);

        $this->approver = User::factory()->create(['email' => 'ai-approver@corpms.demo']);
        $this->approverEmployee = $this->employee('AI-P', 'Согласующий', 'Плана', $this->approver->id, $this->company->id);
        $this->assignRole($this->approverEmployee);

        $this->actingAs($this->author);
    }

    public function test_panel_draft_creates_plan_but_no_task(): void
    {
        $response = $this->postJson('/ai/message', [
            'question' => 'Создай задачу «Проверить смету» на завтра',
        ])->assertOk()->assertJsonPath('ok', true);

        $planId = (int) $response->json('action_plan_id');
        self::assertGreaterThan(0, $planId);
        self::assertStringContainsString('/ai/actions/'.$planId, (string) $response->json('approval_url'));
        self::assertContains('task_draft', array_column($response->json('blocks'), 'type'));
        self::assertContains('actions', array_column($response->json('blocks'), 'type'));

        self::assertSame(0, Task::query()->count());
        self::assertSame(1, AiActionPlan::query()->count());
        self::assertSame(1, AiActionStep::query()->count());
        self::assertSame(AiActionPlanStatus::Draft, AiActionPlan::query()->sole()->status);
    }

    public function test_approved_step_creates_task_once_and_notifies_only_in_app(): void
    {
        $plans = app(AiActionPlanService::class);
        $created = $plans->createFromBlocks($this->authorEmployee, [[
            'type' => 'task_draft',
            'title' => 'Проверить смету',
            'assignee' => $this->authorEmployee->id,
            'deadline' => '2026-12-01',
            'priority' => 'high',
        ]], 'Создай задачу');
        self::assertNotNull($created);

        /** @var AiActionPlan $plan */
        $plan = $created['plan'];
        /** @var AiActionStep $step */
        $step = $created['steps'][0];

        self::assertSame(AiActionPlanStatus::Draft, $plan->status);
        self::assertSame(AiActionStepStatus::Draft, $step->status);
        self::assertSame(0, Task::query()->count());

        self::assertTrue($plans->submit($plan, $this->author)['ok']);
        self::assertSame(AiActionPlanStatus::Pending, $plan->fresh()->status);

        $selfApprove = $plans->approve($plan, $this->author);
        self::assertFalse($selfApprove['ok']);
        self::assertSame('approver_must_differ', $selfApprove['reason']);
        self::assertSame(0, AiActionApproval::query()->count());

        self::assertTrue($plans->approve($plan, $this->approver, 'Проверено')['ok']);
        self::assertSame(AiActionPlanStatus::Approved, $plan->fresh()->status);
        self::assertSame(1, AiActionApproval::query()->count());
        self::assertSame(0, Task::query()->count(), 'одобрение само по себе не создаёт задачу');

        $executor = app(AiActionExecutor::class);
        $first = $executor->execute($step->fresh());
        self::assertTrue($first['ok'], (string) ($first['reason'] ?? ''));
        self::assertSame(1, Task::query()->count());
        self::assertSame(AiActionStepStatus::Succeeded, $step->fresh()->status);
        self::assertSame(AiActionPlanStatus::Completed, $plan->fresh()->status);

        $second = $executor->execute($step->fresh());
        self::assertFalse($second['ok']);
        self::assertTrue($second['noop']);
        self::assertSame(1, Task::query()->count());

        self::assertSame(2, AppNotification::query()->where('type', 'ai.action.succeeded')->count());
        self::assertSame(0, AppNotification::query()->whereIn('channel', ['telegram', 'email'])->count());
        self::assertSame(4, AuditLog::query()->whereIn('action', [
            'ai.action.plan_created', 'ai.action.submitted', 'ai.action.approved', 'ai.action.executed',
        ])->count());
    }

    public function test_tampered_arguments_block_execution(): void
    {
        $plans = app(AiActionPlanService::class);
        $created = $plans->createFromBlocks($this->authorEmployee, [[
            'type' => 'task_draft',
            'title' => 'Исходная задача',
            'assignee' => $this->authorEmployee->id,
        ]], 'Создай задачу');
        self::assertNotNull($created);

        /** @var AiActionPlan $plan */
        $plan = $created['plan'];
        /** @var AiActionStep $step */
        $step = $created['steps'][0];

        $plans->submit($plan, $this->author);
        $plans->approve($plan, $this->approver);

        $step->forceFill(['args' => array_merge((array) $step->args, ['title' => 'Подменённая задача'])])->save();

        $result = app(AiActionExecutor::class)->execute($step->fresh());

        self::assertFalse($result['ok']);
        self::assertSame('fingerprint_mismatch', $result['reason']);
        self::assertSame(0, Task::query()->count());
        self::assertTrue(AuditLog::query()->where('action', 'ai.action.noop')
            ->whereJsonContains('new_value->reason', 'fingerprint_mismatch')->exists());
    }

    public function test_reject_and_foreign_tenant_are_safe(): void
    {
        $plans = app(AiActionPlanService::class);
        $created = $plans->createFromBlocks($this->authorEmployee, [[
            'type' => 'task_draft',
            'title' => 'Задача на согласование',
            'assignee' => $this->authorEmployee->id,
        ]], 'Создай задачу');
        self::assertNotNull($created);

        /** @var AiActionPlan $plan */
        $plan = $created['plan'];

        $foreignCompany = Company::create(['name' => 'Other Co', 'code' => 'otherco', 'onboarding_completed_at' => now()]);
        $foreignUser = User::factory()->create(['email' => 'ai-foreign@corpms.demo']);
        $foreignEmployee = $this->employee('AI-F', 'Чужой', 'Сотрудник', $foreignUser->id, $foreignCompany->id);
        $this->assignRole($foreignEmployee);

        $this->actingAs($foreignUser)->get('/ai/actions/'.$plan->id)->assertForbidden();
        $this->actingAs($foreignUser)->post('/ai/actions/'.$plan->id.'/approve')->assertForbidden();

        $this->actingAs($this->approver);
        $plans->submit($plan, $this->author);
        self::assertTrue($plans->reject($plan, $this->approver, 'Не актуально')['ok']);
        self::assertSame(AiActionPlanStatus::Rejected, $plan->fresh()->status);
        self::assertSame(0, Task::query()->count());
        self::assertSame(1, AppNotification::query()->where('type', 'ai.action.rejected')->count());
    }

    protected function employee(string $number, string $first, string $last, int $userId, int $companyId): Employee
    {
        return Employee::create([
            'company_id' => $companyId,
            'user_id' => $userId,
            'employee_no' => $number,
            'first_name' => $first,
            'last_name' => $last,
            'status' => EmployeeStatus::Active,
        ]);
    }

    protected function assignRole(Employee $employee): void
    {
        EmployeeRole::create([
            'employee_id' => $employee->id,
            'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
        ]);
    }
}
