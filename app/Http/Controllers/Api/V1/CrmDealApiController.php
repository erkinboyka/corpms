<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Сделки CRM: карточки, условия и перемещение по воронке. */
final class CrmDealApiController extends CrmApiController
{
    public function index(Request $request): JsonResponse
    {
        $filters = $this->filters($request, ['q', 'stage', 'stage_code', 'owner_id', 'per_page', 'page']);
        $deals = $this->crm->deals($this->companyId($request), $filters);

        return response()->json([
            'data' => $deals->map(fn ($deal): array => $this->crm->presentDeal($deal))->all(),
            'meta' => $this->crm->meta($deals, $filters),
        ]);
    }

    public function show(Request $request, string $deal): JsonResponse
    {
        return response()->json([
            'data' => $this->crm->presentDeal(
                $this->crm->deal($this->companyId($request), (int) $deal),
            ),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->crm->validateDeal($request->all());
        $actor = $this->actor($request);
        $employee = $this->employee($request);

        return $this->mutate($request, function () use ($validated, $actor, $employee): JsonResponse {
            $deal = $this->crm->createDeal($employee, $actor, $validated);

            return response()->json(['data' => $this->crm->presentDeal($deal)], 201);
        });
    }

    public function update(Request $request, string $deal): JsonResponse
    {
        $model = $this->crm->deal($this->companyId($request), (int) $deal);
        $validated = $this->crm->validateDeal($request->all(), true);
        $actor = $this->actor($request);
        $employee = $this->employee($request);

        return $this->mutate($request, function () use ($model, $validated, $actor, $employee): JsonResponse {
            return response()->json([
                'data' => $this->crm->presentDeal($this->crm->updateDeal($employee, $actor, $model, $validated)),
            ]);
        });
    }

    public function move(Request $request, string $deal): JsonResponse
    {
        $model = $this->crm->deal($this->companyId($request), (int) $deal);
        $stage = $this->crm->validateStage($request->all(), $this->companyId($request));
        $actor = $this->actor($request);
        $employee = $this->employee($request);

        return $this->mutate($request, function () use ($model, $stage, $actor, $employee): JsonResponse {
            return response()->json([
                'data' => $this->crm->presentDeal($this->crm->moveDeal($employee, $actor, $model, $stage)),
            ]);
        });
    }
}
