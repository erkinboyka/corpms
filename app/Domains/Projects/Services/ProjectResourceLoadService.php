<?php

declare(strict_types=1);

namespace App\Domains\Projects\Services;

use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\TaskAssignment;
use App\Shared\Enums\ProjectStatus;
use App\Shared\Enums\TaskStatus;

/**
 * PRJ-01: ресурсная загрузка участников проекта.
 *
 * Allocation проекта — план, а не факт. Итоговая загрузка складывается из
 * allocation во всех открытых проектах компании и открытых задачах проекта.
 * Перегрузка — только сигнал для планирования, без изменения payroll.
 */
class ProjectResourceLoadService
{
    /**
     * @return list<array{
     *     employee_id:int,
     *     name:string,
     *     role:string,
     *     allocation:int,
     *     other_allocation:int,
     *     total_allocation:int,
     *     open_tasks:int,
     *     overdue_tasks:int,
     *     overloaded:bool
     * }>
     */
    public function forProject(Project $project): array
    {
        $members = ProjectMember::query()
            ->where('company_id', $project->company_id)
            ->where('project_id', $project->id)
            ->with('employee')
            ->orderBy('id')
            ->get();

        if ($members->isEmpty()) {
            return [];
        }

        $employeeIds = $members->pluck('employee_id')->map(static fn (mixed $id): int => (int) $id)->all();

        $otherAllocations = ProjectMember::query()
            ->where('company_id', $project->company_id)
            ->whereIn('employee_id', $employeeIds)
            ->where('project_id', '!=', $project->id)
            ->whereHas('project', static function ($query) use ($project): void {
                $query->where('company_id', $project->company_id)
                    ->whereNotIn('status', [ProjectStatus::Completed->value, ProjectStatus::Cancelled->value]);
            })
            ->selectRaw('employee_id, SUM(allocation_percent) as total')
            ->groupBy('employee_id')
            ->pluck('total', 'employee_id');

        $openTasks = TaskAssignment::query()
            ->whereNotNull('employee_id')
            ->whereIn('employee_id', $employeeIds)
            ->whereHas('task', static function ($query) use ($project): void {
                $query->where('company_id', $project->company_id)
                    ->where('project_id', $project->id)
                    ->whereNotIn('status', [TaskStatus::Completed->value, TaskStatus::Cancelled->value]);
            })
            ->selectRaw('employee_id, COUNT(*) as total')
            ->groupBy('employee_id')
            ->pluck('total', 'employee_id');

        $overdueTasks = TaskAssignment::query()
            ->whereNotNull('employee_id')
            ->whereIn('employee_id', $employeeIds)
            ->whereHas('task', static function ($query) use ($project): void {
                $query->where('company_id', $project->company_id)
                    ->where('project_id', $project->id)
                    ->whereNotIn('status', [TaskStatus::Completed->value, TaskStatus::Cancelled->value])
                    ->whereNotNull('deadline')
                    ->where('deadline', '<', now());
            })
            ->selectRaw('employee_id, COUNT(*) as total')
            ->groupBy('employee_id')
            ->pluck('total', 'employee_id');

        return $members->map(function (ProjectMember $member) use ($otherAllocations, $openTasks, $overdueTasks): array {
            $employeeId = (int) $member->employee_id;
            $allocation = max(0, min(100, (int) $member->allocation_percent));
            $other = (int) ($otherAllocations[$employeeId] ?? 0);
            $total = $allocation + $other;
            $employee = $member->employee;

            return [
                'employee_id' => $employeeId,
                'name' => $employee === null
                    ? '—'
                    : trim($employee->last_name.' '.$employee->first_name),
                'role' => $member->role->value,
                'allocation' => $allocation,
                'other_allocation' => $other,
                'total_allocation' => $total,
                'open_tasks' => (int) ($openTasks[$employeeId] ?? 0),
                'overdue_tasks' => (int) ($overdueTasks[$employeeId] ?? 0),
                'overloaded' => $total > 100,
            ];
        })->values()->all();
    }
}
