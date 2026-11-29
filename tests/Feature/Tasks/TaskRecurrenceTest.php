<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Domains\Audit\Services\AuditService;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Tasks\Services\TaskRecurrenceService;
use App\Domains\Tasks\Services\TaskService;
use App\Models\AppNotification;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\Role;
use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\TaskCategory;
use App\Models\TaskRecurrence;
use App\Models\TaskRecurrenceInstance;
use App\Models\TaskResult;
use App\Models\User;
use App\Shared\Enums\TaskRecurrenceFrequency;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class TaskRecurrenceTest extends TestCase
{
    use RefreshDatabase;

    protected TaskRecurrenceService $service;

    protected TaskService $tasks;

    protected Company $company;

    protected Employee $me;

    protected Employee $worker;

    protected Company $foreignCompany;

    protected Employee $foreignEmployee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);
        $this->company = Company::create(['name' => 'Task Co', 'code' => 'taskco']);
        $this->me = $this->makeEmployee($this->company, 'REC-1', 'Админ', 'Повторений');
        $this->worker = $this->makeEmployee($this->company, 'REC-2', 'Иван', 'Иванов');
        $this->attachRole($this->me, 'super_admin');

        $this->foreignCompany = Company::create(['name' => 'Other Co', 'code' => 'otherco']);
        $this->foreignEmployee = $this->makeEmployee($this->foreignCompany, 'REC-X', 'Чужой', 'Сотрудник');

        Carbon::setTestNow(Carbon::parse('2026-11-30 09:00:00'));
        $this->tasks = app(TaskService::class);
        $this->service = new TaskRecurrenceService(
            app(AuditService::class),
            $this->tasks,
            app(NotificationService::class),
        );
    }

    public function test_enable_and_generate_creates_one_task_without_copying_results(): void
    {
        $category = TaskCategory::query()->create([
            'company_id' => $this->company->id,
            'name' => 'Регламент',
            'created_by' => $this->me->user_id,
        ]);
        $template = $this->template($category);
        TaskAttachment::query()->create([
            'task_id' => $template->id,
            'employee_id' => $this->me->id,
            'file_path' => 'tasks/'.$template->id.'/old.txt',
            'original_name' => 'old.txt',
            'size' => 10,
        ]);
        TaskResult::query()->create([
            'task_id' => $template->id,
            'submitted_by' => $this->worker->id,
            'summary' => 'Старый результат',
        ]);

        $recurrence = $this->service->enable($this->me, $template, [
            'frequency' => 'daily',
            'interval' => 1,
            'next_due_at' => '2026-11-30 10:00:00',
            'end_at' => '2026-11-30 12:00:00',
        ]);

        $this->assertSame('daily', $recurrence->frequency->value);
        $this->assertSame(1, (int) $recurrence->interval);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'task.recurrence_enabled',
            'object_id' => $recurrence->id,
            'company_id' => $this->company->id,
        ]);

        Carbon::setTestNow(Carbon::parse('2026-11-30 10:30:00'));
        $result = $this->service->generateDue();

        $this->assertSame(['created' => 1, 'skipped' => 0], $result);
        $this->assertSame(2, Task::query()->count());

        $generated = Task::query()->where('id', '!=', $template->id)->orderByDesc('id')->firstOrFail();
        $this->assertSame('Еженедельный обход', $generated->title);
        $this->assertSame('2026-11-30 10:00:00', $generated->deadline->toDateTimeString());
        $this->assertSame((int) $template->department_id, (int) $generated->department_id);
        $this->assertSame((int) $category->id, (int) $generated->category_id);
        $this->assertSame((int) $this->me->id, (int) $generated->author_id);
        $this->assertSame(0, $generated->attachments()->count());
        $this->assertSame(0, $generated->results()->count());
        $this->assertSame(0, $generated->statusHistory()->where('comment', 'like', '%Отправлена%')->count());

        $key = $recurrence->id.'-20261130100000';
        $this->assertDatabaseHas('task_recurrence_instances', [
            'company_id' => $this->company->id,
            'recurrence_id' => $recurrence->id,
            'task_id' => $generated->id,
            'occurrence_key' => $key,
        ]);
        $this->assertSame('2026-12-01 10:00:00', $recurrence->fresh()->next_due_at->toDateTimeString());
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'task.recurrence_generated',
            'object_id' => $recurrence->id,
            'company_id' => $this->company->id,
        ]);

        $this->assertSame(1, (int) AppNotification::query()->where('type', 'task.recurrence_generated')->count());
        $this->assertSame(['app'], AppNotification::query()->pluck('channel')->unique()->values()->all());
    }

    public function test_replay_and_end_at_stop_generation_and_disable_audits(): void
    {
        $template = $this->template(null);
        $recurrence = $this->service->enable($this->me, $template, [
            'frequency' => 'daily',
            'interval' => 1,
            'next_due_at' => '2026-11-30 10:00:00',
            'end_at' => '2026-11-30 12:00:00',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-11-30 10:30:00'));
        $first = $this->service->generateDue();
        $this->assertSame(1, $first['created']);

        // Имитируем повторный запуск того же occurrence: дубля нет.
        $recurrence->fresh()->update(['next_due_at' => '2026-11-30 10:00:00']);
        $replay = $this->service->generateDue();
        $this->assertSame(['created' => 0, 'skipped' => 1], $replay);
        $this->assertSame(2, Task::query()->count());
        $this->assertSame(1, TaskRecurrenceInstance::query()->count());

        // Следующее событие позже end_at — генерация останавливается.
        $recurrence->fresh()->update(['next_due_at' => '2026-12-01 10:00:00']);
        Carbon::setTestNow(Carbon::parse('2026-12-02 10:00:00'));
        $afterEnd = $this->service->generateDue();
        $this->assertSame(['created' => 0, 'skipped' => 1], $afterEnd);
        $this->assertSame(2, Task::query()->count());

        $this->service->disable($this->me, $template);
        $this->assertDatabaseMissing('task_recurrences', ['id' => $recurrence->id]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'task.recurrence_disabled',
            'object_id' => $recurrence->id,
            'company_id' => $this->company->id,
        ]);
    }

    public function test_foreign_tenant_is_denied(): void
    {
        $foreignTask = Task::create([
            'company_id' => $this->foreignCompany->id,
            'title' => 'Чужая задача',
            'number' => 'TSK-2026-000096',
            'author_id' => $this->foreignEmployee->id,
            'status' => 'new',
        ]);

        try {
            $this->service->enable($this->me, $foreignTask, [
                'frequency' => 'daily',
                'next_due_at' => '2026-11-30 10:00:00',
            ]);
            $this->fail('Чужая задача обязана быть недоступна');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertSame(0, TaskRecurrence::query()->count());
    }

    public function test_frequency_advances_daily_weekly_and_monthly_without_overflow(): void
    {
        $date = CarbonImmutable::parse('2026-01-31 10:00:00');

        $this->assertSame('2026-02-01 10:00:00', TaskRecurrenceFrequency::Daily->nextAfter($date, 1)->toDateTimeString());
        $this->assertSame('2026-02-07 10:00:00', TaskRecurrenceFrequency::Weekly->nextAfter($date, 1)->toDateTimeString());
        $this->assertSame('2026-02-28 10:00:00', TaskRecurrenceFrequency::Monthly->nextAfter($date, 1)->toDateTimeString());
    }

    protected function template(?TaskCategory $category): Task
    {
        return $this->tasks->create($this->me, [
            'title' => 'Еженедельный обход',
            'description' => 'Проверить узлы и сервисы',
            'deadline' => '2026-11-30 10:00:00',
            'category_id' => $category?->id,
            'assignees' => [['employee_id' => $this->worker->id]],
        ]);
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
