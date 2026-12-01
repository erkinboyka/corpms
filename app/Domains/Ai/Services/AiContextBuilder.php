<?php

declare(strict_types=1);

namespace App\Domains\Ai\Services;

use App\Domains\Ai\DTO\AiExecutionContext;
use App\Models\Employee;
use App\Shared\Permissions\PermissionMatrix;
use App\Support\PermissionService;

/** Builds trusted AI contexts from server-side identity and route state only. */
class AiContextBuilder
{
    public function __construct(protected PermissionService $permissions) {}

    public function build(
        Employee $employee,
        string $page = 'assistant',
        ?string $objectType = null,
        ?int $objectId = null,
        string $dataClassificationCeiling = 'internal',
    ): AiExecutionContext {
        $context = AiExecutionContext::forEmployee($employee, $page, $dataClassificationCeiling)
            ->withPermissionSnapshot($this->permissionSnapshot($employee));

        return $objectType === null && $objectId === null
            ? $context
            : $context->forObject($page, $objectType, $objectId);
    }

    /** @return array<string, string> */
    private function permissionSnapshot(Employee $employee): array
    {
        if ($employee->user === null) {
            return [];
        }

        $grants = [];
        foreach (array_keys(PermissionMatrix::all()) as $permission) {
            $scope = $this->permissions->can($employee->user, $permission);
            if ($scope !== false) {
                $grants[$permission] = $scope->value;
            }
        }

        ksort($grants);

        return $grants;
    }
}
