<?php

declare(strict_types=1);

namespace App\Domains\Projects\Services;

use App\Models\Project;
use App\Models\Task;
use App\Models\TaskDependency;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * PRJ-01: зависимости задач внутри одного проекта.
 *
 * Направление ребра: task_id зависит от depends_on_task_id.
 * Сервис проверяет компанию, проект, самоссылку, дубли и циклы.
 */
class ProjectDependencyService
{
    public function add(Project $project, Task $task, Task $dependsOn): TaskDependency
    {
        if ((int) $task->id === (int) $dependsOn->id) {
            throw new LogicException(__('Задача не может зависеть от самой себя'));
        }

        return DB::transaction(function () use ($project, $task, $dependsOn): TaskDependency {
            $locked = Task::query()
                ->whereKey([$task->id, $dependsOn->id])
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $task = $locked->get($task->id);
            $dependsOn = $locked->get($dependsOn->id);

            if ($task === null || $dependsOn === null) {
                throw new LogicException(__('Задача не найдена'));
            }

            $this->ensureProjectTask($project, $task);
            $this->ensureProjectTask($project, $dependsOn);

            $exists = TaskDependency::query()
                ->where('company_id', $project->company_id)
                ->where('task_id', $task->id)
                ->where('depends_on_task_id', $dependsOn->id)
                ->exists();

            if ($exists) {
                throw new LogicException(__('Такая зависимость уже существует'));
            }

            $this->ensureNoCycle((int) $project->company_id, (int) $task->id, (int) $dependsOn->id);

            return TaskDependency::query()->create([
                'company_id' => $project->company_id,
                'task_id' => $task->id,
                'depends_on_task_id' => $dependsOn->id,
                'dependency_type' => 'finish_to_start',
            ]);
        });
    }

    public function remove(Project $project, TaskDependency $dependency): void
    {
        if ((int) $dependency->company_id !== (int) $project->company_id) {
            throw new LogicException(__('Зависимость не относится к проекту'));
        }

        $taskIds = Task::query()
            ->where('company_id', $project->company_id)
            ->where('project_id', $project->id)
            ->whereKey([$dependency->task_id, $dependency->depends_on_task_id])
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        if (count($taskIds) !== 2) {
            throw new LogicException(__('Зависимость не относится к проекту'));
        }

        $dependency->delete();
    }

    /** @return Collection<int, TaskDependency> */
    public function forProject(Project $project, int $limit = 100): Collection
    {
        $scope = static function ($query) use ($project): void {
            $query->where('company_id', $project->company_id)
                ->where('project_id', $project->id);
        };

        return TaskDependency::query()
            ->where('company_id', $project->company_id)
            ->whereHas('task', $scope)
            ->whereHas('dependsOn', $scope)
            ->with(['task', 'dependsOn'])
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    private function ensureProjectTask(Project $project, Task $task): void
    {
        if ((int) $task->company_id !== (int) $project->company_id) {
            throw new LogicException(__('Задача принадлежит другой компании'));
        }

        if ((int) $task->project_id !== (int) $project->id) {
            throw new LogicException(__('Задача не относится к проекту'));
        }
    }

    /**
     * Проверка, что dependsOn не зависит транзитивно от task.
     * Иначе после вставки получился бы цикл.
     */
    private function ensureNoCycle(int $companyId, int $taskId, int $dependsOnId): void
    {
        $stack = [$dependsOnId];
        $seen = [];

        while ($stack !== []) {
            $current = (int) array_pop($stack);

            if ($current === $taskId) {
                throw new LogicException(__('Зависимость создаст цикл'));
            }

            if (isset($seen[$current])) {
                continue;
            }

            $seen[$current] = true;

            $next = TaskDependency::query()
                ->where('company_id', $companyId)
                ->where('task_id', $current)
                ->pluck('depends_on_task_id')
                ->all();

            foreach ($next as $id) {
                $stack[] = (int) $id;
            }
        }
    }
}
