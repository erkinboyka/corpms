<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Лиды CRM: регистрация, работа со статусом и конверсия в сделку. */
final class CrmLeadApiController extends CrmApiController
{
    public function index(Request $request): JsonResponse
    {
        $filters = $this->filters($request, ['q', 'status', 'source', 'per_page', 'page']);
        $leads = $this->crm->leads($this->companyId($request), $filters);

        return response()->json([
            'data' => $leads->map(fn ($lead): array => $this->crm->presentLead($lead))->all(),
            'meta' => $this->crm->meta($leads, $filters),
        ]);
    }

    public function show(Request $request, string $lead): JsonResponse
    {
        return response()->json([
            'data' => $this->crm->presentLead(
                $this->crm->lead($this->companyId($request), (int) $lead),
            ),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->crm->validateLead($request->all());
        $actor = $this->actor($request);
        $employee = $this->employee($request);

        return $this->mutate($request, function () use ($validated, $actor, $employee): JsonResponse {
            $lead = $this->crm->createLead($employee, $actor, $validated);

            return response()->json(['data' => $this->crm->presentLead($lead)], 201);
        });
    }

    public function update(Request $request, string $lead): JsonResponse
    {
        $model = $this->crm->lead($this->companyId($request), (int) $lead);
        $validated = $this->crm->validateLead($request->all(), true);
        $actor = $this->actor($request);
        $employee = $this->employee($request);

        return $this->mutate($request, function () use ($model, $validated, $actor, $employee): JsonResponse {
            return response()->json([
                'data' => $this->crm->presentLead($this->crm->updateLead($employee, $actor, $model, $validated)),
            ]);
        });
    }

    public function qualify(Request $request, string $lead): JsonResponse
    {
        $model = $this->crm->lead($this->companyId($request), (int) $lead);
        $actor = $this->actor($request);
        $employee = $this->employee($request);

        return $this->mutate($request, function () use ($model, $actor, $employee): JsonResponse {
            return response()->json([
                'data' => $this->crm->presentLead($this->crm->qualifyLead($employee, $actor, $model)),
            ]);
        });
    }

    public function lose(Request $request, string $lead): JsonResponse
    {
        $model = $this->crm->lead($this->companyId($request), (int) $lead);
        $actor = $this->actor($request);
        $employee = $this->employee($request);

        return $this->mutate($request, function () use ($model, $actor, $employee): JsonResponse {
            return response()->json([
                'data' => $this->crm->presentLead($this->crm->loseLead($employee, $actor, $model)),
            ]);
        });
    }

    public function convert(Request $request, string $lead): JsonResponse
    {
        $model = $this->crm->lead($this->companyId($request), (int) $lead);
        $actor = $this->actor($request);
        $employee = $this->employee($request);

        return $this->mutate($request, function () use ($model, $actor, $employee): JsonResponse {
            $deal = $this->crm->convertLead($employee, $actor, $model);

            return response()->json(['data' => $this->crm->presentDeal($deal)], 201);
        });
    }
}
