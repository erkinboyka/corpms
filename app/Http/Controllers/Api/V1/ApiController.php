<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domains\Integrations\Services\ApiTokenService;
use App\Domains\Integrations\Services\IdempotencyService;
use App\Http\Controllers\Controller;
use App\Models\ApiToken;
use App\Models\Employee;
use App\Models\User;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Базовый контроллер публичного API: общая JSON-оболочка и идемпотентность
 * всех мутирующих операций. Бизнес-логика вынесена в доменные сервисы.
 */
class ApiController extends Controller
{
    public function __construct(
        protected ApiTokenService $tokens,
        protected IdempotencyService $idempotency,
    ) {}

    public function tokens(Request $request): JsonResponse
    {
        $me = $this->me($request);

        return response()->json([
            'data' => $this->tokens->forCompany((int) $me->company_id)->map(
                fn (ApiToken $token): array => $this->tokens->present($token),
            )->all(),
        ]);
    }

    public function issueToken(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => ['required', 'string', Rule::in(ApiTokenService::ABILITIES)],
            'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:'.max(1, (int) config('integrations.api_token.ttl_days', 365))],
        ]);

        $actor = $this->actor($request);
        $me = $this->me($request);

        return $this->mutate($request, function () use ($validated, $actor, $me): JsonResponse {
            [$token, $plain] = $this->tokens->issue(
                $actor,
                $me,
                $validated['abilities'],
                $validated['name'],
                isset($validated['expires_in_days']) ? (int) $validated['expires_in_days'] : null,
            );

            return response()->json([
                // Плоский токен показывается один раз и не пишется ни в БД, ни в аудит.
                'token' => $plain,
                'api_token' => $this->tokens->present($token),
            ], 201);
        });
    }

    public function revokeToken(Request $request, string $token): JsonResponse
    {
        [$companyId] = $this->context($request);
        $record = ApiToken::query()->whereKey((int) $token)->where('company_id', $companyId)->firstOrFail();

        return $this->mutate($request, function () use ($request, $record): JsonResponse {
            $this->tokens->revoke($this->actor($request), $record);

            return response()->json(['revoked' => true, 'api_token' => $this->tokens->present($record->refresh())]);
        });
    }

    /** Идемпотентная оболочка для мутаций. */
    protected function mutate(Request $request, Closure $operation): JsonResponse
    {
        $key = (string) $request->header('Idempotency-Key', '');
        if (preg_match('/^[A-Za-z0-9._:-]{8,255}$/', $key) !== 1) {
            throw ValidationException::withMessages([
                'Idempotency-Key' => __('Заголовок Idempotency-Key обязателен: 8–255 символов [A-Za-z0-9._:-]'),
            ]);
        }

        [$companyId, $tokenId] = $this->context($request);

        return $this->idempotency->remember($request, $companyId, $tokenId, $key, $operation);
    }

    /** @return array{0: int, 1: int|null} */
    protected function context(Request $request): array
    {
        $companyId = $request->attributes->get('api_company_id');
        $token = $request->attributes->get('api_token');

        if ($companyId !== null && $token instanceof ApiToken) {
            return [(int) $companyId, (int) $token->id];
        }

        $me = $request->user()?->employee;
        if ($me === null || $me->company_id === null) {
            abort(403, __('Нет компании для выполнения операции'));
        }

        return [(int) $me->company_id, null];
    }

    protected function token(Request $request): ApiToken
    {
        $token = $request->attributes->get('api_token');
        \assert($token instanceof ApiToken);

        return $token;
    }

    protected function actor(Request $request): User
    {
        $token = $request->attributes->get('api_token');
        if ($token instanceof ApiToken && $token->creator !== null) {
            return $token->creator;
        }

        $user = $request->user();
        \assert($user instanceof User);

        return $user;
    }

    protected function me(Request $request): Employee
    {
        $employee = $request->attributes->get('api_employee');
        if ($employee instanceof Employee) {
            return $employee;
        }

        $employee = $request->user()?->employee;
        \assert($employee instanceof Employee && $employee->company_id !== null);

        return $employee;
    }
}
