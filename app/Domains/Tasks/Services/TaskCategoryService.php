<?php

declare(strict_types=1);

namespace App\Domains\Tasks\Services;

use App\Domains\Audit\Services\AuditService;
use App\Models\Employee;
use App\Models\TaskCategory;
use App\Support\TenantGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Категории задач: справочник компании, доступный только внутриtenant-а.
 * Все изменения пишутся в аудит; удаление category_id у задач — через FK nullOnDelete.
 */
final class TaskCategoryService
{
    public function __construct(protected AuditService $audit) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(Employee $me, array $data): TaskCategory
    {
        TenantGuard::ensureCompany((int) $me->company_id, $me);

        $validated = Validator::make($data, [
            'name' => ['required', 'string', 'max:120'],
            'color' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'description' => ['nullable', 'string', 'max:255'],
        ])->validate();

        $name = trim((string) $validated['name']);
        if ($name === '') {
            throw ValidationException::withMessages(['name' => __('Укажите название категории.')]);
        }

        $companyId = (int) $me->company_id;
        if ($this->nameTaken($companyId, $name)) {
            throw ValidationException::withMessages(['name' => __('Категория с таким названием уже существует.')]);
        }

        return DB::transaction(function () use ($me, $companyId, $name, $validated): TaskCategory {
            // Повторная проверка под блокировкой: конкуренция по уникальному ключу.
            TaskCategory::query()->where('company_id', $companyId)->lockForUpdate()->get();

            $category = TaskCategory::query()->create([
                'company_id' => $companyId,
                'name' => $name,
                'color' => $this->blankToNull($validated['color'] ?? null),
                'description' => $this->blankToNull($validated['description'] ?? null),
                'created_by' => $me->user_id,
            ]);

            $this->audit->log(
                $me->user()->first(),
                'task_category.created',
                'task_category',
                (int) $category->id,
                null,
                $category->only(['name', 'color', 'description']),
                null,
                $companyId,
            );

            return $category;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(TaskCategory $category, Employee $me, array $data): TaskCategory
    {
        TenantGuard::ensure($category, $me);

        $validated = Validator::make($data, [
            'name' => ['required', 'string', 'max:120'],
            'color' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'description' => ['nullable', 'string', 'max:255'],
        ])->validate();

        $name = trim((string) $validated['name']);
        if ($name === '') {
            throw ValidationException::withMessages(['name' => __('Укажите название категории.')]);
        }

        $companyId = (int) $category->company_id;
        if ($this->nameTaken($companyId, $name, (int) $category->id)) {
            throw ValidationException::withMessages(['name' => __('Категория с таким названием уже существует.')]);
        }

        return DB::transaction(function () use ($category, $me, $companyId, $name, $validated): TaskCategory {
            $old = $category->only(['name', 'color', 'description']);
            $category->update([
                'name' => $name,
                'color' => $this->blankToNull($validated['color'] ?? null),
                'description' => $this->blankToNull($validated['description'] ?? null),
            ]);

            $this->audit->log(
                $me->user()->first(),
                'task_category.updated',
                'task_category',
                (int) $category->id,
                $old,
                $category->only(['name', 'color', 'description']),
                null,
                $companyId,
            );

            return $category;
        });
    }

    public function delete(TaskCategory $category, Employee $me): void
    {
        TenantGuard::ensure($category, $me);

        DB::transaction(function () use ($category, $me): void {
            $companyId = (int) $category->company_id;
            $old = $category->only(['name', 'color', 'description']);
            $category->delete();

            $this->audit->log(
                $me->user()->first(),
                'task_category.deleted',
                'task_category',
                (int) $category->id,
                $old,
                null,
                null,
                $companyId,
            );
        });
    }

    private function nameTaken(int $companyId, string $name, ?int $ignoreId = null): bool
    {
        $query = TaskCategory::query()
            ->where('company_id', $companyId)
            ->where('name', $name);

        if ($ignoreId !== null) {
            $query->where('id', '!=', $ignoreId);
        }

        return $query->exists();
    }

    private function blankToNull(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (string) $value;
    }
}
