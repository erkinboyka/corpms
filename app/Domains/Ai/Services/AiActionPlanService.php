<?php

declare(strict_types=1);

namespace App\Domains\Ai\Services;

use App\Domains\Ai\Jobs\ExecuteAiActionStep;
use App\Domains\Audit\Services\AuditService;
use App\Domains\Notifications\Services\NotificationService;
use App\Models\AiActionApproval;
use App\Models\AiActionPlan;
use App\Models\AiActionStep;
use App\Models\Employee;
use App\Models\User;
use App\Shared\Enums\AiActionDecision;
use App\Shared\Enums\AiActionPlanStatus;
use App\Shared\Enums\AiActionStepStatus;
use App\Support\AuditArgumentRedactor;
use App\Support\PermissionService;
use App\Support\TenantGuard;
use Illuminate\Support\Facades\DB;

/**
 * Жизненный цикл плана действий ИИ: черновик → отправка → явное решение →
 * постановка шага в очередь. Сервис NEVER меняет бизнес-объекты: единственная
 * запись на черновике — сам план и его шаги. Исполнение делает AiActionExecutor
 * только после согласования и повторной проверки прав.
 */
class AiActionPlanService
{
    /** Явно запрещённые инструменты: деньги, подписи, доставка, CRM, webhooks. */
    public const DANGEROUS_TOOLS = [
        'sign_document', 'send_email', 'send_telegram', 'create_payment', 'pay_invoice',
        'crm_update', 'crm_deal_update', 'webhook', 'emit_webhook', 'update_widget', 'set_filter',
    ];

    public function __construct(
        protected PermissionService $permissions,
        protected AuditService $audit,
        protected AuditArgumentRedactor $redactor,
        protected NotificationService $notifications,
        protected AiToolRegistry $tools,
        protected AiPolicyEngine $policy,
        protected AiContextBuilder $contextBuilder,
    ) {}

    /**
     *Превращает блоки локального черновика Bumi в план без бизнес-мутаций.
     * Исполняемый шаг создаётся только для task_draft; заявки, подписи,
     * документы и файлы остаются обычными черновиками существующего UI.
     *
     * @param  array<int, array<string, mixed>>  $blocks
     * @return array{plan: AiActionPlan, steps: array<int, AiActionStep>}|null
     */
    public function createFromBlocks(Employee $author, array $blocks, string $question = '', string $source = 'panel'): ?array
    {
        if (! $this->allowed($author->user, 'analytics.ai.use')) {
            return null;
        }

        $definitions = [];
        foreach ($blocks as $block) {
            $definition = $this->stepDefinition($author, $block);
            if ($definition !== null) {
                $definitions[] = $definition;
            }
        }
        if ($definitions === []) {
            return null;
        }

        $companyId = (int) $author->company_id;
        $ttl = max(1, min(1440, (int) (config('corpms.ai.action_ttl_minutes') ?? 60)));

        return DB::transaction(function () use ($author, $companyId, $definitions, $blocks, $question, $source, $ttl): array {
            $plan = AiActionPlan::query()->create([
                'company_id' => $companyId,
                'employee_id' => $author->id,
                'user_id' => $author->user_id,
                'status' => AiActionPlanStatus::Draft,
                'source' => $source,
                'question' => mb_substr($question, 0, 2000),
                'summary' => count($definitions) === 1
                    ? mb_substr((string) ($definitions[0]['args']['title'] ?? ''), 0, 255)
                    : __('Черновик действий ИИ (:count)', ['count' => count($definitions)]),
                'expires_at' => now()->addMinutes($ttl),
                'meta' => ['block_count' => count($blocks)],
            ]);

            $steps = [];
            foreach ($definitions as $definition) {
                $step = AiActionStep::query()->create([
                    'company_id' => $companyId,
                    'plan_id' => $plan->id,
                    'tool' => $definition['tool'],
                    'permission' => $definition['permission'],
                    'args' => $definition['args'],
                    'fingerprint' => '',
                    'status' => AiActionStepStatus::Draft,
                    'max_attempts' => 3,
                ]);
                $step->forceFill([
                    'fingerprint' => $this->expectedFingerprint($step),
                ])->save();
                $steps[] = $step;
            }

            $this->audit(
                $author->user,
                'ai.action.plan_created',
                'ai_action_plan',
                (int) $plan->id,
                [
                    'source' => $source,
                    'steps' => array_map(static fn (AiActionStep $step): string => $step->tool, $steps),
                    'args' => $this->redactedArgs('create_task', $definitions[0]['args']),
                ],
                $companyId,
            );

            return ['plan' => $plan, 'steps' => $steps];
        });
    }

    /**
     * Добавляет к ответу Bumi ссылку на согласование, не меняя локальный контракт
     * блоков. На верхнем уровне ответа — action_plan_id / approval_url.
     *
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     */
    public function decorateDraft(Employee $author, array $draft, string $question = '', string $source = 'panel'): array
    {
        $blocks = is_array($draft['blocks'] ?? null) ? array_values($draft['blocks']) : [];
        $created = $this->createFromBlocks($author, $blocks, $question, $source);

        if ($created === null) {
            return $draft;
        }

        $url = route('ai.actions.show', $created['plan']);
        $draft['action_plan_id'] = (int) $created['plan']->id;
        $draft['approval_url'] = $url;
        $draft['action_plan_status'] = AiActionPlanStatus::Draft->value;
        $blocks[] = [
            'type' => 'actions',
            'context' => __('Черновик плана действий — создано только описание, запись в систему не выполнена'),
            'items' => [[
                'label' => __('Открыть план согласования'),
                'url' => $url,
                'icon' => 'ti-checkbox',
            ]],
        ];
        $draft['blocks'] = $blocks;

        return $draft;
    }

    /** @return array{ok: bool, noop?: bool, reason?: string, plan: AiActionPlan} */
    public function submit(AiActionPlan $plan, ?User $actor = null): array
    {
        $actor ??= auth()->user();
        $denied = $this->assertActor($actor, $plan, authorOnly: true);
        if ($denied !== null) {
            return $this->no($plan, $denied);
        }

        if ($this->expireIfNeeded($plan)) {
            return $this->no($plan, 'expired');
        }

        if ($plan->status === AiActionPlanStatus::Pending || $plan->status === AiActionPlanStatus::Approved) {
            return ['ok' => true, 'noop' => true, 'reason' => 'already_submitted', 'plan' => $plan];
        }
        if ($plan->status !== AiActionPlanStatus::Draft) {
            return $this->no($plan, 'invalid_transition');
        }

        $pending = $plan->steps()->where('status', AiActionStepStatus::Draft->value)->get();
        if ($pending->isEmpty()) {
            return $this->no($plan, 'no_executable_steps');
        }
        foreach ($pending as $step) {
            if (! $this->allowed($actor, $this->permissionFor($step->tool) ?? '')) {
                return $this->no($plan, 'forbidden_tool');
            }
        }

        DB::transaction(function () use ($plan, $pending, $actor): void {
            $plan->forceFill([
                'status' => AiActionPlanStatus::Pending,
                'submitted_at' => now(),
            ])->save();
            foreach ($pending as $step) {
                $step->forceFill(['status' => AiActionStepStatus::Pending])->save();
            }
            $this->audit($this->actorUser($actor), 'ai.action.submitted', 'ai_action_plan', (int) $plan->id,
                ['steps' => $pending->pluck('id')->all()], (int) $plan->company_id);
        });

        return ['ok' => true, 'plan' => $plan->fresh()];
    }

    /** @return array{ok: bool, noop?: bool, reason?: string, plan: AiActionPlan} */
    public function approve(AiActionPlan $plan, ?User $actor = null, ?string $reason = null): array
    {
        $actor ??= auth()->user();
        $denied = $this->assertActor($actor, $plan, approverMustDiffer: true);
        if ($denied !== null) {
            return $this->no($plan, $denied);
        }

        if ($plan->status === AiActionPlanStatus::Approved) {
            return ['ok' => true, 'noop' => true, 'reason' => 'already_approved', 'plan' => $plan];
        }
        if ($this->expireIfNeeded($plan)) {
            return $this->no($plan, 'expired');
        }
        if ($plan->status !== AiActionPlanStatus::Pending) {
            return $this->no($plan, 'invalid_transition');
        }

        $decidedAt = now()->toIso8601String();
        $approvedSteps = [];

        DB::transaction(function () use ($plan, $actor, $reason, $decidedAt, &$approvedSteps): void {
            foreach ($plan->steps()->where('status', AiActionStepStatus::Pending->value)->get() as $step) {
                $permission = $this->permissionFor($step->tool);
                if ($permission === null || ! $this->allowed($actor, $permission)) {
                    $this->audit($actor, 'ai.action.denied', 'ai_action_step', (int) $step->id,
                        ['reason' => 'forbidden_tool', 'tool' => $step->tool], (int) $plan->company_id);

                    continue;
                }

                $fingerprint = $this->expectedFingerprint($step);
                if (! hash_equals((string) $step->fingerprint, $fingerprint)) {
                    $this->audit($actor, 'ai.action.fingerprint_mismatch', 'ai_action_step', (int) $step->id,
                        ['tool' => $step->tool], (int) $plan->company_id);

                    continue;
                }

                $key = AiActionFingerprint::idempotencyKey(
                    (int) $plan->company_id,
                    (int) $plan->id,
                    (int) $step->id,
                    (string) $step->tool,
                    (array) $step->args,
                    (int) $actor->id,
                    $decidedAt,
                );
                $approval = AiActionApproval::query()->firstOrCreate([
                    'idempotency_key' => $key,
                ], [
                    'company_id' => (int) $plan->company_id,
                    'plan_id' => (int) $plan->id,
                    'step_id' => (int) $step->id,
                    'decision' => AiActionDecision::Approved,
                    'decided_by' => (int) $actor->id,
                    'decided_at' => $decidedAt,
                    'fingerprint' => $fingerprint,
                    'reason' => $reason,
                ]);

                if (! $approval->wasRecentlyCreated) {
                    continue; // точное повторное согласование — ничего не пишем второй раз
                }

                $step->forceFill([
                    'status' => AiActionStepStatus::Approved,
                    'fingerprint' => $fingerprint,
                    'idempotency_key' => $key,
                    'approved_by' => (int) $actor->id,
                    'approved_at' => $decidedAt,
                ])->save();
                $approvedSteps[] = (int) $step->id;
            }

            if ($approvedSteps !== []) {
                $plan->forceFill([
                    'status' => AiActionPlanStatus::Approved,
                    'decided_at' => $decidedAt,
                    'meta' => array_merge((array) ($plan->meta ?? []), ['approved_by' => (int) $actor->id]),
                ])->save();
            }

            $this->audit($actor, $approvedSteps === [] ? 'ai.action.rejected' : 'ai.action.approved',
                'ai_action_plan', (int) $plan->id, [
                    'steps' => $approvedSteps,
                    'reason' => $reason,
                    'args' => $this->redactedArgsForPlan($plan),
                ], (int) $plan->company_id);
        });

        if ($approvedSteps === []) {
            $this->notifyAuthor($plan, 'ai.action.rejected', __('План действий не согласован'),
                __('План #:id — согласование не дало ни одного безопасного шага.', ['id' => $plan->id]));

            return $this->no($plan, 'nothing_approved');
        }

        $this->notifyAuthor($plan, 'ai.action.approved', __('План действий согласован'),
            __('План #:id согласован. Безопасные шаги поставлены в очередь.', ['id' => $plan->id]));

        foreach ($approvedSteps as $stepId) {
            DB::afterCommit(static function () use ($stepId): void {
                ExecuteAiActionStep::dispatch($stepId)->onQueue('ai-actions');
            });
        }

        return ['ok' => true, 'plan' => $plan->fresh()];
    }

    /** @return array{ok: bool, noop?: bool, reason?: string, plan: AiActionPlan} */
    public function reject(AiActionPlan $plan, ?User $actor = null, ?string $reason = null): array
    {
        $actor ??= auth()->user();
        $denied = $this->assertActor($actor, $plan, approverMustDiffer: true);
        if ($denied !== null) {
            return $this->no($plan, $denied);
        }

        if ($plan->status === AiActionPlanStatus::Rejected) {
            return ['ok' => true, 'noop' => true, 'reason' => 'already_rejected', 'plan' => $plan];
        }
        if ($plan->status === AiActionPlanStatus::Approved || $plan->status === AiActionPlanStatus::Completed) {
            return $this->no($plan, 'already_decided');
        }
        if (! in_array($plan->status, [AiActionPlanStatus::Draft, AiActionPlanStatus::Pending, AiActionPlanStatus::Failed], true)) {
            return $this->no($plan, 'invalid_transition');
        }

        $decidedAt = now()->toIso8601String();
        $rejectedSteps = [];

        DB::transaction(function () use ($plan, $actor, $reason, $decidedAt, &$rejectedSteps): void {
            foreach ($plan->steps()->whereIn('status', [
                AiActionStepStatus::Draft->value, AiActionStepStatus::Pending->value, AiActionStepStatus::Failed->value,
            ])->get() as $step) {
                $key = AiActionFingerprint::idempotencyKey(
                    (int) $plan->company_id,
                    (int) $plan->id,
                    (int) $step->id,
                    (string) $step->tool,
                    (array) $step->args,
                    (int) $actor->id,
                    $decidedAt,
                );
                $approval = AiActionApproval::query()->firstOrCreate([
                    'idempotency_key' => $key,
                ], [
                    'company_id' => (int) $plan->company_id,
                    'plan_id' => (int) $plan->id,
                    'step_id' => (int) $step->id,
                    'decision' => AiActionDecision::Rejected,
                    'decided_by' => (int) $actor->id,
                    'decided_at' => $decidedAt,
                    'fingerprint' => (string) $step->fingerprint,
                    'reason' => $reason,
                ]);
                if ($approval->wasRecentlyCreated) {
                    $step->forceFill(['status' => AiActionStepStatus::Rejected])->save();
                    $rejectedSteps[] = (int) $step->id;
                }
            }

            $plan->forceFill([
                'status' => AiActionPlanStatus::Rejected,
                'decided_at' => $decidedAt,
                'meta' => array_merge((array) ($plan->meta ?? []), ['rejected_by' => (int) $actor->id]),
            ])->save();

            $this->audit($actor, 'ai.action.rejected', 'ai_action_plan', (int) $plan->id,
                ['steps' => $rejectedSteps, 'reason' => $reason], (int) $plan->company_id);
        });

        $this->notifyAuthor($plan, 'ai.action.rejected', __('План действий отклонён'),
            __('План #:id отклонён. Запись в систему не выполнена.', ['id' => $plan->id]));

        return ['ok' => true, 'plan' => $plan->fresh()];
    }

    /** @return array{ok: bool, noop?: bool, reason?: string, plan: AiActionPlan} */
    public function cancel(AiActionPlan $plan, ?User $actor = null): array
    {
        $actor ??= auth()->user();
        $denied = $this->assertActor($actor, $plan);
        if ($denied !== null) {
            return $this->no($plan, $denied);
        }

        if ($plan->status === AiActionPlanStatus::Cancelled) {
            return ['ok' => true, 'noop' => true, 'reason' => 'already_cancelled', 'plan' => $plan];
        }
        if (in_array($plan->status, [AiActionPlanStatus::Completed, AiActionPlanStatus::Expired, AiActionPlanStatus::Rejected], true)) {
            return $this->no($plan, 'invalid_transition');
        }

        DB::transaction(function () use ($plan, $actor): void {
            foreach ($plan->steps()->whereNotIn('status', [
                AiActionStepStatus::Succeeded->value, AiActionStepStatus::Rejected->value,
            ])->get() as $step) {
                $step->forceFill(['status' => AiActionStepStatus::Cancelled])->save();
            }
            $plan->forceFill(['status' => AiActionPlanStatus::Cancelled])->save();
            $this->audit($actor, 'ai.action.cancelled', 'ai_action_plan', (int) $plan->id,
                [], (int) $plan->company_id);
        });

        return ['ok' => true, 'plan' => $plan->fresh()];
    }

    /** @return array{ok: bool, noop?: bool, reason?: string, step: AiActionStep} */
    public function retryStep(AiActionStep $step, ?User $actor = null): array
    {
        $actor ??= auth()->user();
        $plan = $step->plan()->firstOrFail();
        $denied = $this->assertActor($actor, $plan);
        if ($denied !== null || (int) $step->company_id !== (int) $plan->company_id) {
            return ['ok' => false, 'reason' => $denied ?? 'tenant_mismatch', 'step' => $step];
        }

        if ($step->status === AiActionStepStatus::Succeeded) {
            return ['ok' => true, 'noop' => true, 'reason' => 'already_succeeded', 'step' => $step];
        }
        if ($step->status !== AiActionStepStatus::Failed || (int) $step->attempts >= (int) $step->max_attempts) {
            return ['ok' => false, 'reason' => 'not_retryable', 'step' => $step];
        }
        if ($plan->status !== AiActionPlanStatus::Approved && $plan->status !== AiActionPlanStatus::Failed) {
            return ['ok' => false, 'reason' => 'not_approved', 'step' => $step];
        }
        if ($this->expireIfNeeded($plan)) {
            return ['ok' => false, 'reason' => 'expired', 'step' => $step];
        }
        $permission = $this->permissionFor($step->tool);
        if ($permission === null || ! $this->allowed($actor, $permission)) {
            return ['ok' => false, 'reason' => 'forbidden_tool', 'step' => $step];
        }

        $step->forceFill([
            'status' => AiActionStepStatus::Queued,
            'next_attempt_at' => null,
            'queued_at' => now(),
        ])->save();
        $this->audit($actor, 'ai.action.retry_requested', 'ai_action_step', (int) $step->id,
            ['tool' => $step->tool, 'attempts' => (int) $step->attempts], (int) $plan->company_id);

        DB::afterCommit(static function () use ($step): void {
            ExecuteAiActionStep::dispatch((int) $step->id)->onQueue('ai-actions');
        });

        return ['ok' => true, 'step' => $step->fresh()];
    }

    /** Expected fingerprint is always derived from the stored, immutable tool arguments. */
    public function expectedFingerprint(AiActionStep $step): string
    {
        $planId = (int) $step->plan_id;
        $companyId = (int) ($step->company_id ?: ($step->plan?->company_id ?? 0));

        return AiActionFingerprint::forStep(
            $companyId,
            $planId,
            (int) $step->id,
            (string) $step->tool,
            (array) $step->args,
        );
    }

    public function permissionFor(string $tool): ?string
    {
        $permission = $this->tools->contract($tool)['permission'] ?? null;

        return is_string($permission) && $permission !== '' ? $permission : null;
    }

    public function isExecutableTool(string $tool): bool
    {
        $contract = $this->tools->contract($tool);

        return $contract !== null
            && ($contract['confirmation'] ?? null) === 'action_plan'
            && ($contract['idempotency'] ?? null) === 'required'
            && ! in_array($tool, self::DANGEROUS_TOOLS, true);
    }

    /** @param array<string, mixed> $args */
    public function redactedArgs(string $tool, array $args): array
    {
        $allowed = array_keys($this->toolSchema()[$tool] ?? []);

        return $this->redactor->redact($args, $allowed);
    }

    /** @return array<string, array<string, mixed>> */
    public function toolSchema(): array
    {
        return [
            'create_task' => [
                'title' => 'string',
                'description' => 'string',
                'deadline' => 'string',
                'priority' => 'string',
                'assignee' => 'integer',
            ],
        ];
    }

    /** @return array{ok: bool, noop?: bool, reason?: string, plan: AiActionPlan} */
    private function no(AiActionPlan $plan, string $reason): array
    {
        return ['ok' => false, 'noop' => true, 'reason' => $reason, 'plan' => $plan];
    }

    /**
     * Единая точка server-side решений: tenant + AI-доступ + право инструмента
     * + разделение автора и согласующего. Права перепроверяются на каждом вызове.
     */
    private function assertActor(
        ?User $actor,
        AiActionPlan $plan,
        bool $authorOnly = false,
        bool $approverMustDiffer = false,
    ): ?string {
        if ($actor === null) {
            return 'unauthenticated';
        }
        $employee = $this->permissions->employee($actor);
        if ($employee === null || ! TenantGuard::owns($employee, $plan)) {
            return 'tenant_mismatch';
        }
        if (! $this->allowed($actor, 'analytics.ai.use')) {
            return 'forbidden';
        }

        foreach ($plan->steps as $step) {
            // Завершённые шаги не требуют текущего права: их уже нельзя
            // перезапустить, а отмена/отклонение плана остаётся доступной.
            if (in_array($step->status, [
                AiActionStepStatus::Succeeded,
                AiActionStepStatus::Rejected,
                AiActionStepStatus::Cancelled,
                AiActionStepStatus::Expired,
            ], true)) {
                continue;
            }
            $permission = $this->permissionFor((string) $step->tool);
            if ($permission === null || ! $this->allowed($actor, $permission)) {
                return 'forbidden_tool';
            }
        }

        if ($authorOnly && (int) $employee->id !== (int) $plan->employee_id) {
            return 'author_only';
        }
        if ($approverMustDiffer && (int) $employee->id === (int) $plan->employee_id) {
            return 'approver_must_differ';
        }

        return null;
    }

    private function allowed(?User $actor, string $permission): bool
    {
        return $actor !== null && $permission !== '' && $this->permissions->check($actor, $permission);
    }

    private function actorUser(?User $actor): ?User
    {
        return $actor;
    }

    /** @param array<string, mixed> $block */
    private function stepDefinition(Employee $author, array $block): ?array
    {
        if (($block['type'] ?? null) !== 'task_draft') {
            return null;
        }

        $title = trim((string) ($block['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 255) {
            return null;
        }

        $args = [
            'title' => mb_substr($title, 0, 255),
            'description' => isset($block['description']) && is_string($block['description'])
                ? mb_substr($block['description'], 0, 5000)
                : null,
            'deadline' => isset($block['deadline']) && is_string($block['deadline']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $block['deadline'])
                ? $block['deadline']
                : null,
            'priority' => in_array((string) ($block['priority'] ?? ''), ['low', 'medium', 'high', 'critical'], true)
                ? (string) $block['priority']
                : 'medium',
            'assignee' => null,
        ];

        $assigneeId = isset($block['assignee']) ? (int) $block['assignee'] : null;
        if ($assigneeId !== null && $assigneeId > 0) {
            $exists = Employee::query()
                ->whereKey($assigneeId)
                ->where('company_id', $author->company_id)
                ->exists();
            $args['assignee'] = $exists ? $assigneeId : null;
        }

        $tool = 'create_task';
        $contract = $this->tools->contract($tool);
        if ($contract === null || ! $this->policy->decide($this->contextBuilder->build($author, 'ai.action_plan'), $author, $contract)->allowed) {
            return null;
        }

        return [
            'tool' => $tool,
            'permission' => $this->permissionFor($tool),
            'args' => $args,
        ];
    }

    private function expireIfNeeded(AiActionPlan $plan): bool
    {
        if ($plan->expires_at === null || $plan->expires_at->isFuture()) {
            return false;
        }
        if ($plan->status === AiActionPlanStatus::Expired) {
            return true;
        }

        DB::transaction(function () use ($plan): void {
            foreach ($plan->steps()->whereIn('status', [
                AiActionStepStatus::Draft->value, AiActionStepStatus::Pending->value,
                AiActionStepStatus::Approved->value, AiActionStepStatus::Queued->value,
            ])->get() as $step) {
                $step->forceFill(['status' => AiActionStepStatus::Expired])->save();
            }
            $plan->forceFill(['status' => AiActionPlanStatus::Expired])->save();
            $this->audit(null, 'ai.action.expired', 'ai_action_plan', (int) $plan->id,
                [], (int) $plan->company_id);
        });

        return true;
    }

    private function notifyAuthor(AiActionPlan $plan, string $type, string $title, string $body): void
    {
        $author = Employee::query()->find($plan->employee_id);
        if ($author instanceof Employee) {
            $this->notifications->notify($author, $type, $title, $body, $plan, NotificationService::CHANNEL_APP);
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
        if (isset($payload['args']) && is_array($payload['args'])) {
            $tool = (string) ($payload['tool'] ?? 'create_task');
            $payload['args'] = $this->redactedArgs($tool, $payload['args']);
        }
        $this->audit->log($user, $action, $objectType, $objectId, null, $payload, null, $companyId);
    }

    /** @return array<string, mixed> */
    private function redactedArgsForPlan(AiActionPlan $plan): array
    {
        $step = $plan->steps()->first();

        return $step === null ? [] : $this->redactedArgs((string) $step->tool, (array) $step->args);
    }
}
