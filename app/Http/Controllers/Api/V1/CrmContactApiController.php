<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Отдельные операции с контактами клиентов CRM. */
final class CrmContactApiController extends CrmApiController
{
    public function index(Request $request): JsonResponse
    {
        $filters = $this->filters($request, ['q', 'client_id', 'per_page', 'page']);
        $contacts = $this->crm->contacts($this->companyId($request), $filters);

        return response()->json([
            'data' => $contacts->map(fn ($contact): array => $this->crm->presentContact($contact))->all(),
            'meta' => $this->crm->meta($contacts, $filters),
        ]);
    }

    public function show(Request $request, string $contact): JsonResponse
    {
        return response()->json([
            'data' => $this->crm->presentContact(
                $this->crm->contact($this->companyId($request), (int) $contact),
            ),
        ]);
    }

    public function update(Request $request, string $contact): JsonResponse
    {
        $model = $this->crm->contact($this->companyId($request), (int) $contact);
        $validated = $this->crm->validateContact($request->all(), true);
        $actor = $this->actor($request);
        $employee = $this->employee($request);

        return $this->mutate($request, function () use ($model, $validated, $actor, $employee): JsonResponse {
            return response()->json([
                'data' => $this->crm->presentContact($this->crm->updateContact($employee, $actor, $model, $validated)),
            ]);
        });
    }

    public function destroy(Request $request, string $contact): JsonResponse
    {
        $model = $this->crm->contact($this->companyId($request), (int) $contact);
        $actor = $this->actor($request);
        $employee = $this->employee($request);

        return $this->mutate($request, function () use ($model, $actor, $employee): JsonResponse {
            $this->crm->deleteContact($employee, $actor, $model);

            return response()->json(['deleted' => true]);
        });
    }
}
