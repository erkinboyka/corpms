<?php

declare(strict_types=1);

namespace App\Domains\Ai\Services;

use App\Domains\Audit\Services\AuditService;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Tasks\Services\TaskService;
use App\Models\AiActionApproval;
use App\Models\AiActionPlan;
use App\Models\AiActionStep;
use App\Models\Employee;
use App\Models\User;
use App\Shared\Enums\AiActionDecision;
use App\Shared\Enums\AiActionPlanStatus;
use App\Shared\Enums\AiActionStepStatus;
use App\Support\PermissionService;
use App\Support\TenantGuard;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Исполняет только явно согласованные, безопасные шаги.
 *
 * Перед КАЖДЫМ запуском/повтором заново проверяются: tenant, право на ИИ,
 * право на инструмент, состояние согласования, отпечаток и ключ идемпотентности.
 * Успешный шаг никогда не запускается второй раз. Доставка — только in-app;
 * webhook, e-mail, Telegram, подписи, платежи и CRM здесь недоступны.
 */
class AiActionExecutor
{
    public function __construct(
        protected AiActionPlanService $plans,
        protected PermissionService $permissions,
        protected AuditService $audit,
        protected TaskService $tasks,
        protected NotificationService $notifications,
    ) {}

    /**
     * @return array{ok: bool, noop?: bool, reason?: string, step?: AiActionStep, result?: array<string, mixed>, retryable?: bool, error?: string}
     */
    public function execute(AiActionStep $step): array
    {
        $step->loadMissing('plan');
        $plan = $step->plan;

        if (! $plan instanceof AiActionPlan || (int) $step->company_id !== (int) $plan->company_id) {
            return $this->noop($step, 'tenant_mismatch');
        }

        $author = Employee::query()->find($plan->employee_id);
        $authorUser = $author?->user;
        if (! $author instanceof Employee || ! $authorUser instanceof User
            || ! TenantGuard::owns($author, $plan)) {
            return $this->noop($step, 'tenant_mismatch');
        }

        if (! $this->allowed($authorUser, 'analytics.ai.use')) {
            return $this->noop($step, 'author_permission_lost');
        }

        $permission = $this->plans->permissionFor((string) $step->tool);
        if ($permission === null || ! $this->plans->isExecutableTool((string) $step->tool)
            || ! $this->allowed($authorUser, $permission)) {
            return $this->noop($step, 'forbidden_tool');
        }

        if ($plan->expires_at !== null && $plan->expires_at->isPast()) {
            return $this->noop($step, 'expired');
        }
        if ($plan->status !== AiActionPlanStatus::Approved && $plan->status !== AiActionPlanStatus::Failed) {
            return $this->noop($step, 'not_approved');
        }

        $approval = AiActionApproval::query()
            ->where('step_id', (int) $step->id)
            ->where('decision', AiActionDecision::Approved->value)
            ->latest('id')
            ->first();
        if (! $approval instanceof AiActionApproval) {
            return $this->noop($step, 'not_approved');
        }

        $approver = $approval->decider;
        if (! $approver instanceof User || (int) $approver->id !== (int) $step->approved_by) {
            return $this->noop($step, 'approval_mismatch');
        }
        $approverEmployee = $this->permissions->employee($approver);
        if ($approverEmployee === null || ! TenantGuard::owns($approverEmployee, $plan)
            || (int) $approverEmployee->id === (int) $author->id) {
            return $this->noop($step, 'approval_mismatch');
        }
        if (! $this->allowed($approver, 'analytics.ai.use') || ! $this->allowed($approver, $permission)) {
            return $this->noop($step, 'approver_permission_lost');
        }

        $expected = $this->plans->expectedFingerprint($step);
        if (! hash_equals((string) $step->fingerprint, $expected)
            || $approval->fingerprint === null
            || ! hash_equals((string) $approval->fingerprint, $expected)) {
            return $this->noop($step, 'fingerprint_mismatch');
        }

        $decidedAt = $step->approved_at?->toIso8601String();
        $key = $decidedAt === null ? null : AiActionFingerprint::idempotencyKey(
            (int) $plan->company_id,
            (int) $plan->id,
            (int) $step->id,
            (string) $step->tool,
            (array) $step->args,
            (int) $approver->id,
            $decidedAt,
        );
        if ($key === null || $step->idempotency_key === null
            || ! hash_equals((string) $step->idempotency_key, $key)
            || ! hash_equals((string) $approval->idempotency_key, $key)) {
            return $this->noop($step, 'idempotency_mismatch');
        }

        $claimed = null;
        $attempts = (int) $step->attempts;

        DB::transaction(function () use ($step, &$claimed, &$attempts): void {
            $fresh = AiActionStep::query()->whereKey((int) $step->id)->lockForUpdate()->first();
            if ($fresh === null || ! in_array($fresh->status, [
                AiActionStepStatus::Approved,
                AiActionStepStatus::Queued,
                AiActionStepStatus::Failed,
            ], true)) {
                return;
            }

            $next = (int) $fresh->attempts + 1;
            if ($next > (int) $fresh->max_attempts) {
                $fresh->forceFill([
                    'status' => AiActionStepStatus::Failed,
                    'finished_at' => now(),
                    'next_attempt_at' => null,
                ])->save();

                return;
            }

            $attempts = $next;
            $fresh->forceFill([
                'status' => AiActionStepStatus::Running,
                'attempts' => $next,
                'queued_at' => null,
                'started_at' => now(),
                'last_error' => null,
            ])->save();
            $claimed = $fresh;
        });

        if (! $claimed instanceof AiActionStep) {
            return $this->noop($step, (int) $step->attempts >= (int) $step->max_attempts
                ? 'max_attempts_reached'
                : 'not_claimable');
        }

        try {
            $result = $this->performTool($claimed, $author, $plan);
        } catch (Throwable $exception) {
            return $this->fail($claimed, $plan, $author, $approver, $exception);
        }

        $claimed->forceFill([
            'status' => AiActionStepStatus::Succeeded,
            'result' => $result,
            'undo_metadata' => $result['undo'] ?? null,
            'finished_at' => now(),
            'next_attempt_at' => null,
            'last_error' => null,
        ])->save();
        $this->syncPlanStatus($plan);

        $payload = [
            'tool' => (string) $claimed->tool,
            'attempts' => (int) $claimed->attempts,
            'args' => $this->plans->redactedArgs((string) $claimed->tool, (array) $claimed->args),
            'result' => $this->safeResult($result),
        ];
        $this->audit($authorUser, 'ai.action.executed', 'ai_action_step', (int) $claimed->id, $payload, (int) $plan->company_id);
        $this->notify($author, $approver, $plan, 'ai.action.succeeded',
            __('Действие ИИ выполнено'),
            __('План #:id — шаг :tool выполнен. Создана задача :task.', [
                'id' => $plan->id, 'tool' => $claimed->tool, 'task' => $result['number'] ?? '',
            ]));

        return ['ok' => true, 'step' => $claimed->fresh(), 'result' => $result];
    }

    /**
     * Точка расширения для тестов и будущих безопасных инструментов.
     *
     * @return array<string, mixed>
     */
    protected function performTool(AiActionStep $step, Employee $author, AiActionPlan $plan): array
    {
        if (! $this->plans->isExecutableTool((string) $step->tool)) {
            throw new RuntimeException('dangerous_tool_blocked');
        }

        $args = (array) $step->args;
        $title = trim((string) ($args['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 255) {
            throw new RuntimeException('invalid_title');
        }
        $priority = (string) ($args['priority'] ?? 'medium');
        if (! in_array($priority, ['low', 'medium', 'high', 'critical'], true)) {
            throw new RuntimeException('invalid_priority');
        }
        $deadline = isset($args['deadline']) && is_string($args['deadline'])
            && preg_match('/^\d{4}-\d{2}-\d{2}$/', $args['deadline']) === 1
            ? $args['deadline']
            : null;

        $assigneeId = (int) ($args['assignee'] ?? 0) > 0 ? (int) $args['assignee'] : (int) $author->id;
        $assignee = Employee::query()
            ->whereKey($assigneeId)
            ->where('company_id', $plan->company_id)
            ->first();
        if ($assignee === null) {
            throw new RuntimeException('assignee_tenant_mismatch');
        }

        $task = $this->tasks->create($author, [
            'title' => mb_substr($title, 0, 255),
            'description' => isset($args['description']) && is_string($args['description'])
                ? mb_substr($args['description'], 0, 5000)
                : null,
            'deadline' => $deadline,
            'priority' => $priority,
            'type' => 'task',
            'assignees' => [['employee_id' => (int) $assignee->id]],
        ]);

        return [
            'kind' => 'task',
            'task_id' => (int) $task->id,
            'number' => (string) $task->number,
            'url' => route('tasks.show', $task, false),
            'undo' => [
                'kind' => 'delete_task',
                'task_id' => (int) $task->id,
                'url' => route('tasks.show', $task, false),
            ],
        ];
    }

    /** @return array{ok: bool, noop: true, reason: string, step: AiActionStep} */
    private function noop(AiActionStep $step, string $reason): array
    {
        $plan = $step->plan;
        $payload = [
            'reason' => $reason,
            'tool' => (string) $step->tool,
            'args' => $this->plans->redactedArgs((string) $step->tool, (array) $step->args),
        ];
        $this->audit(null, 'ai.action.noop', 'ai_action_step', (int) $step->id, $payload,
            (int) ($plan?->company_id ?? $step->company_id));

        return ['ok' => false, 'noop' => true, 'reason' => $reason, 'step' => $step];
    }

    /**
     * @return array{ok: false, retryable: bool, reason: string, error: string, step: AiActionStep}
     */
    private function fail(
        AiActionStep $step,
        AiActionPlan $plan,
        Employee $author,
        User $approver,
        Throwable $exception,
    ): array {
        $attempts = (int) $step->attempts;
        $terminal = $attempts >= (int) $step->max_attempts;
        $delay = max(1, min(3600, (int) (config('corpms.ai.action_retry_seconds') ?? 30)));

        $step->forceFill([
            'status' => AiActionStepStatus::Failed,
            'last_error' => mb_substr($exception->getMessage(), 0, 500),
            'finished_at' => now(),
            'next_attempt_at' => $terminal ? null : now()->addSeconds($delay),
        ])->save();
        $this->syncPlanStatus($plan);

        $this->audit($author->user, 'ai.action.failed', 'ai_action_step', (int) $step->id, [
            'tool' => (string) $step->tool,
            'attempts' => $attempts,
            'terminal' => $terminal,
            'error' => mb_substr($exception->getMessage(), 0, 300),
            'args' => $this->plans->redactedArgs((string) $step->tool, (array) $step->args),
        ], (int) $plan->company_id);

        if ($terminal) {
            $this->notify($author, $approver, $plan, 'ai.action.failed',
                __('Действие ИИ не выполнено'),
                __('План #:id — шаг :tool исчерпал попытки. Данные не изменены.', [
                    'id' => $plan->id, 'tool' => $step->tool,
                ]));
        }

        return [
            'ok' => false,
            'retryable' => ! $terminal,
            'reason' => 'execution_failed',
            'error' => $exception->getMessage(),
            'step' => $step->fresh(),
        ];
    }

    private function allowed(User $user, string $permission): bool
    {
        return $this->permissions->check($user, $permission);
    }

    /** @param array<string, mixed> $result */
    private function safeResult(array $result): array
    {
        return [
            'kind' => (string) ($result['kind'] ?? ''),
            'task_id' => (int) ($result['task_id'] ?? 0),
            'number' => (string) ($result['number'] ?? ''),
        ];
    }

    private function syncPlanStatus(AiActionPlan $plan): void
    {
        $steps = $plan->steps()->get();
        if ($steps->isEmpty()) {
            return;
        }
        $executable = $steps->filter(static fn (AiActionStep $step): bool => ! in_array($step->status, [
            AiActionStepStatus::Rejected,
            AiActionStepStatus::Cancelled,
            AiActionStepStatus::Expired,
        ], true));

        if ($executable->isNotEmpty() && $executable->every(
            static fn (AiActionStep $step): bool => $step->status === AiActionStepStatus::Succeeded
        )) {
            $plan->forceFill(['status' => AiActionPlanStatus::Completed])->save();

            return;
        }
        // Смешанный исход: один исчерпал попытки — план считается неуспешным,
        // даже если другой шаг уже выполнен. Такой план доступен для ручного
        // восстановления, но уже выполненный шаг повторно не запускается.
        if ($executable->contains(static fn (AiActionStep $step): bool => $step->status === AiActionStepStatus::Failed
                && (int) $step->attempts >= (int) $step->max_attempts)) {
            $plan->forceFill(['status' => AiActionPlanStatus::Failed])->save();
        }
    }

    private function notify(
        Employee $author,
        User $approver,
        AiActionPlan $plan,
        string $type,
        string $title,
        string $body,
    ): void {
        $this->notifications->notify($author, $type, $title, $body, $plan, NotificationService::CHANNEL_APP);

        $approverEmployee = $this->permissions->employee($approver);
        if ($approverEmployee !== null && (int) $approverEmployee->id !== (int) $author->id) {
            $this->notifications->notify($approverEmployee, $type, $title, $body, $plan, NotificationService::CHANNEL_APP);
        }
    }

    /** @param array<string, mixed> $payload */
    private function audit(
        ?User $user,
        string $action,
        string $objectType,
        int $objectId,
        array $payload,
        int $companyId,
    ): void {
        $this->audit->log($user, $action, $objectType, $objectId, null, $payload, null, $companyId);
    }
}
