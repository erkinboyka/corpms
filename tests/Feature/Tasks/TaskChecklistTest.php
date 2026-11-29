<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Domains\Audit\Services\AuditService;
use App\Domains\Tasks\Services\TaskChecklistService;
use App\Domains\Tasks\Services\TaskService;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\Role;
use App\Models\Task;
use App\Models\TaskChecklistItem;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class TaskChecklistTest extends TestCase
{
    use RefreshDatabase;

    protected TaskChecklistService $service;

    protected TaskService $tasks;

    protected Company $company;

    protected Employee $me;

    protected Company $foreignCompany;

    protected Employee $foreignEmployee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);
        $this->company = Company::create(['name' => 'Task Co', 'code' => 'taskco']);
        $this->me = $this->makeEmployee($this->company, 'CHK-1', 'Админ', 'Чеклиста');
        $this->attachRole($this->me, 'super_admin');

        $this->foreignCompany = Company::create(['name' => 'Other Co', 'code' => 'otherco']);
        $this->foreignEmployee = $this->makeEmployee($this->foreignCompany, 'CHK-X', 'Чужой', 'Сотрудник');

        Carbon::setTestNow(Carbon::parse('2026-11-30 09:00:00'));
        $this->tasks = app(TaskService::class);
        $this->service = new TaskChecklistService(app(AuditService::class));
    }

    public function test_add_items_with_deterministic_sort_order(): void
    {
        $task = $this->tasks->create($this->me, ['title' => 'Подготовить отчёт']);

        $first = $this->service->add($this->me, $task, ['title' => 'Собрать данные']);
        $second = $this->service->add($this->me, $task, ['title' => 'Проверить цифры']);

        $this->assertSame(1, (int) $first->sort_order);
        $this->assertSame(2, (int) $second->sort_order);
        $this->assertSame((int) $this->company->id, (int) $first->company_id);

        // Явный порядок сдвигает хвост, не ломая unique(task_id, sort_order).
        $urgent = $this->service->add($this->me, $task, ['title' => 'Срочно', 'sort_order' => 1]);
        $this->assertSame(1, (int) $urgent->sort_order);
        $this->assertSame(2, (int) $first->fresh()->sort_order);
        $this->assertSame(3, (int) $second->fresh()->sort_order);

        $next = $this->service->add($this->me, $task, ['title' => 'Отправить']);
        $this->assertSame(4, (int) $next->sort_order);

        $this->assertSame(4, TaskChecklistItem::query()->where('task_id', $task->id)->count());
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'task.checklist_added',
            'object_id' => $task->id,
            'company_id' => $this->company->id,
        ]);
    }

    public function test_toggle_sets_completed_at_and_completed_by_and_remove_audits(): void
    {
        $task = $this->tasks->create($this->me, ['title' => 'Настроить сервер']);
        $item = $this->service->add($this->me, $task, ['title' => 'Установить пакеты']);

        $done = $this->service->toggle($item, $this->me, true);

        $this->assertTrue((bool) $done->is_done);
        $this->assertNotNull($done->completed_at);
        $this->assertSame('2026-11-30 09:00:00', $done->completed_at->toDateTimeString());
        $this->assertSame((int) $this->me->id, (int) $done->completed_by);

        $undone = $this->service->toggle($done, $this->me, false);
        $this->assertFalse((bool) $undone->is_done);
        $this->assertNull($undone->completed_at);
        $this->assertNull($undone->completed_by);

        $this->service->remove($undone, $this->me);
        $this->assertDatabaseMissing('task_checklist_items', ['id' => $item->id]);

        foreach (['task.checklist_added', 'task.checklist_toggled', 'task.checklist_removed'] as $action) {
            $this->assertDatabaseHas('audit_logs', [
                'action' => $action,
                'object_id' => $task->id,
                'company_id' => $this->company->id,
            ]);
        }
    }

    public function test_foreign_task_is_denied(): void
    {
        $foreignTask = Task::create([
            'company_id' => $this->foreignCompany->id,
            'title' => 'Чужая задача',
            'number' => 'TSK-2026-000099',
            'author_id' => $this->foreignEmployee->id,
            'status' => 'new',
        ]);

        try {
            $this->service->add($this->me, $foreignTask, ['title' => 'Подмена']);
            $this->fail('Чужая задача обязана быть недоступна');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertSame(0, TaskChecklistItem::query()->where('task_id', $foreignTask->id)->count());
    }

    public function test_foreign_item_parent_is_denied(): void
    {
        $foreignTask = Task::create([
            'company_id' => $this->foreignCompany->id,
            'title' => 'Чужая задача',
            'number' => 'TSK-2026-000098',
            'author_id' => $this->foreignEmployee->id,
            'status' => 'new',
        ]);
        $item = TaskChecklistItem::query()->create([
            'company_id' => $this->foreignCompany->id,
            'task_id' => $foreignTask->id,
            'title' => 'Чужой шаг',
            'sort_order' => 1,
        ]);

        try {
            $this->service->toggle($item, $this->me, true);
            $this->fail('Чужой шаг обязаны быть недоступен');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertFalse((bool) $item->fresh()->is_done);
    }

    protected function makeEmployee(Company $company, string $no, string $first, string $last): Employee
    {
        return Employee::create([
            'company_id' => $company->id,
            'user_id' => User::factory()->create()->id,
            'employee_no' => $no,
            'first_name' => $first,
            'last_name' => $last,
            'status' => 'active',
        ]);
    }

    protected function attachRole(Employee $employee, string $slug): void
    {
        EmployeeRole::create([
            'employee_id' => $employee->id,
            'role_id' => Role::query()->where('slug', $slug)->value('id'),
        ]);
    }
}
