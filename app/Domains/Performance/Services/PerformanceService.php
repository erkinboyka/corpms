<?php

declare(strict_types=1);

namespace App\Domains\Performance\Services;

use App\Models\PerformanceGoal;
use App\Models\PerformanceReview;
use App\Models\User;
use App\Support\PermissionService;
use Illuminate\Auth\Access\AuthorizationException;

class PerformanceService
{
    public function __construct(protected PermissionService $permissions) {}

    protected function ensure(User $user): void
    {
        if ($this->permissions->check($user, 'employees.manage') === false) {
            throw new AuthorizationException(__('Нет права'));
        }
    }

    public function createGoal(User $user, array $data): PerformanceGoal
    {
        $this->ensure($user);
        $me = $user->employee;
        \assert($me !== null);

        return PerformanceGoal::create([
            'company_id' => $me->company_id,
            'employee_id' => (int) $data['employee_id'],
            'title' => (string) $data['title'],
            'description' => $data['description'] ?? null,
            'target' => $data['target'] ?? null,
            'status' => $data['status'] ?? 'draft',
            'due_date' => $data['due_date'] ?? null,
            'created_by' => $user->id,
        ]);
    }

    public function createReview(User $user, array $data): PerformanceReview
    {
        $this->ensure($user);
        $me = $user->employee;
        \assert($me !== null);

        return PerformanceReview::create([
            'company_id' => $me->company_id,
            'employee_id' => (int) $data['employee_id'],
            'reviewer_id' => $data['reviewer_id'] ?? $me->id,
            'period' => (string) $data['period'],
            'rating' => $data['rating'] ?? null,
            'comments' => $data['comments'] ?? null,
            'status' => $data['status'] ?? 'draft',
            'created_by' => $user->id,
        ]);
    }
}
