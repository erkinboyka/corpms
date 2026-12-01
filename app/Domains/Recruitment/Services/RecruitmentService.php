<?php

declare(strict_types=1);

namespace App\Domains\Recruitment\Services;

use App\Models\Employee;
use App\Models\RecruitmentCandidate;
use App\Models\RecruitmentInterview;
use App\Models\RecruitmentVacancy;
use App\Models\User;
use App\Support\PermissionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use LogicException;

class RecruitmentService
{
    public function __construct(protected PermissionService $permissions) {}

    public function createVacancy(User $user, array $data): RecruitmentVacancy
    {
        $me = $user->employee;
        \assert($me !== null);
        if ($this->permissions->check($user, 'employees.manage') === false) {
            throw new AuthorizationException(__('Нет права'));
        }

        return RecruitmentVacancy::create([
            'company_id' => $me->company_id,
            'title' => (string) ($data['title'] ?? ''),
            'department_id' => $data['department_id'] ?? null,
            'description' => $data['description'] ?? null,
            'status' => $data['status'] ?? 'draft',
            'created_by' => $user->id,
        ]);
    }

    public function createCandidate(User $user, array $data): RecruitmentCandidate
    {
        $me = $user->employee;
        \assert($me !== null);
        if ($this->permissions->check($user, 'employees.manage') === false) {
            throw new AuthorizationException(__('Нет права'));
        }

        return RecruitmentCandidate::create([
            'company_id' => $me->company_id,
            'vacancy_id' => $data['vacancy_id'] ?? null,
            'first_name' => (string) ($data['first_name'] ?? ''),
            'last_name' => (string) ($data['last_name'] ?? ''),
            'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null,
            'status' => $data['status'] ?? 'new',
            'created_by' => $user->id,
        ]);
    }

    public function scheduleInterview(User $user, RecruitmentCandidate $candidate, array $data): RecruitmentInterview
    {
        $me = $user->employee;
        \assert($me !== null);
        if ((int) $candidate->company_id !== (int) $me->company_id) {
            throw new LogicException(__('Кандидат другой компании'));
        }
        if ($this->permissions->check($user, 'employees.manage') === false) {
            throw new AuthorizationException(__('Нет права'));
        }

        return RecruitmentInterview::create([
            'company_id' => $me->company_id,
            'candidate_id' => $candidate->id,
            'scheduled_at' => $data['scheduled_at'] ?? null,
            'interviewer_id' => $data['interviewer_id'] ?? null,
            'notes' => $data['notes'] ?? null,
            'result' => $data['result'] ?? 'pending',
        ]);
    }

    public function hire(User $user, RecruitmentCandidate $candidate): Employee
    {
        $me = $user->employee;
        \assert($me !== null);
        if ((int) $candidate->company_id !== (int) $me->company_id) {
            throw new LogicException(__('Кандидат другой компании'));
        }
        if ($this->permissions->check($user, 'employees.manage') === false) {
            throw new AuthorizationException(__('Нет права'));
        }

        return DB::transaction(function () use ($candidate) {
            $employee = Employee::create([
                'company_id' => $candidate->company_id,
                'employee_no' => 'REC-'.$candidate->id,
                'first_name' => $candidate->first_name,
                'last_name' => $candidate->last_name,
                'status' => 'active',
            ]);
            $candidate->update(['status' => 'hired', 'employee_id' => $employee->id]);

            return $employee;
        });
    }
}
