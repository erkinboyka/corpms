<?php

declare(strict_types=1);

namespace App\Domains\Ai\Services;

use App\Domains\Ai\DTO\AiExecutionContext;
use App\Domains\Ai\DTO\AiToolPolicyDecision;
use App\Models\Employee;
use App\Support\PermissionService;

/**
 * Единственное место для решения, может ли AI предложить или вызвать tool.
 *
 * Это не заменяет доменную авторизацию: Policy Engine отсекает вызов до
 * обработчика, а доменные сервисы и очередь повторяют проверки перед записью.
 */
class AiPolicyEngine
{
    public function __construct(protected PermissionService $permissions) {}

    /**
     * @param  array<string, mixed>  $tool
     */
    public function decide(AiExecutionContext $context, Employee $actor, array $tool): AiToolPolicyDecision
    {
        if (! (bool) config('corpms.ai.tools', true)) {
            return AiToolPolicyDecision::deny('disabled');
        }

        if (! $context->matches($actor) || $actor->user === null) {
            return AiToolPolicyDecision::deny('invalid_context');
        }

        $permission = $tool['permission'] ?? null;
        if (! is_string($permission) || $permission === '' || ! $this->permissions->check($actor->user, $permission)) {
            return AiToolPolicyDecision::deny('forbidden');
        }

        $scope = (string) ($tool['scope'] ?? 'tenant');
        if (! in_array($scope, ['tenant', 'page_object'], true)) {
            return AiToolPolicyDecision::deny('invalid_tool_policy');
        }
        if ($scope === 'page_object' && ($context->objectType === null || $context->objectId === null)) {
            return AiToolPolicyDecision::deny('missing_page_context');
        }

        $risk = (string) ($tool['risk'] ?? (! empty($tool['critical']) ? 'medium' : 'low'));
        if (! in_array($risk, ['low', 'medium', 'high', 'critical'], true)) {
            return AiToolPolicyDecision::deny('invalid_tool_policy');
        }

        $dataClasses = $tool['data_classes'] ?? ['internal'];
        if (! is_array($dataClasses) || $dataClasses === [] || array_diff($dataClasses, ['public', 'internal', 'confidential', 'restricted']) !== []) {
            return AiToolPolicyDecision::deny('invalid_tool_policy');
        }
        $classes = ['public' => 0, 'internal' => 1, 'confidential' => 2, 'restricted' => 3];
        $ceiling = $classes[$context->dataClassificationCeiling] ?? null;
        if ($ceiling === null || max(array_map(static fn (string $class): int => $classes[$class], $dataClasses)) > $ceiling) {
            return AiToolPolicyDecision::deny('data_classification_denied');
        }

        // `confirmation` описывает будущий единый action-flow. Старый BI
        // approval_required остаётся поддержанным, пока все инструменты не
        // переведены на контракт ниже.
        $confirmation = $tool['confirmation'] ?? (! empty($tool['approval_required']) ? 'inline' : 'none');
        if (! in_array($confirmation, ['none', 'inline', 'action_plan', 'protected_workflow'], true)) {
            return AiToolPolicyDecision::deny('invalid_tool_policy');
        }

        $idempotency = (string) ($tool['idempotency'] ?? 'none');
        if (! in_array($idempotency, ['none', 'required', 'context_bound'], true)) {
            return AiToolPolicyDecision::deny('invalid_tool_policy');
        }

        if (($tool['version'] ?? 1) < 1 || ! is_string($tool['audit_event'] ?? 'ai.tool.called')) {
            return AiToolPolicyDecision::deny('invalid_tool_policy');
        }

        return AiToolPolicyDecision::allow(
            requiresConfirmation: $confirmation !== 'none',
            requiresMfa: (bool) ($tool['requires_mfa'] ?? false),
        );
    }
}
