<?php

declare(strict_types=1);

namespace App\Domains\Tasks\Services;

use App\Domains\Audit\Services\AuditService;
use App\Domains\Notifications\Services\NotificationService;
use App\Models\Employee;
use App\Models\Task;
use App\Models\TaskReminder;
use App\Models\User;
use App\Shared\Enums\TaskReminderStatus;
use App\Shared\Enums\TaskStatus;
use App\Support\Concurrency;
use App\Support\TenantGuard;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Напоминания о задачах. Ключ уведомления детерминирован и уникален в компании,
 * поэтому повторный вызов create() идемпотентен. Шедуляр отправляет только
 * in-app уведомления — Telegram/email/webhooks здесь не используются.
 */
final class TaskReminderService
{
    public function __construct(
        protected AuditService $audit,
        protected NotificationService $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(Employee $me, Task $task, array $data): TaskReminder
    {
        TenantGuard::ensure($task, $me);

        $validated = Validator::make($data, [
            'employee_id' => ['required', 'integer', 'min:1'],
            'remind_at' => ['sometimes', 'nullable', 'date'],
            'offset_minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:43200'],
        ])->validate();

        $explicit = $validated['remind_at'] ?? null;
        $offset = $validated['offset_minutes'] ?? null;

        if ($explicit !== null && $offset !== null) {
            throw ValidationException::withMessages([
                'remind_at' => __('Укажите время или смещение, но не оба значения.'),
            ]);
        }

        if ($explicit !== null) {
            $remindAt = CarbonImmutable::parse((string) $explicit);
        } elseif ($offset !== null) {
            if ($task->deadline === null) {
                throw ValidationException::withMessages([
                    'offset_minutes' => __('У задачи не задан срок — укажите время напоминания.'),
                ]);
            }
            $remindAt = CarbonImmutable::instance($task->deadline)->subMinutes((int) $offset);
        } else {
            throw ValidationException::withMessages([
                'remind_at' => __('Укажите время или смещение напоминания.'),
            ]);
        }

        $recipient = Employee::query()->whereKey((int) $validated['employee_id'])->firstOrFail();
        TenantGuard::ensureEmployee($recipient, $me);

        $companyId = (int) $task->company_id;
        $key = sha1(implode('|', [
            $companyId,
            (int) $task->id,
            (int) $recipient->id,
            $remindAt->format('Y-m-d H:i:s'),
        ]));

        $existing = $this->findByKey($companyId, $key);
        if ($existing !== null) {
            return $existing; // идемпотентный реплей: не меняем запись и не пишем аудит
        }

        return DB::transaction(function () use ($me, $task, $recipient, $companyId, $key, $remindAt): TaskReminder {
            $existing = $this->findByKey($companyId, $key);
            if ($existing !== null) {
                return $existing;
            }

            try {
                $reminder = TaskReminder::query()->create([
                    'company_id' => $companyId,
                    'task_id' => (int) $task->id,
                    'employee_id' => (int) $recipient->id,
                    'remind_at' => $remindAt->toDateTimeString(),
                    'status' => TaskReminderStatus::Pending,
                    'notification_key' => $key,
                    'created_by' => $me->user_id,
                ]);
            } catch (QueryException $exception) {
                if (! Concurrency::isUniqueViolation($exception)) {
                    throw $exception;
                }

                return TaskReminder::query()
                    ->where('company_id', $companyId)
                    ->where('notification_key', $key)
                    ->firstOrFail();
            }

            $this->audit->log(
                $me->user()->first(),
                'task.reminder_created',
                'task_reminder',
                (int) $reminder->id,
                null,
                [
                    'task_id' => (int) $task->id,
                    'employee_id' => (int) $recipient->id,
                    'remind_at' => $remindAt->toDateTimeString(),
                ],
                null,
                $companyId,
            );

            return $reminder;
        });
    }

    public function cancel(TaskReminder $reminder, Employee $me): void
    {
        $task = $this->taskOf($reminder);
        TenantGuard::ensure($task, $me);

        if ($reminder->status === TaskReminderStatus::Cancelled) {
            return;
        }

        DB::transaction(function () use ($reminder, $task, $me): void {
            $from = $reminder->status;
            $reminder->update(['status' => TaskReminderStatus::Cancelled]);

            $this->audit->log(
                $me->user()->first(),
                'task.reminder_cancelled',
                'task_reminder',
                (int) $reminder->id,
                ['status' => $from->value],
                ['status' => TaskReminderStatus::Cancelled->value],
                null,
                (int) $task->company_id,
            );
        });
    }

    /** Массовая отмена по задаче — одна запись аудита на операцию, без пользователя. */
    public function cancelForTask(Task $task, ?User $actor = null): void
    {
        $affected = TaskReminder::query()
            ->where('company_id', (int) $task->company_id)
            ->where('task_id', (int) $task->id)
            ->where('status', TaskReminderStatus::Pending->value)
            ->update(['status' => TaskReminderStatus::Cancelled->value]);

        if ($affected > 0) {
            $this->audit->log(
                $actor,
                'task.reminder_cancelled',
                'task',
                (int) $task->id,
                ['status' => TaskReminderStatus::Pending->value],
                ['status' => TaskReminderStatus::Cancelled->value, 'count' => $affected],
                null,
                (int) $task->company_id,
            );
        }
    }

    /**
     * @return array{sent: int, skipped: int}
     */
    public function sendDue(?CarbonImmutable $now = null): array
    {
        $now = $now ?? CarbonImmutable::instance(now());
        $sent = 0;
        $skipped = 0;

        $due = TaskReminder::query()
            ->whereHas('task', static function ($query): void {
                // Административный запуск без пользователя: только согласованные tenant-строки.
                $query->whereColumn('tasks.company_id', 'task_reminders.company_id');
            })
            ->where('task_reminders.status', TaskReminderStatus::Pending->value)
            ->where('task_reminders.remind_at', '<=', $now->toDateTimeString())
            ->with(['task', 'employee'])
            ->orderBy('task_reminders.remind_at')
            ->orderBy('task_reminders.id')
            ->get();

        foreach ($due as $reminder) {
            $task = $reminder->task;
            if (! $task instanceof Task) {
                $skipped++;

                continue;
            }

            if (in_array($task->status, [TaskStatus::Completed, TaskStatus::Cancelled], true)) {
                $skipped++;

                continue;
            }

            $employee = $reminder->employee;
            if (! $employee instanceof Employee || (int) $employee->company_id !== (int) $task->company_id) {
                $skipped++;

                continue;
            }

            $delivered = DB::transaction(function () use ($reminder, $task, $employee, $now): bool {
                $locked = TaskReminder::query()->lockForUpdate()->find($reminder->id);
                if ($locked === null || $locked->status !== TaskReminderStatus::Pending) {
                    return false;
                }

                $notification = $this->notifications->notify(
                    $employee,
                    'task.reminder',
                    __('Напоминание о задаче'),
                    $this->body($task),
                    $task,
                    NotificationService::CHANNEL_APP,
                );

                $locked->update([
                    'status' => TaskReminderStatus::Sent,
                    'sent_at' => $now->toDateTimeString(),
                ]);

                $this->audit->log(
                    null,
                    'task.reminder_sent',
                    'task_reminder',
                    (int) $locked->id,
                    ['status' => TaskReminderStatus::Pending->value],
                    [
                        'status' => TaskReminderStatus::Sent->value,
                        'task_id' => (int) $task->id,
                        'notification_id' => $notification?->id,
                    ],
                    null,
                    (int) $task->company_id,
                );

                return true;
            });

            if ($delivered) {
                $sent++;
            } else {
                $skipped++;
            }
        }

        return ['sent' => $sent, 'skipped' => $skipped];
    }

    private function findByKey(int $companyId, string $key): ?TaskReminder
    {
        return TaskReminder::query()
            ->where('company_id', $companyId)
            ->where('notification_key', $key)
            ->first();
    }

    private function body(Task $task): string
    {
        $body = __('Задача').' '.$task->title;
        if ($task->deadline !== null) {
            $body .= "\n".__('Срок').': '.$task->deadline->format('d.m.Y H:i');
        }

        return $body;
    }

    private function taskOf(TaskReminder $reminder): Task
    {
        $task = $reminder->task;
        if (! $task instanceof Task) {
            throw new NotFoundHttpException(__('Задача напоминания не найдена'));
        }

        return $task;
    }
}
