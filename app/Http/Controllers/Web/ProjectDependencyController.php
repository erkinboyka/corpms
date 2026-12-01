<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domains\Audit\Services\AuditService;
use App\Domains\Projects\Services\ProjectDependencyService;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskDependency;
use App\Support\TenantGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use LogicException;

/**
 * PRJ-01: зависимости задач проекта. Мутации проверяют тенанта и проект,
 * циклы и дубли отклоняет сервис; все изменения пишутся в аудит.
 */
class ProjectDependencyController extends Controller
{
    public function __construct(
        protected ProjectDependencyService $dependencies,
        protected AuditService $audit,
    ) {}

    public function store(Request $request, Project $project): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        TenantGuard::ensure($project, $me);

        $validated = $request->validate([
            'task_id' => ['required', 'integer'],
            'depends_on_task_id' => ['required', 'integer', 'different:task_id'],
        ], [], [
            'task_id' => __('задача'),
            'depends_on_task_id' => __('предшествующая задача'),
        ]);

        TenantGuard::ensureReference('tasks', (int) $validated['task_id'], $me);
        TenantGuard::ensureReference('tasks', (int) $validated['depends_on_task_id'], $me);

        $task = Task::query()
            ->where('company_id', $me->company_id)
            ->findOrFail((int) $validated['task_id']);
        $dependsOn = Task::query()
            ->where('company_id', $me->company_id)
            ->findOrFail((int) $validated['depends_on_task_id']);

        try {
            $dependency = $this->dependencies->add($project, $task, $dependsOn);
        } catch (LogicException $exception) {
            return back()
                ->withErrors(['depends_on_task_id' => $exception->getMessage()])
                ->withInput();
        }

        $this->audit->log($request->user(), 'project.dependency_added', 'project', $project->id, null, [
            'dependency_id' => $dependency->id,
            'task_id' => $dependency->task_id,
            'depends_on_task_id' => $dependency->depends_on_task_id,
        ]);

        return back()->with('status', __('Зависимость задач добавлена'));
    }

    public function destroy(Request $request, Project $project, TaskDependency $dependency): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        TenantGuard::ensure($project, $me);
        TenantGuard::ensureRelated($dependency, $me, ['task']);

        try {
            $this->dependencies->remove($project, $dependency);
        } catch (LogicException) {
            abort(404);
        }

        $this->audit->log($request->user(), 'project.dependency_removed', 'project', $project->id, [
            'dependency_id' => $dependency->id,
            'task_id' => $dependency->task_id,
            'depends_on_task_id' => $dependency->depends_on_task_id,
        ], null);

        return back()->with('status', __('Зависимость задач удалена'));
    }
}
