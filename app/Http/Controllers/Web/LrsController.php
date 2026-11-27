<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domains\Lms\Services\XapiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Inbound LRS receiver. Authentication is performed by the dedicated bearer
 * guard on the route; tenant/actor binding and idempotency live in XapiService.
 */
class LrsController
{
    public function __construct(private readonly XapiService $xapi) {}

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->isJson(), 415, __('Ожидается JSON'));

        $payload = $request->json()->all();
        abort_unless(is_array($payload) && $payload !== [], 422, __('Пустой xAPI payload'));

        $statements = isset($payload['statements']) && is_array($payload['statements'])
            ? $payload['statements']
            : [$payload];
        abort_unless(count($statements) > 0 && count($statements) <= 50, 413, __('Слишком много xAPI-высказываний'));

        $results = [];
        $created = 0;
        foreach ($statements as $statement) {
            abort_unless(is_array($statement), 422, __('Некорректное xAPI-высказывание'));
            $result = $this->xapi->receive($statement);
            $results[] = [
                'statement_uuid' => $result['statement']->statement_uuid,
                'duplicate' => $result['duplicate'],
            ];
            if (! $result['duplicate']) {
                $created++;
            }
        }

        return response()->json([
            'ok' => true,
            'created' => $created,
            'results' => $results,
        ], $created > 0 ? 201 : 200);
    }
}
