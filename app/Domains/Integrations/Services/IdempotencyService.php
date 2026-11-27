<?php

declare(strict_types=1);

namespace App\Domains\Integrations\Services;

use App\Models\ApiIdempotencyKey;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * P2-2: идемпотентность мутирующих запросов публичного API.
 *
 * Ключ уникален в пределах компании; повтор с тем же каноническим телом
 * возвращает сохранённый ответ, повтор с другим телом — 409.
 */
final class IdempotencyService
{
    public function remember(
        Request $request,
        int $companyId,
        ?int $tokenId,
        string $key,
        Closure $operation,
    ): JsonResponse {
        $hash = self::canonicalHash($request);
        $existing = $this->find($companyId, $key);

        if ($existing !== null) {
            return $this->replay($existing, $hash);
        }

        /** @var JsonResponse $response */
        $response = $operation();

        try {
            ApiIdempotencyKey::query()->create([
                'company_id' => $companyId,
                'api_token_id' => $tokenId,
                'key' => $key,
                'request_hash' => $hash,
                'response_status' => $response->getStatusCode(),
                'response_body' => self::sanitize($response->getData(true) ?? []),
            ]);
        } catch (QueryException) {
            // Параллельный запрос с тем же ключом успел записаться первым.
            $existing = $this->find($companyId, $key);
            if ($existing !== null) {
                return $this->replay($existing, $hash);
            }
            throw new HttpResponseException(response()->json([
                'error' => ['code' => 'conflict', 'message' => __('Конфликт идемпотентности')],
            ], 409));
        }

        return $response;
    }

    public static function canonicalHash(Request $request): string
    {
        $payload = $request->all();
        unset($payload['_token'], $payload['_method']);
        self::sortRecursive($payload);

        $canonical = json_encode(
            [strtoupper($request->method()), $request->path(), $payload],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );

        return hash('sha256', $canonical);
    }

    private function find(int $companyId, string $key): ?ApiIdempotencyKey
    {
        return ApiIdempotencyKey::query()
            ->where('company_id', $companyId)
            ->where('key', $key)
            ->first();
    }

    private function replay(ApiIdempotencyKey $existing, string $hash): JsonResponse
    {
        if (! hash_equals($existing->request_hash, $hash)) {
            throw new ConflictHttpException(__('Idempotency-Key уже использован с другим телом запроса'));
        }

        return response()->json($existing->response_body ?? [], $existing->response_status);
    }

    /**
     * В сохранённый ответ не попадают однократные секреты (plain-токен, secret
     * webhook'а): при повторе того же Idempotency-Key они не выдаются второй раз.
     *
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private static function sanitize(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match('/token|secret|password|api[_-]?key|credential/iu', $key) === 1) {
                $data[$key] = $value === null || $value === '' ? $value : '••••••';
                continue;
            }
            if (is_array($value)) {
                $data[$key] = self::sanitize($value);
            }
        }

        return $data;
    }

    /** @param mixed $value */
    private static function sortRecursive(mixed &$value): void
    {
        if (! is_array($value)) {
            return;
        }

        foreach ($value as &$item) {
            self::sortRecursive($item);
        }
        unset($item);
        ksort($value);
    }
}
