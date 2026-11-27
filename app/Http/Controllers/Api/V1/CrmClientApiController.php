<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Клиенты CRM и их контакты в публичном API. */
final class CrmClientApiController extends CrmApiController
{
    public function index(Request $request): JsonResponse
    {
        $filters = $this->filters($request, ['q', 'status', 'per_page', 'page']);
        $clients = $this->crm->clients($this->companyId($request), $filters);

        return response()->json([
            'data' => $clients->map(fn ($client): array => $this->crm->presentClient($client))->all(),
            'meta' => $this->crm->meta($clients, $filters),
        ]);
    }

    public function show(Request $request, string $client): JsonResponse
    {
        return response()->json([
            'data' => $this->crm->presentClient(
                $this->crm->client($this->companyId($request), (int) $client),
            ),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->crm->validateClient($request->all());
        $actor = $this->actor($request);
        $employee = $this->employee($request);

        return $this->mutate($request, function () use ($validated, $actor, $employee): JsonResponse {
            $client = $this->crm->createClient($employee, $actor, $validated);

            return response()->json(['data' => $this->crm->presentClient($client)], 201);
        });
    }

    public function update(Request $request, string $client): JsonResponse
    {
        $model = $this->crm->client($this->companyId($request), (int) $client);
        $validated = $this->crm->validateClient($request->all(), true);
        $actor = $this->actor($request);
        $employee = $this->employee($request);

        return $this->mutate($request, function () use ($model, $validated, $actor, $employee): JsonResponse {
            return response()->json([
                'data' => $this->crm->presentClient($this->crm->updateClient($employee, $actor, $model, $validated)),
            ]);
        });
    }

    public function contacts(Request $request, string $client): JsonResponse
    {
        $model = $this->crm->client($this->companyId($request), (int) $client);
        $filters = $this->filters($request, ['q', 'per_page', 'page', 'client_id']);
        $filters['client_id'] = $model->id;
        $contacts = $this->crm->contacts($this->companyId($request), $filters);

        return response()->json([
            'data' => $contacts->map(fn ($contact): array => $this->crm->presentContact($contact))->all(),
            'meta' => $this->crm->meta($contacts, $filters),
        ]);
    }

    public function storeContact(Request $request, string $client): JsonResponse
    {
        $model = $this->crm->client($this->companyId($request), (int) $client);
        $validated = $this->crm->validateContact($request->all());
        $actor = $this->actor($request);
        $employee = $this->employee($request);

        return $this->mutate($request, function () use ($model, $validated, $actor, $employee): JsonResponse {
            $contact = $this->crm->createContact($employee, $actor, $model, $validated);

            return response()->json(['data' => $this->crm->presentContact($contact)], 201);
        });
    }
}
