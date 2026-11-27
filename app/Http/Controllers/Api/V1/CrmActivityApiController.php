<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Активности CRM: звонки, встречи, письма, задачи и заметки. */
final class CrmActivityApiController extends CrmApiController
{
    public function index(Request $request): JsonResponse
    {
        $filters = $this->filters($request, ['tab', 'kind', 'owner_id', 'per_page', 'page']);
        $activities = $this->crm->activities($this->companyId($request), $filters);

        return response()->json([
            'data' => $activities->map(fn ($activity): array => $this->crm->presentActivity($activity))->all(),
            'meta' => $this->crm->meta($activities, $filters),
        ]);
    }

    public function show(Request $request, string $activity): JsonResponse
    {
        return response()->json([
            'data' => $this->crm->presentActivity(
                $this->crm->activity($this->companyId($request), (int) $activity),
            ),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->crm->validateActivity($request->all());
        $actor = $this->actor($request);
        $employee = $this->employee($request);

        return $this->mutate($request, function () use ($validated, $actor, $employee): JsonResponse {
            $activity = $this->crm->createActivity($employee, $actor, $validated);

            return response()->json(['data' => $this->crm->presentActivity($activity)], 201);
        });
    }

    public function update(Request $request, string $activity): JsonResponse
    {
        $model = $this->crm->activity($this->companyId($request), (int) $activity);
        $validated = $this->crm->validateActivity($request->all(), true);
        $actor = $this->actor($request);
        $employee = $this->employee($request);

        return $this->mutate($request, function () use ($model, $validated, $actor, $employee): JsonResponse {
            return response()->json([
                'data' => $this->crm->presentActivity($this->crm->updateActivity($employee, $actor, $model, $validated)),
            ]);
        });
    }

    public function complete(Request $request, string $activity): JsonResponse
    {
        $model = $this->crm->activity($this->companyId($request), (int) $activity);
        $actor = $this->actor($request);
        $employee = $this->employee($request);

        return $this->mutate($request, function () use ($model, $actor, $employee): JsonResponse {
            return response()->json([
                'data' => $this->crm->presentActivity($this->crm->completeActivity($employee, $actor, $model)),
            ]);
        });
    }

    public function reopen(Request $request, string $activity): JsonResponse
    {
        $model = $this->crm->activity($this->companyId($request), (int) $activity);
        $actor = $this->actor($request);
        $employee = $this->employee($request);

        return $this->mutate($request, function () use ($model, $actor, $employee): JsonResponse {
            return response()->json([
                'data' => $this->crm->presentActivity($this->crm->reopenActivity($employee, $actor, $model)),
            ]);
        });
    }
}
