<?php

declare(strict_types=1);

namespace App\Domains\Tasks\Services;

use App\Domains\Audit\Services\AuditService;
use App\Domains\Notifications\Services\NotificationService;
use App\Models\Employee;
use App\Models\Task;
use App\Models\TaskRecurrence;
use App\Models\TaskRecurrenceInstance;
use App\Shared\Enums\TaskRecurrenceFrequency;
use App\Support\Concurrency;
use App\Support\TenantGuard;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Повторяющиеся задачи: правило хранится отдельно, каждый запуск создаёт новую
 * задачу через TaskService и фиксирует occurrence_key для идемпотентности.
 */
final class TaskRecurrenceService
{
    public function __construct(
        protected AuditService $audit,
        protected TaskService $tasks,
        protected NotificationService $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function enable(Employee $me, Task $task, array $data): TaskRecurrence
    {
        TenantGuard::ensure($task, $me);

        $validated = Validator::make($data, [
            'frequency' => ['required', 'string', 'in:daily,weekly,monthly'],
            'interval' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:12'],
            'next_due_at' => ['required', 'date'],
            'end_at' => ['sometimes', 'nullable', 'date', 'after:next_due_at'],
        ])->validate();

        $frequency = TaskRecurrenceFrequency::from((string) $validated['frequency']);
        $nextDueAt = CarbonImmutable::parse((string) $validated['next_due_at']);
        $endAt = empty($validated['end_at']) ? null : CarbonImmutable::parse((string) $validated['end_at']);

        $companyId = (int) $task->company_id;

        return DB::transaction(function () use ($me, $task, $companyId, $frequency, $nextDueAt, $endAt, $validated): TaskRecurrence {
            $existing = TaskRecurrence::query()
                ->where('company_id', $companyId)
                ->where('task_id', (int) $task->id)
                ->first();
            $old = $existing?->only(['frequency', 'interval', 'next_due_at', 'end_at']);

            $recurrence = TaskRecurrence::query()->updateOrCreate(
                ['company_id' => $companyId, 'task_id' => (int) $task->id],
                [
                    'frequency' => $frequency,
                    'interval' => (int) ($validated['interval'] ?? 1),
                    'next_due_at' => $nextDueAt->toDateTimeString(),
                    'end_at' => $endAt?->toDateTimeString(),
                    'created_by' => $me->user_id,
                ],
            );

            $this->audit->log(
                $me->user()->first(),
                'task.recurrence_enabled',
                'task_recurrence',
                (int) $recurrence->id,
                $old,
                [
                    'task_id' => (int) $task->id,
                    'frequency' => $frequency->value,
                    'interval' => (int) ($validated['interval'] ?? 1),
                    'next_due_at' => $nextDueAt->toDateTimeString(),
                    'end_at' => $endAt?->toDateTimeString(),
                ],
                null,
                $companyId,
            );

            return $recurrence;
        });
    }

    public function disable(Employee $me, Task $task): void
    {
        TenantGuard::ensure($task, $me);

        $recurrence = TaskRecurrence::query()
            ->where('company_id', (int) $task->company_id)
            ->where('task_id', (int) $task->id)
            ->first();

        if ($recurrence === null) {
            return;
        }

        DB::transaction(function () use ($recurrence, $me, $task): void {
            $companyId = (int) $task->company_id;
            $old = $recurrence->only(['frequency', 'interval', 'next_due_at', 'end_at']);
            $recurrence->delete();

            $this->audit->log(
                $me->user()->first(),
                'task.recurrence_disabled',
                'task_recurrence',
                (int) $recurrence->id,
                $old,
                null,
                null,
                $companyId,
            );
        });
    }

    /**
     * @return array{created: int, skipped: int}
     */
    public function generateDue(?CarbonImmutable $now = null): array
    {
        $now = $now ?? CarbonImmutable::instance(now());
        $created = 0;
        $skipped = 0;

        $recurrences = TaskRecurrence::query()
            ->whereHas('task', static function ($query): void {
                // Шедуляр работает без пользователя: только строки, где company_id задачи
                // совпадает с company_id правила.
                $query->whereColumn('tasks.company_id', 'task_recurrences.company_id');
            })
            ->where('task_recurrences.next_due_at', '<=', $now->toDateTimeString())
            ->orderBy('task_recurrences.next_due_at')
            ->orderBy('task_recurrences.id')
            ->get();

        foreach ($recurrences as $recurrence) {
            try {
                $result = DB::transaction(function () use ($recurrence, $now): string {
                    $locked = TaskRecurrence::query()->lockForUpdate()->find($recurrence->id);
                    if ($locked === null) {
                        return 'skipped';
                    }

                    $due = CarbonImmutable::instance($locked->next_due_at);
                    if ($due->greaterThan($now)) {
                        return 'skipped';
                    }

                    $endAt = $locked->end_at !== null ? CarbonImmutable::instance($locked->end_at) : null;
                    if ($endAt !== null && $due->greaterThan($endAt)) {
                        return 'skipped';
                    }

                    $key = (int) $locked->id.'-'.$due->format('YmdHis');
                    $alreadyGenerated = TaskRecurrenceInstance::query()
                        ->where('company_id', (int) $locked->company_id)
                        ->where('recurrence_id', (int) $locked->id)
                        ->where('occurrence_key', $key)
                        ->exists();
                    if ($alreadyGenerated) {
                        return 'skipped';
                    }

                    $template = $locked->task;
                    if (! $template instanceof Task || (int) $template->company_id !== (int) $locked->company_id) {
                        return 'skipped';
                    }

                    $author = $template->author;
                    if (! $author instanceof Employee || (int) $author->company_id !== (int) $locked->company_id) {
                        return 'skipped';
                    }

                    // Наследуем только базу задачи и исполнителей. Вложения, результаты,
                    // статус, история и комментарии намеренно не копируются.
                    $employeeIds = $template->assignments()
                        ->whereNotNull('employee_id')
                        ->with('employee')
                        ->get()
                        ->filter(static function ($assignment) use ($locked): bool {
                            $employee = $assignment->employee;

                            return $employee instanceof Employee
                                && (int) $employee->company_id === (int) $locked->company_id;
                        })
                        ->pluck('employee_id')
                        ->unique()
                        ->values()
                        ->map(static fn ($id): array => ['employee_id' => (int) $id])
                        ->all();

                    $newTask = $this->tasks->create($author, [
                        'title' => $template->title,
                        'description' => $template->description,
                        'department_id' => $template->department_id,
                        // TaskService интегрирует category_id с TenantGuard::ensureReference.
                        'category_id' => $template->category_id,
                        'deadline' => $due->toDateTimeString(),
                        'assignees' => $employeeIds,
                    ]);

                    TaskRecurrenceInstance::query()->create([
                        'company_id' => (int) $locked->company_id,
                        'recurrence_id' => (int) $locked->id,
                        'task_id' => (int) $newTask->id,
                        'occurrence_key' => $key,
                        'generated_at' => $now->toDateTimeString(),
                    ]);

                    $nextDue = $locked->frequency->nextAfter($due, (int) $locked->interval);
                    $locked->update(['next_due_at' => $nextDue->toDateTimeString()]);

                    $this->audit->log(
                        null,
                        'task.recurrence_generated',
                        'task_recurrence',
                        (int) $locked->id,
                        ['next_due_at' => $due->toDateTimeString()],
                        [
                            'task_id' => (int) $newTask->id,
                            'number' => $newTask->number,
                            'occurrence_key' => $key,
                            'next_due_at' => $nextDue->toDateTimeString(),
                        ],
                        null,
                        (int) $locked->company_id,
                    );

                    $this->notifyAssignees($newTask, (int) $locked->company_id);

                    return 'created';
                });
            } catch (ValidationException|LogicException $exception) {
                // Одна сломанная регулярность не должна останавливать весь прогон.
                $result = 'skipped';
            } catch (QueryException $exception) {
                if (! Concurrency::isUniqueViolation($exception)) {
                    throw $exception;
                }
                $result = 'skipped';
            }

            if ($result === 'created') {
                $created++;
            } else {
                $skipped++;
            }
        }

        return ['created' => $created, 'skipped' => $skipped];
    }

    private function notifyAssignees(Task $task, int $companyId): void
    {
        foreach ($task->assignments()->with('employee')->get() as $assignment) {
            $employee = $assignment->employee;
            if (! $employee instanceof Employee || (int) $employee->company_id !== $companyId) {
                continue;
            }

            $this->notifications->notify(
                $employee,
                'task.recurrence_generated',
                __('Создана повторяющаяся задача'),
                __('Задача').' '.$task->number.' — '.$task->title,
                $task,
                NotificationService::CHANNEL_APP,
            );
        }
    }
}
