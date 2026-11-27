<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domains\Integrations\Services\ApiTokenService;
use App\Domains\Integrations\Services\IdempotencyService;
use App\Domains\Support\Services\AutomationRuleService;
use App\Domains\Support\Services\MarketingCampaignService;
use App\Domains\Support\Services\SupportTicketService;
use App\Models\Employee;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Поддержка, автоматизации и планирование кампаний: тонкая JSON-оболочка.
 * Все tenant-проверки, история, аудит и уведомления — в доменных сервисах.
 * Реальная отправка email/Telegram не выполняется.
 */
final class SupportApiController extends ApiController
{
    public function __construct(
        ApiTokenService $tokens,
        IdempotencyService $idempotency,
        protected SupportTicketService $tickets,
        protected AutomationRuleService $automation,
        protected MarketingCampaignService $campaigns,
    ) {
        parent::__construct($tokens, $idempotency);
    }

    protected function companyId(Request $request): int
    {
        return (int) $this->token($request)->company_id;
    }

    public function tickets(Request $request): JsonResponse
    {
        $token = $this->token($request);
        $employees = $this->tokens->scopeEmployees($token, 'support.view', Employee::query())->get();

        return response()->json(['data' => $this->tickets->forScope(
            $this->companyId($request),
            $employees,
            (string) $this->tokens->scope($token, 'support.view')?->value,
            $request->only(['status', 'priority', 'q', 'per_page']),
        )]);
    }

    public function ticket(Request $request, string $ticket): JsonResponse
    {
        $model = $this->tickets->find($this->companyId($request), (int) $ticket, $this->me($request));

        return response()->json(['data' => $this->tickets->presentTicket($model)]);
    }

    public function history(Request $request, string $ticket): JsonResponse
    {
        $model = $this->tickets->find($this->companyId($request), (int) $ticket, $this->me($request));

        return response()->json(['data' => $this->tickets->history($model)]);
    }

    public function storeTicket(Request $request): JsonResponse
    {
        $input = $request->all();
        $companyId = $this->companyId($request);
        $employee = $this->me($request);
        $actor = $this->actor($request);

        return $this->mutate($request, function () use ($input, $companyId, $employee, $actor): JsonResponse {
            $ticket = $this->tickets->create($companyId, $employee, $actor, $input);

            return response()->json(['data' => $this->tickets->presentTicket($ticket)], 201);
        });
    }

    public function message(Request $request, string $ticket): JsonResponse
    {
        $input = $request->validate([
            'body' => ['required', 'string', 'max:10000'],
            'is_internal' => ['sometimes', 'boolean'],
        ]);
        $companyId = $this->companyId($request);
        $employee = $this->me($request);
        $model = $this->tickets->find($companyId, (int) $ticket, $employee);
        $actor = $this->actor($request);

        return $this->mutate($request, function () use ($input, $companyId, $employee, $actor, $model): JsonResponse {
            $message = $this->tickets->addMessage($companyId, $employee, $actor, $model, $input);
            $message->loadMissing('author');

            return response()->json(['data' => [
                'id' => (int) $message->id,
                'body' => $message->body,
                'is_internal' => (bool) $message->is_internal,
                'author' => $message->author === null ? null : trim($message->author->last_name.' '.$message->author->first_name),
            ]], 201);
        });
    }

    public function changeStatus(Request $request, string $ticket): JsonResponse
    {
        $status = (string) $request->validate(['status' => ['required', 'string', 'max:32']])['status'];
        $companyId = $this->companyId($request);
        $employee = $this->me($request);
        $model = $this->tickets->find($companyId, (int) $ticket, $employee);
        $actor = $this->actor($request);

        return $this->mutate($request, function () use ($status, $companyId, $employee, $actor, $model): JsonResponse {
            $model = $this->tickets->changeStatus($companyId, $employee, $actor, $model, $status);

            return response()->json(['data' => $this->tickets->presentTicket($model)]);
        });
    }

    public function assign(Request $request, string $ticket): JsonResponse
    {
        $assignee = $request->validate(['assignee_id' => ['nullable', 'integer', 'min:1']]);
        $companyId = $this->companyId($request);
        $employee = $this->me($request);
        $model = $this->tickets->find($companyId, (int) $ticket, $employee);
        $actor = $this->actor($request);

        return $this->mutate($request, function () use ($assignee, $companyId, $employee, $actor, $model): JsonResponse {
            $model = $this->tickets->assign(
                $companyId,
                $employee,
                $actor,
                $model,
                $assignee['assignee_id'] === null ? null : (int) $assignee['assignee_id'],
            );

            return response()->json(['data' => $this->tickets->presentTicket($model)]);
        });
    }

    public function setPriority(Request $request, string $ticket): JsonResponse
    {
        $priority = (string) $request->validate(['priority' => ['required', 'string', 'max:32']])['priority'];
        $companyId = $this->companyId($request);
        $employee = $this->me($request);
        $model = $this->tickets->find($companyId, (int) $ticket, $employee);
        $actor = $this->actor($request);

        return $this->mutate($request, function () use ($priority, $companyId, $employee, $actor, $model): JsonResponse {
            $model = $this->tickets->setPriority($companyId, $employee, $actor, $model, $priority);

            return response()->json(['data' => $this->tickets->presentTicket($model)]);
        });
    }

    public function rules(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->automation->presentRules(
            $this->companyId($request),
            $request->only(['trigger', 'per_page']),
        )]);
    }

    public function storeRule(Request $request): JsonResponse
    {
        $input = $this->ruleInput($request);
        $companyId = $this->companyId($request);
        $employee = $this->me($request);
        $actor = $this->actor($request);

        return $this->mutate($request, function () use ($input, $companyId, $employee, $actor): JsonResponse {
            $rule = $this->automation->saveRule($companyId, $employee, $actor, $input);

            return response()->json(['data' => $this->automation->presentRule($rule)], 201);
        });
    }

    public function updateRule(Request $request, string $rule): JsonResponse
    {
        $input = $this->ruleInput($request, true);
        $companyId = $this->companyId($request);
        $employee = $this->me($request);
        $model = $this->automation->find($companyId, (int) $rule, $employee);
        $actor = $this->actor($request);

        return $this->mutate($request, function () use ($input, $companyId, $employee, $actor, $model): JsonResponse {
            $model = $this->automation->saveRule($companyId, $employee, $actor, $input, $model);

            return response()->json(['data' => $this->automation->presentRule($model)]);
        });
    }

    public function toggleRule(Request $request, string $rule): JsonResponse
    {
        $companyId = $this->companyId($request);
        $employee = $this->me($request);
        $model = $this->automation->find($companyId, (int) $rule, $employee);
        $actor = $this->actor($request);

        return $this->mutate($request, function () use ($companyId, $employee, $actor, $model): JsonResponse {
            $model = $this->automation->toggleRule($companyId, $employee, $actor, $model);

            return response()->json(['data' => $this->automation->presentRule($model)]);
        });
    }

    public function campaigns(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->campaigns->presentCampaigns(
            $this->companyId($request),
            $request->only(['status', 'q', 'per_page']),
        )]);
    }

    public function campaign(Request $request, string $campaign): JsonResponse
    {
        $companyId = $this->companyId($request);
        $model = $this->campaigns->find($companyId, (int) $campaign, $this->me($request));

        return response()->json(['data' => [
            'campaign' => $this->campaigns->presentCampaign($model),
            'recipients' => $this->campaigns->recipients($model),
        ]]);
    }

    public function storeCampaign(Request $request): JsonResponse
    {
        $input = $request->all();
        $companyId = $this->companyId($request);
        $employee = $this->me($request);
        $actor = $this->actor($request);

        return $this->mutate($request, function () use ($input, $companyId, $employee, $actor): JsonResponse {
            $campaign = $this->campaigns->create($companyId, $employee, $actor, $input);

            return response()->json(['data' => $this->campaigns->presentCampaign($campaign)], 201);
        });
    }

    public function updateCampaign(Request $request, string $campaign): JsonResponse
    {
        $input = $request->all();
        $companyId = $this->companyId($request);
        $employee = $this->me($request);
        $model = $this->campaigns->find($companyId, (int) $campaign, $employee);
        $actor = $this->actor($request);

        return $this->mutate($request, function () use ($input, $companyId, $employee, $actor, $model): JsonResponse {
            $model = $this->campaigns->update($companyId, $employee, $actor, $model, $input);

            return response()->json(['data' => $this->campaigns->presentCampaign($model)]);
        });
    }

    public function prepareCampaign(Request $request, string $campaign): JsonResponse
    {
        $companyId = $this->companyId($request);
        $employee = $this->me($request);
        $model = $this->campaigns->find($companyId, (int) $campaign, $employee);
        $actor = $this->actor($request);

        return $this->mutate($request, function () use ($companyId, $employee, $actor, $model): JsonResponse {
            $model = $this->campaigns->prepare($companyId, $employee, $actor, $model);

            return response()->json(['data' => $this->campaigns->presentCampaign($model)]);
        });
    }

    public function cancelCampaign(Request $request, string $campaign): JsonResponse
    {
        $companyId = $this->companyId($request);
        $employee = $this->me($request);
        $model = $this->campaigns->find($companyId, (int) $campaign, $employee);
        $actor = $this->actor($request);

        return $this->mutate($request, function () use ($companyId, $employee, $actor, $model): JsonResponse {
            $model = $this->campaigns->cancel($companyId, $employee, $actor, $model);

            return response()->json(['data' => $this->campaigns->presentCampaign($model)]);
        });
    }

    /** @return array<string, mixed> */
    private function ruleInput(Request $request, bool $partial = false): array
    {
        $input = $request->only(['name', 'trigger', 'sort_order']);
        foreach (['conditions', 'actions'] as $field) {
            if ($request->exists($field)) {
                $input[$field] = $request->input($field);
            } elseif (! $partial) {
                $input[$field] = [];
            }
        }
        if ($request->exists('is_active')) {
            $input['is_active'] = $request->boolean('is_active');
        } elseif (! $partial) {
            $input['is_active'] = true;
        }

        return $input;
    }
}
