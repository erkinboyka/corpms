<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domains\Tasks\Services\TaskChecklistService;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Models\TaskChecklistItem;
use App\Support\PermissionService;
use App\Support\TenantGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Чек-лист задачи: тонкий HTTP-слой. Изменение доступно автору, исполнителю
 * или holder'у tasks.manage — даже при GENERAL tasks.view на маршруте.
 */
class TaskChecklistController extends Controller
{
    public function __construct(
        protected TaskChecklistService $checklist,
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
            $this->checklist->add($me, $task, $request->only(['title', 'sort_order']));
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        }

        return back()->with('status', __('Шаг добавлен'));
    }

    public function toggle(Request $request, TaskChecklistItem $item): RedirectResponse
    {
        $me = $this->me($request);
        $task = $this->taskOf($item);
        TenantGuard::ensure($task, $me);

        if ($denied = $this->denyMutation($request, $task)) {
            return $denied;
        }

        $this->checklist->toggle($item, $me, $request->boolean('is_done'));

        return back()->with('status', __('Шаг обновлён'));
    }

    public function destroy(Request $request, TaskChecklistItem $item): RedirectResponse
    {
        $me = $this->me($request);
        $task = $this->taskOf($item);
        TenantGuard::ensure($task, $me);

        if ($denied = $this->denyMutation($request, $task)) {
            return $denied;
        }

        $this->checklist->remove($item, $me);

        return back()->with('status', __('Шаг удалён'));
    }

    private function me(Request $request): Employee
    {
        $me = $request->user()->employee;
        \assert($me !== null);

        return $me;
    }

    private function taskOf(TaskChecklistItem $item): Task
    {
        $task = $item->task;
        if (! $task instanceof Task) {
            throw new NotFoundHttpException(__('Шаг не найден'));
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
