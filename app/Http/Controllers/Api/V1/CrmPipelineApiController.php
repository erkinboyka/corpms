<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domains\Crm\Services\CrmApiService;
use App\Domains\Crm\Services\CrmPipelineService;
use App\Domains\Integrations\Services\ApiTokenService;
use App\Domains\Integrations\Services\IdempotencyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Конфигурация воронки CRM: стадии, поля, переходы и правила компании токена. */
final class CrmPipelineApiController extends CrmApiController
{
    public function __construct(
        ApiTokenService $tokens,
        IdempotencyService $idempotency,
        CrmApiService $crm,
        protected CrmPipelineService $pipeline,
    ) {
        parent::__construct($tokens, $idempotency, $crm);
    }

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->pipeline->presentConfig($this->companyId($request))]);
    }

    public function storeStage(Request $request): JsonResponse
    {
        $companyId = $this->companyId($request);
        $actor = $this->actor($request);
        $me = $this->employee($request);

        return $this->mutate($request, function () use ($companyId, $actor, $me, $request): JsonResponse {
            $stage = $this->pipeline->saveStage($companyId, $me, $actor, null, $request->all());

            return response()->json(['data' => $this->pipeline->presentStage($stage)], 201);
        });
    }

    public function updateStage(Request $request, string $stage): JsonResponse
    {
        $companyId = $this->companyId($request);
        $actor = $this->actor($request);
        $me = $this->employee($request);

        return $this->mutate($request, function () use ($companyId, $actor, $me, $request, $stage): JsonResponse {
            $model = $this->pipeline->saveStage($companyId, $me, $actor, (int) $stage, $request->all());

            return response()->json(['data' => $this->pipeline->presentStage($model)]);
        });
    }

    public function toggleStage(Request $request, string $stage): JsonResponse
    {
        $companyId = $this->companyId($request);
        $actor = $this->actor($request);
        $me = $this->employee($request);

        return $this->mutate($request, function () use ($companyId, $actor, $me, $stage): JsonResponse {
            $model = $this->pipeline->toggleStage($companyId, $me, $actor, (int) $stage);

            return response()->json(['data' => $this->pipeline->presentStage($model)]);
        });
    }

    public function storeField(Request $request): JsonResponse
    {
        $companyId = $this->companyId($request);
        $actor = $this->actor($request);
        $me = $this->employee($request);
        $input = $this->fieldInput($request->all());

        return $this->mutate($request, function () use ($companyId, $actor, $me, $input): JsonResponse {
            $field = $this->pipeline->saveField($companyId, $me, $actor, null, $input);

            return response()->json(['data' => $this->pipeline->presentField($field)], 201);
        });
    }

    public function updateField(Request $request, string $field): JsonResponse
    {
        $companyId = $this->companyId($request);
        $actor = $this->actor($request);
        $me = $this->employee($request);
        $input = $this->fieldInput($request->all());

        return $this->mutate($request, function () use ($companyId, $actor, $me, $field, $input): JsonResponse {
            $model = $this->pipeline->saveField($companyId, $me, $actor, (int) $field, $input);

            return response()->json(['data' => $this->pipeline->presentField($model)]);
        });
    }

    public function toggleField(Request $request, string $field): JsonResponse
    {
        $companyId = $this->companyId($request);
        $actor = $this->actor($request);
        $me = $this->employee($request);

        return $this->mutate($request, function () use ($companyId, $actor, $me, $field): JsonResponse {
            $model = $this->pipeline->toggleField($companyId, $me, $actor, (int) $field);

            return response()->json(['data' => $this->pipeline->presentField($model)]);
        });
    }

    public function updateRules(Request $request): JsonResponse
    {
        $companyId = $this->companyId($request);
        $actor = $this->actor($request);
        $me = $this->employee($request);

        return $this->mutate($request, function () use ($companyId, $actor, $me, $request): JsonResponse {
            $rules = $this->pipeline->saveRules($companyId, $me, $actor, $request->all());

            return response()->json(['data' => $this->pipeline->presentRules($rules)]);
        });
    }

    public function syncTransitions(Request $request): JsonResponse
    {
        $companyId = $this->companyId($request);
        $actor = $this->actor($request);
        $me = $this->employee($request);
        $pairs = is_array($request->input('transitions')) ? $request->input('transitions') : [];

        return $this->mutate($request, function () use ($companyId, $actor, $me, $pairs): JsonResponse {
            $this->pipeline->syncTransitions($companyId, $me, $actor, $pairs);

            return response()->json(['data' => $this->pipeline->presentTransitions($companyId)]);
        });
    }

    /** @param array<string, mixed> $input */
    private function fieldInput(array $input): array
    {
        $options = $input['options'] ?? [];
        $input['options'] = is_array($options)
            ? array_values($options)
            : array_values(array_filter(array_map('trim', explode(',', (string) $options)), static fn (string $value): bool => $value !== ''));

        return $input;
    }
}
