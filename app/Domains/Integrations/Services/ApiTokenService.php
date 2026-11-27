<?php

declare(strict_types=1);

namespace App\Domains\Integrations\Services;

use App\Domains\Audit\Services\AuditService;
use App\Models\ApiToken;
use App\Models\Employee;
use App\Models\User;
use App\Shared\Permissions\PermissionMatrix;
use App\Support\PermissionService;
use App\Support\TenantGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * P2-2: выпуск, проверка и отзыв bearer-токенов публичного API.
 *
 * Возможности токена — не произвольные строки: это slug'ы из PermissionMatrix,
 * доступные выпустившему сотруднику, вместе с его effective scope.
 */
final class ApiTokenService
{
    /** @var list<string> */
    public const ABILITIES = [
        'employees.view',
        'payroll.view',
        'integrations.manage',
        'crm.view',
        'crm.manage',
        'crm.deals.manage',
        'crm.pipeline.manage',
        'sales.view',
        'sales.manage',
        'support.view',
        'support.manage',
        'automation.manage',
        'marketing.view',
        'marketing.manage',
    ];

    public function __construct(
        protected PermissionService $permissions,
        protected AuditService $audit,
    ) {}

    /**
     * @param  list<string>  $abilities
     * @return array{0: ApiToken, 1: string}  модель и plain-токен (показывается один раз)
     */
    public function issue(User $actor, Employee $me, array $abilities, string $name, ?int $ttlDays = null): array
    {
        TenantGuard::ensureCompany($me->company_id === null ? null : (int) $me->company_id, $me);

        $validated = Validator::make(
            ['name' => $name, 'abilities' => $abilities],
            [
                'name' => ['required', 'string', 'max:120'],
                'abilities' => ['required', 'array', 'min:1', 'max:'.count(self::ABILITIES)],
                'abilities.*' => ['required', 'string'],
            ],
        )->validate();

        $abilities = array_values(array_unique($abilities));
        $unknown = array_diff($abilities, self::ABILITIES);
        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'abilities' => __('Неподдерживаемые возможности API: :list', ['list' => implode(', ', $unknown)]),
            ]);
        }

        $scopes = [];
        foreach ($abilities as $ability) {
            if (! PermissionMatrix::exists($ability)) {
                throw ValidationException::withMessages(['abilities' => __('Неизвестное право :slug', ['slug' => $ability])]);
            }
            $scope = $this->permissions->can($actor, $ability);
            if ($scope === false) {
                throw new HttpResponseException(response()->json([
                    'error' => [
                        'code' => 'forbidden',
                        'message' => __('Недостаточно прав для выдачи токена: :slug', ['slug' => $ability]),
                    ],
                ], 403));
            }
            $scopes[$ability] = $scope->value;
        }

        $maxDays = max(1, (int) config('integrations.api_token.ttl_days', 365));
        $days = $ttlDays === null ? $maxDays : min(max(1, $ttlDays), $maxDays);
        $plain = 'api_'.bin2hex(random_bytes(24));
        $expires = now()->addDays($days);

        $token = ApiToken::query()->create([
            'company_id' => (int) $me->company_id,
            'user_id' => $actor->id,
            'employee_id' => $me->id,
            'name' => $validated['name'],
            'token_prefix' => mb_substr($plain, 0, 15),
            'token_hash' => ApiToken::hash($plain),
            'abilities' => $scopes,
            'expires_at' => $expires,
        ]);

        $this->audit->log($actor, 'api_token.created', 'api_token', $token->id, null, [
            'name' => $token->name,
            'token_prefix' => $token->token_prefix,
            'abilities' => array_keys($scopes),
            'expires_at' => $expires->toIso8601String(),
        ], null, (int) $me->company_id);

        return [$token, $plain];
    }

    public function resolve(string $plain): ?ApiToken
    {
        if (! str_starts_with($plain, 'api_')) {
            return null;
        }

        $token = ApiToken::query()
            ->where('token_hash', ApiToken::hash($plain))
            ->with(['employee', 'creator'])
            ->first();

        if ($token === null || ! $token->isUsable()) {
            return null;
        }

        $token->forceFill(['last_used_at' => now()])->save();

        return $token;
    }

    public function has(ApiToken $token, string $ability): bool
    {
        return array_key_exists($ability, $token->abilities ?? []);
    }

    public function scope(ApiToken $token, string $ability): ?\App\Shared\Enums\PermissionScope
    {
        $scope = $token->abilities[$ability] ?? null;

        return is_string($scope) ? \App\Shared\Enums\PermissionScope::tryFrom($scope) : null;
    }

    /** @return array<string, mixed> безопасное представление для ответа API */
    public function present(ApiToken $token): array
    {
        return [
            'id' => $token->id,
            'name' => $token->name,
            'token_prefix' => $token->token_prefix,
            'abilities' => array_keys($token->abilities ?? []),
            'expires_at' => $token->expires_at?->toIso8601String(),
            'last_used_at' => $token->last_used_at?->toIso8601String(),
            'revoked_at' => $token->revoked_at?->toIso8601String(),
        ];
    }

    /**
     * Скоуп сотрудников по abilities и scope токена, всегда в пределах его компании.
     */
    public function scopeEmployees(ApiToken $token, string $ability, Builder $query): Builder
    {
        $scope = $this->scope($token, $ability);
        $employee = $token->employee;
        if ($scope === null || $employee === null || $employee->company_id === null) {
            return $query->whereRaw('1 = 0');
        }

        $query->where('company_id', $token->company_id);

        return match ($scope) {
            \App\Shared\Enums\PermissionScope::Company => $query,
            \App\Shared\Enums\PermissionScope::Department => $employee->department_id !== null
                ? $query->where('department_id', $employee->department_id)
                : $query->whereKey($employee->id),
            \App\Shared\Enums\PermissionScope::Own => $query->whereKey($employee->id),
        };
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, ApiToken> */
    public function forCompany(int $companyId): \Illuminate\Database\Eloquent\Collection
    {
        return ApiToken::query()
            ->where('company_id', $companyId)
            ->orderByDesc('id')
            ->get();
    }

    public function revoke(User $actor, ApiToken $token): void
    {
        if ($token->revoked_at !== null) {
            return;
        }

        $companyId = (int) $token->company_id;
        $token->forceFill(['revoked_at' => now()])->save();

        $this->audit->log($actor, 'api_token.revoked', 'api_token', $token->id, null, [
            'token_prefix' => $token->token_prefix,
        ], null, $companyId);
    }
}
