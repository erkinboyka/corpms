<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domains\Integrations\Services\ApiTokenService;
use App\Models\ApiToken;
use App\Shared\Enums\EmployeeStatus;
use App\Support\SettingsService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * P2-2: аутентификация публичного API по Bearer api_… без входа в сессию.
 * Токен привязан к компании и сотруднику; ability проверяется здесь же.
 */
final class AuthenticateApiToken
{
    public function __construct(protected ApiTokenService $tokens) {}

    public function handle(Request $request, Closure $next, string $ability = ''): Response
    {
        $plain = $request->bearerToken();

        if ($plain === null || ! str_starts_with($plain, 'api_')) {
            return $this->error(401, 'unauthenticated', __('Токен API не предоставлен'));
        }

        $token = $this->tokens->resolve($plain);
        if ($token === null) {
            return $this->error(401, 'unauthenticated', __('Недействительный или истёкший токен API'));
        }

        if ($ability !== '' && ! $this->tokens->has($token, $ability)) {
            return $this->error(403, 'forbidden', __('У токена нет права :ability', ['ability' => $ability]));
        }

        $employee = $token->employee;
        if ($employee === null
            || $employee->status !== EmployeeStatus::Active
            || $employee->company_id === null
            || (int) $employee->company_id !== (int) $token->company_id) {
            return $this->error(401, 'unauthenticated', __('Владелец токена не активен'));
        }

        $request->attributes->set('api_token', $token);
        $request->attributes->set('api_employee', $employee);
        $request->attributes->set('api_company_id', (int) $token->company_id);
        app(SettingsService::class)->useCompany((int) $token->company_id);

        return $next($request);
    }

    private function error(int $status, string $code, string $message): Response
    {
        return response()->json([
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ], $status);
    }
}
