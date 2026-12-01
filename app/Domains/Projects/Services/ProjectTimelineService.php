<?php

declare(strict_types=1);

namespace App\Domains\Projects\Services;

use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Models\Task;
use App\Shared\Enums\TaskStatus;
use Illuminate\Support\Carbon;

/**
 * PRJ-01: детерминированный timeline проекта без внешнего JS.
 *
 * Диапазон строится по датам проекта, вехам, созданию и срокам задач.
 * Задача без срока показывается однодневной точкой от даты создания и
 * отдельно считается в undated_tasks; даты не выдумываются.
 */
class ProjectTimelineService
{
    /**
     * @return array{
     *     range_start:Carbon,
     *     range_end:Carbon,
     *     days:int,
     *     tasks:list<array<string, mixed>>,
     *     milestones:list<array<string, mixed>>,
     *     undated_tasks:int,
     *     undated_milestones:int
     * }
     */
    public function forProject(Project $project): array
    {
        $tasks = Task::query()
            ->where('company_id', $project->company_id)
            ->where('project_id', $project->id)
            ->orderByRaw('COALESCE(deadline, created_at) ASC')
            ->orderBy('id')
            ->limit(250)
            ->get();

        $milestones = ProjectMilestone::query()
            ->where('company_id', $project->company_id)
            ->where('project_id', $project->id)
            ->orderBy('due_date')
            ->orderBy('id')
            ->get();

        $dates = collect()
            ->push($project->start_date)
            ->push($project->due_date)
            ->merge($milestones->pluck('due_date'))
            ->merge($tasks->pluck('created_at'))
            ->merge($tasks->pluck('deadline'))
            ->filter(static fn (mixed $date): bool => $date !== null)
            ->map(static fn (mixed $date): Carbon => $date->copy()->startOfDay());

        $rangeStart = $dates->min() ?? now()->startOfDay();
        $rangeEnd = $dates->max() ?? $rangeStart->copy()->addDays(30);

        if ($rangeEnd->lessThanOrEqualTo($rangeStart)) {
            $rangeEnd = $rangeStart->copy()->addDays(30);
        }

        $days = max(1, (int) $rangeStart->diffInDays($rangeEnd) + 1);

        $taskRows = [];
        $undatedTasks = 0;

        foreach ($tasks as $task) {
            $created = $task->created_at?->copy()->startOfDay();
            $deadline = $task->deadline?->copy()->startOfDay();

            if ($deadline === null) {
                $undatedTasks++;
            }

            $taskStart = $created ?? $deadline ?? $rangeStart;
            $taskEnd = $deadline ?? $taskStart;

            if ($taskEnd->lessThan($taskStart)) {
                [$taskStart, $taskEnd] = [$taskEnd, $taskStart];
            }

            $position = $this->position($taskStart, $taskEnd, $rangeStart, $days);
            $isFinished = in_array($task->status, [TaskStatus::Completed, TaskStatus::Cancelled], true);
            $overdue = $task->deadline !== null
                && $task->deadline->isPast()
                && $task->status !== TaskStatus::Completed
                && $task->status !== TaskStatus::Cancelled;

            $taskRows[] = [
                'id' => (int) $task->id,
                'title' => $task->title,
                'status' => $task->status->value,
                'start_date' => $taskStart,
                'end_date' => $task->deadline?->copy()->startOfDay(),
                'has_deadline' => $task->deadline !== null,
                'completed' => $isFinished,
                'overdue' => $overdue,
                'left_percent' => $position['left_percent'],
                'width_percent' => $position['width_percent'],
            ];
        }

        $milestoneRows = [];
        $undatedMilestones = 0;

        foreach ($milestones as $milestone) {
            if ($milestone->due_date === null) {
                $undatedMilestones++;

                continue;
            }

            $date = $milestone->due_date->copy()->startOfDay();
            $position = $this->position($date, $date, $rangeStart, $days);

            $milestoneRows[] = [
                'id' => (int) $milestone->id,
                'title' => $milestone->title,
                'date' => $date,
                'completed' => $milestone->isCompleted(),
                'overdue' => $milestone->isOverdue(),
                'left_percent' => $position['left_percent'],
                'width_percent' => $position['width_percent'],
            ];
        }

        return [
            'range_start' => $rangeStart,
            'range_end' => $rangeEnd,
            'days' => $days,
            'tasks' => $taskRows,
            'milestones' => $milestoneRows,
            'undated_tasks' => $undatedTasks,
            'undated_milestones' => $undatedMilestones,
        ];
    }

    /**
     * @return array{left_percent:float, width_percent:float}
     */
    private function position(Carbon $start, Carbon $end, Carbon $rangeStart, int $days): array
    {
        $leftDays = (int) $rangeStart->diffInDays($start->copy()->startOfDay(), false);
        $leftDays = max(0, min($days - 1, $leftDays));

        $duration = max(1, (int) $start->copy()->startOfDay()->diffInDays($end->copy()->startOfDay(), false) + 1);
        $duration = min($days - $leftDays, $duration);

        return [
            'left_percent' => round($leftDays / $days * 100, 4),
            'width_percent' => round(max(1, $duration) / $days * 100, 4),
        ];
    }
}
