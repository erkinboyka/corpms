<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Domains\Audit\Services\AuditService;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Tasks\Services\TaskReminderService;
use App\Domains\Tasks\Services\TaskService;
use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\Role;
use App\Models\Task;
use App\Models\TaskReminder;
use App\Models\User;
use App\Shared\Enums\TaskReminderStatus;
use App\Shared\Enums\TaskStatus;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class TaskReminderTest extends TestCase
{
    use RefreshDatabase;

    protected TaskReminderService $service;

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
        $this->me = $this->makeEmployee($this->company, 'RMD-1', 'Админ', 'Напоминаний');
        $this->worker = $this->makeEmployee($this->company, 'RMD-2', 'Иван', 'Иванов');
        $this->attachRole($this->me, 'super_admin');

        $this->foreignCompany = Company::create(['name' => 'Other Co', 'code' => 'otherco']);
        $this->foreignEmployee = $this->makeEmployee($this->foreignCompany, 'RMD-X', 'Чужой', 'Сотрудник');

        Carbon::setTestNow(Carbon::parse('2026-11-30 09:00:00'));
        $this->tasks = app(TaskService::class);
        $this->service = new TaskReminderService(app(AuditService::class), app(NotificationService::class));
    }

    public function test_create_by_offset_and_explicit_time_is_idempotent(): void
    {
        $task = $this->task('2026-12-01 10:00:00');

        $offset = $this->service->create($this->me, $task, [
            'employee_id' => $this->worker->id,
            'offset_minutes' => 60,
        ]);
        $this->assertSame('2026-12-01 09:00:00', $offset->remind_at->toDateTimeString());
        $this->assertSame(TaskReminderStatus::Pending, $offset->status);
        $this->assertSame(sha1(implode('|', [
            (int) $this->company->id, (int) $task->id, (int) $this->worker->id, '2026-12-01 09:00:00',
        ])), $offset->notification_key);

        $explicit = $this->service->create($this->me, $task, [
            'employee_id' => $this->me->id,
            'remind_at' => '2026-12-01 08:00:00',
        ]);
        $this->assertSame('2026-12-01 08:00:00', $explicit->remind_at->toDateTimeString());

        $replay = $this->service->create($this->me, $task, [
            'employee_id' => $this->worker->id,
            'offset_minutes' => 60,
        ]);
        $this->assertSame((int) $offset->id, (int) $replay->id);
        $this->assertSame(2, TaskReminder::query()->where('task_id', $task->id)->count());
        $this->assertSame(2, (int) AuditLog::query()
            ->where('action', 'task.reminder_created')->count());
    }

    public function test_cancel_marks_reminder_and_writes_audit(): void
    {
        $task = $this->task('2026-12-01 10:00:00');
        $reminder = $this->service->create($this->me, $task, [
            'employee_id' => $this->worker->id,
            'offset_minutes' => 60,
        ]);

        $this->service->cancel($reminder, $this->me);

        $this->assertSame(TaskReminderStatus::Cancelled, $reminder->fresh()->status);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'task.reminder_cancelled',
            'object_id' => $reminder->id,
            'company_id' => $this->company->id,
        ]);
    }

    public function test_send_due_app_only_and_idempotent(): void
    {
        $task = $this->task('2026-12-01 10:00:00');
        $first = $this->service->create($this->me, $task, [
            'employee_id' => $this->worker->id,
            'offset_minutes' => 60, // 09:00
        ]);
        $second = $this->service->create($this->me, $task, [
            'employee_id' => $this->me->id,
            'remind_at' => '2026-12-01 09:15:00',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-01 09:30:00'));
        $result = $this->service->sendDue();

        $this->assertSame(['sent' => 2, 'skipped' => 0], $result);
        $this->assertSame(TaskReminderStatus::Sent, $first->fresh()->status);
        $this->assertSame(TaskReminderStatus::Sent, $second->fresh()->status);
        $this->assertNotNull($first->fresh()->sent_at);
        $this->assertSame(2, (int) AppNotification::query()->where('type', 'task.reminder')->count());
        $this->assertSame(['app'], AppNotification::query()->pluck('channel')->unique()->values()->all());
        $this->assertSame(2, (int) AuditLog::query()
            ->where('action', 'task.reminder_sent')->count());

        $again = $this->service->sendDue();
        $this->assertSame(0, $again['sent']);
        $this->assertSame(2, (int) AppNotification::query()->where('type', 'task.reminder')->count());
    }

    public function test_completed_task_reminder_is_skipped(): void
    {
        $task = $this->task('2026-12-01 10:00:00');
        $this->tasks->changeStatus($this->me, $task->fresh(), TaskStatus::Completed);

        $reminder = $this->service->create($this->me, $task->fresh(), [
            'employee_id' => $this->worker->id,
            'remind_at' => '2026-12-01 09:00:00',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-01 09:30:00'));
        $result = $this->service->sendDue();

        $this->assertSame(['sent' => 0, 'skipped' => 1], $result);
        $this->assertSame(TaskReminderStatus::Pending, $reminder->fresh()->status);
        $this->assertSame(0, AppNotification::query()->count());
    }

    public function test_foreign_tenant_is_denied(): void
    {
        $foreignTask = Task::create([
            'company_id' => $this->foreignCompany->id,
            'title' => 'Чужая задача',
            'number' => 'TSK-2026-000097',
            'author_id' => $this->foreignEmployee->id,
            'deadline' => '2026-12-01 10:00:00',
            'status' => 'new',
        ]);
        $ownTask = $this->task('2026-12-01 10:00:00');

        try {
            $this->service->create($this->me, $foreignTask, [
                'employee_id' => $this->me->id,
                'offset_minutes' => 60,
            ]);
            $this->fail('Чужая задача обязана быть недоступна');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        try {
            $this->service->create($this->me, $ownTask, [
                'employee_id' => $this->foreignEmployee->id,
                'offset_minutes' => 60,
            ]);
            $this->fail('Исполнитель другой компании обязан быть недоступен');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertSame(0, TaskReminder::query()->count());
    }

    public function test_requires_deadline_for_offset(): void
    {
        $task = $this->tasks->create($this->me, ['title' => 'Без срока']);

        $this->expectException(ValidationException::class);
        $this->service->create($this->me, $task, [
            'employee_id' => $this->worker->id,
            'offset_minutes' => 60,
        ]);
    }

    protected function task(string $deadline): Task
    {
        return $this->tasks->create($this->me, [
            'title' => 'Напомнить о проверке',
            'deadline' => $deadline,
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
