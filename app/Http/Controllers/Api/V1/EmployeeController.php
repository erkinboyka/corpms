<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domains\Integrations\Services\ApiTokenService;
use App\Domains\Integrations\Services\IdempotencyService;
use App\Models\Employee;
use App\Support\TenantGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** P2-2: read-only справочник сотрудников для внешних интеграций. */
final class EmployeeController extends ApiController
{
    public function __construct(
        protected ApiTokenService $tokens,
        IdempotencyService $idempotency,
    ) {
        parent::__construct($tokens, $idempotency);
    }

    public function index(Request $request): JsonResponse
    {
        $token = $this->token($request);
        $employees = $this->tokens->scopeEmployees($token, 'employees.view', Employee::query())
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->paginate(30)
            ->withQueryString();

        return response()->json([
            'data' => $employees->map(fn (Employee $employee): array => $this->present($employee))->all(),
            'meta' => [
                'current_page' => $employees->currentPage(),
                'per_page' => $employees->perPage(),
                'total' => $employees->total(),
            ],
        ]);
    }

    public function show(Request $request, string $employee): JsonResponse
    {
        $token = $this->token($request);
        /** @var Employee $model */
        $model = $this->tokens->scopeEmployees($token, 'employees.view', Employee::query())
            ->whereKey((int) $employee)
            ->firstOrFail();

        TenantGuard::ensure($model, $this->me($request));

        return response()->json(['data' => $this->present($model)]);
    }

    /** @return array<string, mixed> без телефона/email: отдельного права employees.view_props нет у токена */
    private function present(Employee $employee): array
    {
        return [
            'id' => $employee->id,
            'employee_no' => $employee->employee_no,
            'first_name' => $employee->first_name,
            'last_name' => $employee->last_name,
            'department_id' => $employee->department_id,
            'status' => $employee->status->value,
        ];
    }
}
