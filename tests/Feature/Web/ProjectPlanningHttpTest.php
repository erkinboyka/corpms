<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use App\Domains\Projects\Services\ProjectResourceLoadService;
use App\Domains\Projects\Services\ProjectService;
use App\Domains\Projects\Services\ProjectTimelineService;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\FinAccount;
use App\Models\FinTransaction;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\ProjectMilestone;
use App\Models\Role;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Models\TaskDependency;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * PRJ-01: зависимости задач, timeline, ресурсная загрузка и расходы проекта.
 */
class ProjectPlanningHttpTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected User $adminUser;

    protected Employee $adminEmployee;

    protected Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);

        $this->company = Company::create(['name' => 'Planning Co', 'code' => 'planningco']);
        $this->adminUser = User::factory()->create(['email' => 'planning-admin@corpms.demo']);
        $this->adminEmployee = $this->makeEmployee($this->company, 'PL-1', 'Пётр', 'Планов');
        EmployeeRole::create([
            'employee_id' => $this->adminEmployee->id,
            'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
        ]);
        $this->adminEmployee->update(['user_id' => $this->adminUser->id]);

        $this->project = Project::create([
            'company_id' => $this->company->id,
            'code' => 'PLN-1',
            'name' => 'Планирование релиза',
            'status' => 'active',
            'budget' => 50000,
            'start_date' => now()->subDays(2)->toDateString(),
            'due_date' => now()->addDays(20)->toDateString(),
            'manager_id' => $this->adminEmployee->id,
        ]);

        $this->actingAs($this->adminUser);
    }

    protected function makeEmployee(Company $company, string $no, string $first, string $last, ?string $roleSlug = null): Employee
    {
        $employee = Employee::create([
            'company_id' => $company->id,
            'user_id' => User::factory()->create()->id,
            'employee_no' => $no,
            'first_name' => $first,
            'last_name' => $last,
            'hired_at' => '2025-01-01',
            'status' => 'active',
        ]);

        if ($roleSlug !== null) {
            EmployeeRole::create([
                'employee_id' => $employee->id,
                'role_id' => Role::query()->where('slug', $roleSlug)->value('id'),
            ]);
        }

        return $employee;
    }

    protected function makeTask(
        string $title,
        ?Project $project = null,
        string $status = 'new',
        mixed $deadline = null,
    ): Task {
        return Task::create([
            'company_id' => $project?->company_id ?? $this->company->id,
            'project_id' => $project?->id ?? $this->project->id,
            'title' => $title,
            'number' => 'PLT-'.uniqid('', true),
            'status' => $status,
            'type' => 'task',
            'priority' => 'medium',
            'author_id' => $this->adminEmployee->id,
            'deadline' => $deadline,
        ]);
    }

    /** Зависимости: добавление, дубль, самоссылка, цикл и удаление. */
    public function test_dependencies_reject_cycles_and_duplicates(): void
    {
        $first = $this->makeTask('Собрать требования');
        $second = $this->makeTask('Согласовать макет');
        $third = $this->makeTask('Передать в разработку');

        $this->post('/projects/'.$this->project->id.'/dependencies', [
            'task_id' => $second->id,
            'depends_on_task_id' => $first->id,
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('task_dependencies', [
            'company_id' => $this->company->id,
            'task_id' => $second->id,
            'depends_on_task_id' => $first->id,
        ]);

        // дубль
        $this->post('/projects/'.$this->project->id.'/dependencies', [
            'task_id' => $second->id,
            'depends_on_task_id' => $first->id,
        ])->assertSessionHasErrors('depends_on_task_id');

        // самоссылка отсекается валидацией
        $this->post('/projects/'.$this->project->id.'/dependencies', [
            'task_id' => $third->id,
            'depends_on_task_id' => $third->id,
        ])->assertSessionHasErrors('depends_on_task_id');

        // first → second уже есть; second → third замкнёт цикл third → second → first?
        $this->post('/projects/'.$this->project->id.'/dependencies', [
            'task_id' => $third->id,
            'depends_on_task_id' => $second->id,
        ])->assertSessionHasNoErrors();

        $this->post('/projects/'.$this->project->id.'/dependencies', [
            'task_id' => $first->id,
            'depends_on_task_id' => $third->id,
        ])->assertSessionHasErrors('depends_on_task_id');

        $this->assertSame(2, TaskDependency::query()->count());

        $this->get('/projects/'.$this->project->id)
            ->assertOk()
            ->assertSee('Зависимости задач')
            ->assertSee('Собрать требования')
            ->assertSee('Согласовать макет');

        $dependency = TaskDependency::query()->where('task_id', $second->id)->firstOrFail();
        $this->delete('/projects/'.$this->project->id.'/dependencies/'.$dependency->id)
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('task_dependencies', ['id' => $dependency->id]);
    }

    /** Чужие задачи и чужие зависимости не проходят проверку тенанта. */
    public function test_dependencies_are_tenant_and_project_scoped(): void
    {
        $own = $this->makeTask('Своя задача');

        $otherProject = Project::create([
            'company_id' => $this->company->id,
            'code' => 'PLN-2',
            'name' => 'Другой проект',
            'status' => 'active',
            'budget' => 0,
        ]);
        $otherProjectTask = $this->makeTask('Задача другого проекта', $otherProject);

        // своя компания, но другой проект — ошибка формы
        $this->post('/projects/'.$this->project->id.'/dependencies', [
            'task_id' => $otherProjectTask->id,
            'depends_on_task_id' => $own->id,
        ])->assertSessionHasErrors('depends_on_task_id');

        $otherCompany = Company::create(['name' => 'Other Planning', 'code' => 'otherplanning']);
        $foreignTask = Task::create([
            'company_id' => $otherCompany->id,
            'title' => 'Чужая задача',
            'number' => 'FPL-1',
            'status' => 'new',
            'type' => 'task',
            'priority' => 'medium',
        ]);

        $this->post('/projects/'.$this->project->id.'/dependencies', [
            'task_id' => $foreignTask->id,
            'depends_on_task_id' => $own->id,
        ])->assertForbidden();

        // чужая зависимость по ID в своём проекте — 404
        $foreignDependency = TaskDependency::create([
            'company_id' => $otherCompany->id,
            'task_id' => $foreignTask->id,
            'depends_on_task_id' => $foreignTask->id,
            'dependency_type' => 'finish_to_start',
        ]);

        $this->delete('/projects/'.$this->project->id.'/dependencies/'.$foreignDependency->id)
            ->assertForbidden();

        // без projects.manage — 403
        $worker = $this->makeEmployee($this->company, 'PLW-1', 'Работник', 'Безправный', 'employee');
        $this->actingAs(User::findOrFail($worker->user_id))
            ->post('/projects/'.$this->project->id.'/dependencies', [
                'task_id' => $own->id,
                'depends_on_task_id' => $own->id,
            ])->assertForbidden();
    }

    /** Timeline: диапазон, позиции задач и вех, пустое состояние. */
    public function test_timeline_positions_tasks_and_milestones(): void
    {
        $this->makeTask('С дальним сроком', deadline: now()->addDays(10));
        $this->makeTask('Без срока');

        ProjectMilestone::create([
            'company_id' => $this->company->id,
            'project_id' => $this->project->id,
            'title' => 'Релиз',
            'due_date' => now()->addDays(15)->toDateString(),
        ]);

        $timeline = app(ProjectTimelineService::class)->forProject($this->project->fresh());

        $this->assertSame(2, count($timeline['tasks']));
        $this->assertSame(1, count($timeline['milestones']));
        $this->assertSame(1, $timeline['undated_tasks']);
        $this->assertSame(0, $timeline['undated_milestones']);
        $this->assertGreaterThanOrEqual(1, $timeline['days']);

        foreach ($timeline['tasks'] as $bar) {
            $this->assertGreaterThanOrEqual(0, $bar['left_percent']);
            $this->assertLessThanOrEqual(100, $bar['left_percent']);
            $this->assertGreaterThan(0, $bar['width_percent']);
            $this->assertLessThanOrEqual(100, $bar['width_percent']);
        }

        $this->get('/projects/'.$this->project->id)
            ->assertOk()
            ->assertSee('Планирование проекта')
            ->assertSee('С дальним сроком')
            ->assertSee('Релиз')
            ->assertSee('Без срока');

        $empty = Project::create([
            'company_id' => $this->company->id,
            'code' => 'PLN-EMPTY',
            'name' => 'Пустой проект',
            'status' => 'planned',
            'budget' => 0,
            'start_date' => now()->toDateString(),
            'due_date' => now()->addDays(5)->toDateString(),
        ]);

        $emptyTimeline = app(ProjectTimelineService::class)->forProject($empty);

        $this->assertSame([], $emptyTimeline['tasks']);
        $this->assertSame([], $emptyTimeline['milestones']);

        $this->get('/projects/'.$empty->id)->assertOk()->assertSee('Timeline пока пуст');
    }

    /** Ресурсная загрузка: сумма открытых проектов, перегрузка и просрочки. */
    public function test_resource_load_aggregates_open_projects(): void
    {
        $employee = $this->makeEmployee($this->company, 'PLR-1', 'Анна', 'Ресурсова');

        ProjectMember::create([
            'company_id' => $this->company->id,
            'project_id' => $this->project->id,
            'employee_id' => $employee->id,
            'role' => 'member',
            'allocation_percent' => 60,
        ]);

        $second = Project::create([
            'company_id' => $this->company->id,
            'code' => 'PLN-3',
            'name' => 'Второй открытый проект',
            'status' => 'active',
            'budget' => 0,
        ]);
        ProjectMember::create([
            'company_id' => $this->company->id,
            'project_id' => $second->id,
            'employee_id' => $employee->id,
            'role' => 'member',
            'allocation_percent' => 50,
        ]);

        $closed = Project::create([
            'company_id' => $this->company->id,
            'code' => 'PLN-4',
            'name' => 'Закрытый проект',
            'status' => 'completed',
            'budget' => 0,
        ]);
        ProjectMember::create([
            'company_id' => $this->company->id,
            'project_id' => $closed->id,
            'employee_id' => $employee->id,
            'role' => 'member',
            'allocation_percent' => 100,
        ]);

        $task = $this->makeTask('Просроченная задача', deadline: now()->subDay());
        TaskAssignment::create([
            'task_id' => $task->id,
            'assignee_type' => 'employee',
            'employee_id' => $employee->id,
            'role' => 'assignee',
            'assignment_status' => 'accepted',
        ]);

        $load = app(ProjectResourceLoadService::class)->forProject($this->project->fresh());

        $this->assertCount(1, $load);
        $this->assertSame(60, $load[0]['allocation']);
        $this->assertSame(50, $load[0]['other_allocation']);
        $this->assertSame(110, $load[0]['total_allocation']);
        $this->assertTrue($load[0]['overloaded']);
        $this->assertSame(1, $load[0]['open_tasks']);
        $this->assertSame(1, $load[0]['overdue_tasks']);

        $this->get('/projects/'.$this->project->id)
            ->assertOk()
            ->assertSee('Ресурсова')
            ->assertSee('с другими проектами');
    }

    /** Расходы: только расходные операции текущего проекта и компании. */
    public function test_expenses_are_project_and_company_scoped(): void
    {
        $account = FinAccount::create([
            'company_id' => $this->company->id,
            'name' => 'Расчётный счёт',
            'kind' => 'bank',
            'opening_balance' => 0,
            'is_active' => true,
        ]);

        FinTransaction::create([
            'company_id' => $this->company->id,
            'account_id' => $account->id,
            'project_id' => $this->project->id,
            'direction' => 'expense',
            'amount' => 12500,
            'occurred_at' => now()->toDateString(),
            'description' => 'Оплата дизайнеру',
        ]);

        FinTransaction::create([
            'company_id' => $this->company->id,
            'account_id' => $account->id,
            'project_id' => $this->project->id,
            'direction' => 'income',
            'amount' => 3000,
            'occurred_at' => now()->toDateString(),
            'description' => 'Возврат аванса',
        ]);

        $otherProject = Project::create([
            'company_id' => $this->company->id,
            'code' => 'PLN-5',
            'name' => 'Соседний проект',
            'status' => 'active',
            'budget' => 0,
        ]);
        FinTransaction::create([
            'company_id' => $this->company->id,
            'account_id' => $account->id,
            'project_id' => $otherProject->id,
            'direction' => 'expense',
            'amount' => 999,
            'occurred_at' => now()->toDateString(),
            'description' => 'Чужой расход',
        ]);

        $expenses = app(ProjectService::class)->expenses($this->project->fresh());

        $this->assertCount(1, $expenses);
        $this->assertSame('Оплата дизайнеру', $expenses->first()->description);

        $this->get('/projects/'.$this->project->id)
            ->assertOk()
            ->assertSee('Расходы проекта')
            ->assertSee('Оплата дизайнеру')
            ->assertDontSee('Возврат аванса')
            ->assertDontSee('Чужой расход');
    }
}
