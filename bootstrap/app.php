<?php

use App\Domains\Integrations\Services\WebhookDispatcher;
use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Middleware\DeviceTokenAuth;
use App\Http\Middleware\EnsureActiveEmployee;
use App\Http\Middleware\EnsureOnboarded;
use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\EnsurePlatformAdmin;
use App\Http\Middleware\EnsureTenantIsolation;
use App\Http\Middleware\NoCacheHtml;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
use App\Models\PayrollPeriod;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: '',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Доверяем только IP-адресу и схеме/proto от reverse proxy. Host/Prefix
        // не доверяем: они позволяют подменить URL редиректов и referrer.
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_PROTO
            | Request::HEADER_X_FORWARDED_PORT
        );

        $middleware->alias([
            'permission' => EnsurePermission::class,
            'platform' => EnsurePlatformAdmin::class,
            'device.token' => DeviceTokenAuth::class,
            'api.token' => AuthenticateApiToken::class,
        ]);

        // Заголовки безопасности на все ответы (ТЗ §11)
        $middleware->append(SecurityHeaders::class);

        $middleware->web(append: [
            NoCacheHtml::class,
            EnsureActiveEmployee::class,
            SetLocale::class,
            EnsureOnboarded::class,
            // Межтенантная изоляция: после SubstituteBindings (ТЗ, анти-IDOR)
            EnsureTenantIsolation::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*')
                || $request->isJson()
                || $request->expectsJson()
                // BE-03: этот роут вызывается fetch без Accept: application/json.
                || $request->routeIs('ai.message')
                // BE-07: поиск также должен отдавать 422 JSON, а не редирект формы.
                || $request->routeIs('search.index', 'search.hint', 'chat.employees'),
        );

        // P2-2: единая JSON-оболочка ошибок публичного API. Внутренние
        // исключения наружу не отдаём (никаких стек-трейсов/секретов).
        $exceptions->render(static function (Throwable $e, Request $request) {
            if (! $request->is('api/v1/*')) {
                return null;
            }

            if ($e instanceof HttpResponseException) {
                return $e->getResponse();
            }

            if ($e instanceof ValidationException) {
                return response()->json([
                    'error' => [
                        'code' => 'validation_failed',
                        'message' => __('Ошибка валидации'),
                        'errors' => $e->errors(),
                    ],
                ], 422);
            }

            $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;
            if ($e instanceof AuthenticationException) {
                $status = 401;
            }
            if ($status < 400 || $status > 599) {
                $status = 500;
            }

            $code = match ($status) {
                401 => 'unauthenticated',
                403 => 'forbidden',
                404 => 'not_found',
                409 => 'conflict',
                422 => 'validation_failed',
                429 => 'rate_limited',
                default => 'server_error',
            };

            return response()->json([
                'error' => [
                    'code' => $code,
                    'message' => $status >= 500 ? __('Внутренняя ошибка сервера') : $e->getMessage(),
                ],
            ], $status);
        });
    })->create();

// P2-2: минимальная доставка webhook'ов — только переходы payroll в
// approved/paid. Бизнес-логика лежит в WebhookDispatcher, здесь только hook.
$app->booted(static function () use ($app): void {
    $app['events']->listen('eloquent.updated: '.PayrollPeriod::class, static function (PayrollPeriod $period) use ($app): void {
        $app->make(WebhookDispatcher::class)->payrollStatusChanged($period);
    });
});

return $app;
