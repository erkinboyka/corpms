<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domains\Audit\Services\AuditService;
use App\Domains\Integrations\Services\ApiTokenService;
use App\Domains\Integrations\Services\IdempotencyService;
use App\Domains\Integrations\Services\WebhookDispatcher;
use App\Models\WebhookSubscription;
use App\Support\OutboundEndpointGuard;
use App\Support\TenantGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** P2-2: управление подписками на исходящие webhook'и (только integrations.manage). */
final class WebhookSubscriptionController extends ApiController
{
    public function __construct(
        protected ApiTokenService $tokens,
        IdempotencyService $idempotency,
        protected AuditService $audit,
    ) {
        parent::__construct($tokens, $idempotency);
    }

    public function index(Request $request): JsonResponse
    {
        $companyId = (int) $this->token($request)->company_id;

        return response()->json([
            'data' => WebhookSubscription::query()
                ->where('company_id', $companyId)
                ->orderByDesc('id')
                ->get()
                ->map(fn (WebhookSubscription $subscription): array => $this->present($subscription))
                ->all(),
        ]);
    }

    public function show(Request $request, string $subscription): JsonResponse
    {
        return response()->json(['data' => $this->present($this->subscription($request, $subscription))]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validateSubscription($request, false);
        $companyId = (int) $this->token($request)->company_id;

        return $this->mutate($request, function () use ($validated, $request, $companyId): JsonResponse {
            $secret = $this->newSecret();
            $subscription = WebhookSubscription::query()->create([
                'company_id' => $companyId,
                'created_by' => $this->actor($request)->id,
                'name' => $validated['name'],
                'url' => $validated['url'],
                'events' => $validated['events'],
                'enabled' => $validated['enabled'] ?? true,
                'secret_encrypted' => encrypt($secret),
                'secret_rotated_at' => now(),
            ]);

            $this->audit->log($this->actor($request), 'webhook.subscription.created', 'webhook_subscription', $subscription->id, null, [
                'name' => $subscription->name,
                'url' => $subscription->url,
                'events' => $subscription->events,
                'enabled' => $subscription->enabled,
            ], null, $companyId);

            return response()->json([
                'data' => $this->present($subscription),
                // Единственный раз в ответе; в БД и аудит попадает только шифр.
                'secret' => $secret,
            ], 201);
        });
    }

    public function update(Request $request, string $subscription): JsonResponse
    {
        $model = $this->subscription($request, $subscription);
        $validated = $this->validateSubscription($request, true);
        $companyId = (int) $model->company_id;

        return $this->mutate($request, function () use ($validated, $request, $model, $companyId): JsonResponse {
            $old = [
                'url' => $model->url,
                'events' => $model->events,
                'enabled' => $model->enabled,
            ];
            $model->update($validated);

            $this->audit->log($this->actor($request), 'webhook.subscription.updated', 'webhook_subscription', $model->id, $old, [
                'url' => $model->url,
                'events' => $model->events,
                'enabled' => $model->enabled,
            ], null, $companyId);

            return response()->json(['data' => $this->present($model->refresh())]);
        });
    }

    public function rotateSecret(Request $request, string $subscription): JsonResponse
    {
        $model = $this->subscription($request, $subscription);
        $companyId = (int) $model->company_id;

        return $this->mutate($request, function () use ($request, $model, $companyId): JsonResponse {
            $secret = $this->newSecret();
            $model->forceFill([
                'secret_encrypted' => encrypt($secret),
                'secret_rotated_at' => now(),
            ])->save();

            $this->audit->log($this->actor($request), 'webhook.subscription.secret_rotated', 'webhook_subscription', $model->id, null, [
                'secret_rotated' => true,
            ], null, $companyId);

            return response()->json([
                'data' => $this->present($model->refresh()),
                'secret' => $secret,
            ]);
        });
    }

    public function destroy(Request $request, string $subscription): JsonResponse
    {
        $model = $this->subscription($request, $subscription);
        $companyId = (int) $model->company_id;

        return $this->mutate($request, function () use ($request, $model, $companyId): JsonResponse {
            $id = (int) $model->id;
            $model->delete();

            $this->audit->log($this->actor($request), 'webhook.subscription.deleted', 'webhook_subscription', $id, [
                'url' => $model->url,
            ], null, null, $companyId);

            return response()->json(['deleted' => true]);
        });
    }

    /** @return array<string, mixed> */
    private function validateSubscription(Request $request, bool $partial): array
    {
        $required = $partial ? 'sometimes' : 'required';

        $validated = $request->validate([
            'name' => [$required, 'string', 'max:120'],
            'url' => [$required, 'string', 'max:2048'],
            'events' => [$required, 'array', 'min:1', 'max:'.count(WebhookDispatcher::EVENTS)],
            'events.*' => ['required', 'string', Rule::in(WebhookDispatcher::EVENTS)],
            'enabled' => ['sometimes', 'boolean'],
        ]);

        if (isset($validated['url']) && ! OutboundEndpointGuard::isAllowed((string) $validated['url'])) {
            throw ValidationException::withMessages([
                'url' => __('Недопустимый адрес webhook: только https и хосты из allowlist'),
            ]);
        }

        return $validated;
    }

    private function subscription(Request $request, string $id): WebhookSubscription
    {
        /** @var WebhookSubscription $subscription */
        $subscription = WebhookSubscription::query()
            ->whereKey((int) $id)
            ->where('company_id', $this->token($request)->company_id)
            ->firstOrFail();

        TenantGuard::ensure($subscription, $this->me($request));

        return $subscription;
    }

    /** @return array<string, mixed> без секрета */
    private function present(WebhookSubscription $subscription): array
    {
        return [
            'id' => $subscription->id,
            'name' => $subscription->name,
            'url' => $subscription->url,
            'events' => $subscription->events,
            'enabled' => $subscription->enabled,
            'secret_rotated_at' => $subscription->secret_rotated_at?->toIso8601String(),
            'created_at' => $subscription->created_at?->toIso8601String(),
        ];
    }

    private function newSecret(): string
    {
        return 'whsec_'.bin2hex(random_bytes(32));
    }
}
