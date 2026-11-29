<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domains\Tasks\Services\TaskReminderService;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Models\TaskReminder;
use App\Support\PermissionService;
use App\Support\TenantGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Напоминания о задаче: тот же объектный гейт, что и для чек-листа.
 */
class TaskReminderController extends Controller
{
    public function __construct(
        protected TaskReminderService $reminders,
        protected PermissionService $permissions,
    ) {}

    public function store(Request $request, Task $task): RedirectResponse
    {
        $me = $this->me($request);
        TenantGuard::ensure($task, $me);

        if ($denied = $this->denyMutation($request, $task)) {
            return $denied;
        }

        try {
            $this->reminders->create($me, $task, $request->only(['employee_id', 'remind_at', 'offset_minutes']));
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        }

        return back()->with('status', __('Напоминание создано'));
    }

    public function destroy(Request $request, TaskReminder $reminder): RedirectResponse
    {
        $me = $this->me($request);
        $task = $this->taskOf($reminder);
        TenantGuard::ensure($task, $me);

        if ($denied = $this->denyMutation($request, $task)) {
            return $denied;
        }

        $this->reminders->cancel($reminder, $me);

        return back()->with('status', __('Напоминание отменено'));
    }

    private function me(Request $request): Employee
    {
        $me = $request->user()->employee;
        \assert($me !== null);

        return $me;
    }

    private function taskOf(TaskReminder $reminder): Task
    {
        $task = $reminder->task;
        if (! $task instanceof Task) {
            throw new NotFoundHttpException(__('Напоминание не найдено'));
        }

        return $task;
    }

    private function denyMutation(Request $request, Task $task): ?RedirectResponse
    {
        $me = $this->me($request);
        $user = $request->user();

        $allowed = $this->permissions->check($user, 'tasks.manage')
            || (int) ($task->author_id ?? 0) === (int) $me->id
            || TaskAssignment::query()
                ->where('task_id', (int) $task->id)
                ->where('employee_id', (int) $me->id)
                ->exists();

        if (! $allowed) {
            return back()->withErrors(['task' => __('Нет прав изменять эту задачу')]);
        }

        return null;
    }
}
