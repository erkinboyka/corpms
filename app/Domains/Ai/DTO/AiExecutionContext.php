<?php

declare(strict_types=1);

namespace App\Domains\Ai\DTO;

use App\Models\Employee;
use Illuminate\Support\Str;

/**
 * Доверенный контекст одного AI-вызова.
 *
 * Он строится на backend из авторизованного сотрудника и не гидратируется из
 * prompt, query string или аргументов инструмента. Snapshot здесь служит для
 * трассировки; актуальные права всё равно проверяются Policy Engine перед
 * каждым вызовом и повторно в фоновой задаче.
 */
final readonly class AiExecutionContext
{
    /**
     * @param  array<string, string>  $permissionSnapshot
     */
    private function __construct(
        public int $userId,
        public int $employeeId,
        public int $companyId,
        public ?int $departmentId,
        public string $locale,
        public string $requestId,
        public string $policyVersion,
        public string $dataClassificationCeiling,
        public string $page,
        public ?string $objectType,
        public ?int $objectId,
        public array $permissionSnapshot,
    ) {}

    /** Создать контекст только из серверной модели текущего сотрудника. */
    public static function forEmployee(Employee $employee, string $page = 'assistant', string $dataClassificationCeiling = 'internal'): self
    {
        if ($employee->user_id === null || $employee->company_id === null) {
            throw new \InvalidArgumentException('AI context requires an employee with user and company.');
        }

        return new self(
            userId: (int) $employee->user_id,
            employeeId: (int) $employee->id,
            companyId: (int) $employee->company_id,
            departmentId: $employee->department_id !== null ? (int) $employee->department_id : null,
            locale: (string) ($employee->user?->locale ?: app()->getLocale()),
            requestId: (string) Str::uuid(),
            policyVersion: 'ai-policy-v1',
            dataClassificationCeiling: self::dataClassification($dataClassificationCeiling),
            page: self::page($page),
            objectType: null,
            objectId: null,
            permissionSnapshot: [],
        );
    }

    /**
     * Контекст страницы формирует контроллер/серверный adapter после проверки
     * маршрута. Идентификаторы модели не могут быть «подсказаны» самой LLM.
     */
    public function forObject(string $page, ?string $objectType, ?int $objectId): self
    {
        if (($objectType === null) !== ($objectId === null) || ($objectId !== null && $objectId <= 0)) {
            throw new \InvalidArgumentException('AI page object context is invalid.');
        }

        return new self(
            $this->userId,
            $this->employeeId,
            $this->companyId,
            $this->departmentId,
            $this->locale,
            $this->requestId,
            $this->policyVersion,
            $this->dataClassificationCeiling,
            self::page($page),
            $objectType !== null ? self::objectType($objectType) : null,
            $objectId,
            $this->permissionSnapshot,
        );
    }

    /** @param array<string, string> $permissions */
    public function withPermissionSnapshot(array $permissions): self
    {
        return new self(
            $this->userId,
            $this->employeeId,
            $this->companyId,
            $this->departmentId,
            $this->locale,
            $this->requestId,
            $this->policyVersion,
            $this->dataClassificationCeiling,
            $this->page,
            $this->objectType,
            $this->objectId,
            $permissions,
        );
    }

    public function matches(Employee $employee): bool
    {
        return $employee->user_id !== null
            && $employee->company_id !== null
            && (int) $employee->user_id === $this->userId
            && (int) $employee->id === $this->employeeId
            && (int) $employee->company_id === $this->companyId;
    }

    private static function page(string $value): string
    {
        $value = trim($value);

        if ($value === '' || mb_strlen($value) > 80 || preg_match('/^[a-z0-9._-]+$/', $value) !== 1) {
            throw new \InvalidArgumentException('AI page context is invalid.');
        }

        return $value;
    }

    private static function objectType(string $value): string
    {
        $value = trim($value);

        if ($value === '' || mb_strlen($value) > 80 || preg_match('/^[a-z0-9._-]+$/', $value) !== 1) {
            throw new \InvalidArgumentException('AI object type is invalid.');
        }

        return $value;
    }

    private static function dataClassification(string $value): string
    {
        if (! in_array($value, ['public', 'internal', 'confidential', 'restricted'], true)) {
            throw new \InvalidArgumentException('AI data classification ceiling is invalid.');
        }

        return $value;
    }
}
