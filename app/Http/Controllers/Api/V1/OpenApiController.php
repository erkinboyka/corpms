<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Route;
use LogicException;
use Symfony\Component\Yaml\Yaml;

/** P2-2: отдаём локальную спецификацию и проверяем её соответствие маршрутам v1. */
final class OpenApiController
{
    public function __invoke(): JsonResponse
    {
        $path = base_path('docs/openapi/v1.yaml');
        /** @var array<string, mixed> $spec */
        $spec = Yaml::parseFile($path);

        $documented = [];
        foreach ($spec['paths'] ?? [] as $uri => $operations) {
            if (! is_array($operations)) {
                continue;
            }
            foreach (array_keys($operations) as $method) {
                if (in_array(strtolower((string) $method), ['get', 'post', 'put', 'patch', 'delete'], true)) {
                    $documented[(string) $uri][] = strtolower((string) $method);
                }
            }
        }

        $registered = [];
        foreach (Route::getRoutes() as $route) {
            $uri = '/'.ltrim($route->uri(), '/');
            if (! str_starts_with($uri, '/api/v1/')) {
                continue;
            }
            foreach ($route->methods() as $method) {
                if (strtoupper($method) === 'HEAD') {
                    continue;
                }
                $registered[$uri][] = strtolower($method);
            }
        }

        $normalize = static function (array $map): array {
            ksort($map);
            foreach ($map as &$methods) {
                $methods = array_values(array_unique($methods));
                sort($methods);
            }
            unset($methods);

            return $map;
        };

        $documented = $normalize($documented);
        $registered = $normalize($registered);

        if ($documented !== $registered) {
            throw new LogicException('OpenAPI v1 spec does not match registered routes');
        }

        return response()->json($spec)->header('Cache-Control', 'public, max-age=3600');
    }
}
