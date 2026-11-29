<?php

declare(strict_types=1);

namespace App\Domains\Tasks\Services;

use App\Domains\Audit\Services\AuditService;
use App\Models\Employee;
use App\Models\Task;
use App\Models\TaskChecklistItem;
use App\Support\TenantGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Чек-лист задачи: порядок детерминирован, все операции под блокировкой задачи
 * и с аудитом. Родительская задача всегда проходит TenantGuard.
 */
final class TaskChecklistService
{
    public function __construct(protected AuditService $audit) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function add(Employee $me, Task $task, array $data): TaskChecklistItem
    {
        TenantGuard::ensure($task, $me);

        $validated = Validator::make($data, [
            'title' => ['required', 'string', 'max:200'],
            'sort_order' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ])->validate();

        $title = trim((string) $validated['title']);
        if ($title === '') {
            throw ValidationException::withMessages(['title' => __('Укажите название шага.')]);
        }

        $explicitOrder = $validated['sort_order'] ?? null;

        return DB::transaction(function () use ($me, $task, $title, $explicitOrder): TaskChecklistItem {
            // Сериализуем расчёт порядка по задаче: два параллельных add не получат один номер.
            Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();

            if ($explicitOrder !== null) {
                $order = (int) $explicitOrder;
                // Сдвигаем хвост вниз от конца, чтобы не нарушить unique(task_id, sort_order).
                TaskChecklistItem::query()
                    ->where('task_id', $task->id)
                    ->where('sort_order', '>=', $order)
                    ->orderByDesc('sort_order')
                    ->get()
                    ->each(function (TaskChecklistItem $item): void {
                        $item->update(['sort_order' => (int) $item->sort_order + 1]);
                    });
            } else {
                $order = (int) TaskChecklistItem::query()->where('task_id', $task->id)->max('sort_order') + 1;
            }

            $item = TaskChecklistItem::query()->create([
                'company_id' => (int) $task->company_id,
                'task_id' => (int) $task->id,
                'title' => $title,
                'sort_order' => $order,
                'is_done' => false,
                'created_by' => $me->user_id,
            ]);

            $this->audit->log(
                $me->user()->first(),
                'task.checklist_added',
                'task',
                (int) $task->id,
                null,
                ['item_id' => (int) $item->id, 'title' => $item->title, 'sort_order' => $order],
                null,
                (int) $task->company_id,
            );

            return $item;
        });
    }

    public function toggle(TaskChecklistItem $item, Employee $me, bool $done): TaskChecklistItem
    {
        $task = $this->taskOf($item);
        TenantGuard::ensure($task, $me);

        return DB::transaction(function () use ($item, $task, $me, $done): TaskChecklistItem {
            $old = [
                'is_done' => (bool) $item->is_done,
                'completed_at' => $item->completed_at?->toDateTimeString(),
            ];

            $item->update([
                'is_done' => $done,
                'completed_at' => $done ? now() : null,
                'completed_by' => $done ? (int) $me->id : null,
            ]);

            $this->audit->log(
                $me->user()->first(),
                'task.checklist_toggled',
                'task',
                (int) $task->id,
                $old,
                [
                    'item_id' => (int) $item->id,
                    'is_done' => $done,
                    'completed_at' => $item->completed_at?->toDateTimeString(),
                ],
                null,
                (int) $task->company_id,
            );

            return $item;
        });
    }

    public function remove(TaskChecklistItem $item, Employee $me): void
    {
        $task = $this->taskOf($item);
        TenantGuard::ensure($task, $me);

        DB::transaction(function () use ($item, $task, $me): void {
            $old = ['item_id' => (int) $item->id, 'title' => $item->title];
            $item->delete();

            $this->audit->log(
                $me->user()->first(),
                'task.checklist_removed',
                'task',
                (int) $task->id,
                $old,
                null,
                null,
                (int) $task->company_id,
            );
        });
    }

    /** Чужой/soft-deleted родитель не должен проходить tenant-проверку через null. */
    private function taskOf(TaskChecklistItem $item): Task
    {
        $task = $item->task;
        if (! $task instanceof Task) {
            throw new NotFoundHttpException(__('Задача шага не найдена'));
        }

        return $task;
    }
}
