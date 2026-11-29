<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domains\Tasks\Services\TaskRecurrenceService;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Support\PermissionService;
use App\Support\TenantGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Правило повторения задачи: включается/отключается тем же объектным гейтом.
 */
class TaskRecurrenceController extends Controller
{
    public function __construct(
        protected TaskRecurrenceService $recurrences,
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
            $this->recurrences->enable(
                $me,
                $task,
                $request->only(['frequency', 'interval', 'next_due_at', 'end_at']),
            );
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        }

        return back()->with('status', __('Повторение настроено'));
    }

    public function destroy(Request $request, Task $task): RedirectResponse
    {
        $me = $this->me($request);
        TenantGuard::ensure($task, $me);

        if ($denied = $this->denyMutation($request, $task)) {
            return $denied;
        }

        $this->recurrences->disable($me, $task);

        return back()->with('status', __('Повторение отключено'));
    }

    private function me(Request $request): Employee
    {
        $me = $request->user()->employee;
        \assert($me !== null);

        return $me;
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
