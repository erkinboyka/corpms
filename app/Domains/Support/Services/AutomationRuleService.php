<?php

declare(strict_types=1);

namespace App\Domains\Support\Services;

use App\Domains\Audit\Services\AuditService;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Tasks\Services\TaskService;
use App\Models\AutomationRule;
use App\Models\AutomationRuleRun;
use App\Models\Employee;
use App\Models\SupportTicket;
use App\Models\User;
use App\Shared\Enums\AutomationAction;
use App\Shared\Enums\AutomationTrigger;
use App\Shared\Enums\SupportTicketEventKind;
use App\Shared\Enums\SupportTicketPriority;
use App\Shared\Enums\SupportTicketStatus;
use App\Shared\Enums\TaskPriority;
use App\Support\TenantGuard;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Настраиваемые автоматизации для тикетов поддержки.
 *
 * Допустимы только внутренние действия: смена приоритета/статуса, назначение,
 * in-app уведомление и задача. Внешняя доставка (email/Telegram) здесь не
 * выполняется; каждая проверка правила пишет журнал запусков и аудит.
 */
final class AutomationRuleService
{
    public function __construct(
        protected AuditService $audit,
        protected NotificationService $notifications,
        protected TaskService $tasks,
    ) {}

    /** @param array<string, mixed> $filters */
    public function rules(int $companyId, array $filters = []): LengthAwarePaginator
    {
        return AutomationRule::query()
            ->where('company_id', $companyId)
            ->when(isset($filters['trigger']) && $filters['trigger'] !== '', static fn ($query) => $query->where('trigger', $filters['trigger']))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->paginate($this->perPage($filters));
    }

    public function find(int $companyId, int $ruleId, ?Employee $me = null): AutomationRule
    {
        $rule = AutomationRule::query()->where('company_id', $companyId)->findOrFail($ruleId);
        if ($me !== null) {
            TenantGuard::ensure($rule, $me);
        }

        return $rule;
    }

    /** @return array<string, mixed> */
    public function presentRule(AutomationRule $rule): array
    {
        return [
            'id' => (int) $rule->id,
            'name' => $rule->name,
            'trigger' => $rule->trigger->value,
            'conditions' => $rule->conditions ?? [],
            'actions' => $rule->actions ?? [],
            'sort_order' => (int) $rule->sort_order,
            'is_active' => (bool) $rule->is_active,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $filters
     * @return array{items: array<int, array<string, mixed>>, meta: array<string, mixed>}
     */
    public function presentRules(int $companyId, array $filters = []): array
    {
        $page = $this->rules($companyId, $filters);

        return [
            'items' => $page->getCollection()->map(fn (AutomationRule $rule): array => $this->presentRule($rule))->all(),
            'meta' => $this->meta($page),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function saveRule(
        int $companyId,
        ?Employee $me,
        ?User $actor,
        array $input,
        ?AutomationRule $rule = null,
    ): AutomationRule {
        if ($rule !== null) {
            TenantGuard::ensure($rule, $me);
        }

        $validated = $this->validate($input, $companyId, $rule);
        $old = $rule === null ? null : $this->presentRule($rule);

        $rule = DB::transaction(static function () use ($companyId, $actor, $validated, $rule): AutomationRule {
            $attributes = [
                'company_id' => $companyId,
                'name' => $validated['name'],
                'trigger' => $validated['trigger'],
                'conditions' => $validated['conditions'],
                'actions' => $validated['actions'],
                'sort_order' => $validated['sort_order'],
                'is_active' => $validated['is_active'],
                'created_by' => $rule?->created_by ?? $actor?->id,
            ];

            if ($rule === null) {
                return AutomationRule::query()->create($attributes);
            }

            $rule->update($attributes);

            return $rule;
        });

        $this->audit->log(
            $actor,
            $old === null ? 'support.automation_rule_created' : 'support.automation_rule_updated',
            'automation_rule',
            (int) $rule->id,
            $old,
            $this->presentRule($rule),
            companyId: $companyId,
        );

        return $rule->load('company');
    }

    public function toggleRule(int $companyId, ?Employee $me, ?User $actor, AutomationRule $rule): AutomationRule
    {
        TenantGuard::ensure($rule, $me);
        $old = $this->presentRule($rule);

        DB::transaction(static function () use ($rule): void {
            $rule->update(['is_active' => ! $rule->is_active]);
        });

        $this->audit->log(
            $actor,
            'support.automation_rule_toggled',
            'automation_rule',
            (int) $rule->id,
            $old,
            $this->presentRule($rule),
            companyId: $companyId,
        );

        return $rule;
    }

    /**
     * Выполняет активные правила для события тикета. Возвращает число применённых правил.
     */
    public function evaluate(int $companyId, string $event, SupportTicket $ticket, ?Employee $actor): int
    {
        if ((int) $ticket->company_id !== $companyId) {
            abort(403, 'Тикет принадлежит другой компании');
        }

        $trigger = match ($event) {
            'ticket_created' => AutomationTrigger::TicketCreated,
            'ticket_status_changed' => AutomationTrigger::TicketStatusChanged,
            default => throw new LogicException('Unknown automation event: '.$event),
        };

        $eventKey = $event.':'.$ticket->id.($trigger === AutomationTrigger::TicketStatusChanged ? ':'.$ticket->status->value : '');
        $rules = AutomationRule::query()
            ->where('company_id', $companyId)
            ->where('trigger', $trigger->value)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $applied = 0;
        foreach ($rules as $rule) {
            $exists = AutomationRuleRun::query()
                ->where('rule_id', $rule->id)
                ->where('event_key', $eventKey)
                ->exists();
            if ($exists) {
                continue;
            }

            $matches = $this->matches($rule, $ticket);
            AutomationRuleRun::query()->create([
                'company_id' => $companyId,
                'rule_id' => $rule->id,
                'ticket_id' => $ticket->id,
                'event_key' => $eventKey,
                'status' => $matches ? 'applied' : 'skipped',
                'details' => [
                    'trigger' => $trigger->value,
                    'conditions' => $rule->conditions ?? [],
                    'matched' => $matches,
                ],
            ]);

            if (! $matches) {
                continue;
            }

            $this->applyActions($rule, $ticket, $companyId, $actor);
            $applied++;
        }

        return $applied;
    }

    public function runs(int $companyId, SupportTicket $ticket): array
    {
        return AutomationRuleRun::query()
            ->where('company_id', $companyId)
            ->where('ticket_id', $ticket->id)
            ->with('rule')
            ->orderBy('id')
            ->get()
            ->map(static fn (AutomationRuleRun $run): array => [
                'id' => (int) $run->id,
                'rule' => $run->rule?->name,
                'status' => $run->status,
                'event_key' => $run->event_key,
                'details' => $run->details ?? [],
            ])->all();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validate(array $input, int $companyId, ?AutomationRule $rule): array
    {
        $required = $rule === null ? 'required' : 'sometimes';
        $validated = Validator::make($input, [
            'name' => [$required, 'string', 'max:120'],
            'trigger' => [$required, Rule::enum(AutomationTrigger::class)],
            'conditions' => ['sometimes', 'array'],
            'actions' => [$required, 'array', 'min:1'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'is_active' => ['sometimes', 'nullable', 'boolean'],
        ])->validate();

        $name = (string) ($validated['name'] ?? $rule?->name ?? '');
        $exists = AutomationRule::query()
            ->where('company_id', $companyId)
            ->where('name', $name)
            ->when($rule !== null, static fn ($query) => $query->whereKeyNot($rule->id))
            ->exists();
        if ($exists) {
            throw ValidationException::withMessages(['name' => __('Правило с таким названием уже существует')]);
        }

        $conditions = $validated['conditions'] ?? $rule?->conditions ?? [];
        $actions = $validated['actions'] ?? $rule?->actions ?? [];
        if (! is_array($conditions) || ! is_array($actions)) {
            throw ValidationException::withMessages(['conditions' => __('Некорректные условия правила')]);
        }

        $this->validateConditions($conditions);
        $this->validateActions($actions);

        return [
            'name' => $name,
            'trigger' => (string) ($validated['trigger'] ?? $rule?->trigger?->value),
            'conditions' => $conditions,
            'actions' => $actions,
            'sort_order' => (int) ($validated['sort_order'] ?? $rule?->sort_order ?? 0),
            'is_active' => (bool) ($validated['is_active'] ?? $rule?->is_active ?? true),
        ];
    }

    /** @param array<mixed> $conditions */
    private function validateConditions(array $conditions): void
    {
        $allowed = ['priority', 'status', 'channel', 'client_id'];
        foreach ($conditions as $key => $value) {
            if (! in_array($key, $allowed, true)) {
                throw ValidationException::withMessages(['conditions' => __('Неподдерживаемое условие: :key', ['key' => $key])]);
            }

            if ($key === 'client_id' && (! is_int($value) || $value < 1)) {
                throw ValidationException::withMessages(['conditions' => __('Некорректный клиент в условии')]);
            }
            if ($key !== 'client_id' && (! is_string($value) || $value === '')) {
                throw ValidationException::withMessages(['conditions' => __('Некорректное значение условия')]);
            }
        }
    }

    /** @param array<mixed> $actions */
    private function validateActions(array $actions): void
    {
        foreach ($actions as $action) {
            if (! is_array($action) || ! isset($action['type']) || ! is_string($action['type'])) {
                throw ValidationException::withMessages(['actions' => __('Некорректное действие правила')]);
            }
            if (AutomationAction::tryFrom($action['type']) === null) {
                throw ValidationException::withMessages(['actions' => __('Неподдерживаемое действие: :type', ['type' => $action['type']])]);
            }

            $value = $action['value'] ?? null;
            if ($action['type'] === AutomationAction::SetPriority->value
                && (! is_string($value) || SupportTicketPriority::tryFrom($value) === null)) {
                throw ValidationException::withMessages(['actions' => __('Некорректный приоритет действия')]);
            }
            if ($action['type'] === AutomationAction::SetStatus->value
                && (! is_string($value) || SupportTicketStatus::tryFrom($value) === null)) {
                throw ValidationException::withMessages(['actions' => __('Некорректный статус действия')]);
            }
            if ($action['type'] === AutomationAction::AssignTo->value && $value !== null && (! is_int($value) || $value < 1)) {
                throw ValidationException::withMessages(['actions' => __('Некорректный сотрудник действия')]);
            }
            if ($action['type'] === AutomationAction::Notify->value
                && (! is_array($value) || array_filter($value, static fn ($id): bool => ! is_int($id) || $id < 1) !== [])) {
                throw ValidationException::withMessages(['actions' => __('Некорректные получатели уведомления')]);
            }
            if ($action['type'] === AutomationAction::CreateTask->value
                && (! is_array($value) || ! isset($value['title']) || ! is_string($value['title']) || $value['title'] === '')) {
                throw ValidationException::withMessages(['actions' => __('У задачи должно быть название')]);
            }
        }
    }

    private function matches(AutomationRule $rule, SupportTicket $ticket): bool
    {
        foreach ($rule->conditions ?? [] as $key => $expected) {
            $actual = match ($key) {
                'priority' => $ticket->priority->value,
                'status' => $ticket->status->value,
                'channel' => $ticket->channel->value,
                'client_id' => $ticket->client_id === null ? null : (int) $ticket->client_id,
                default => null,
            };

            if ($actual === null || (string) $actual !== (string) $expected) {
                return false;
            }
        }

        return true;
    }

    private function applyActions(AutomationRule $rule, SupportTicket $ticket, int $companyId, ?Employee $actor): void
    {
        $applied = [];

        foreach ($rule->actions ?? [] as $action) {
            $type = AutomationAction::from($action['type']);
            $value = $action['value'] ?? null;

            if ($type === AutomationAction::SetPriority && is_string($value)) {
                $priority = SupportTicketPriority::from($value);
                $ticket->update([
                    'priority' => $priority->value,
                    'sla_hours' => $priority->slaHours(),
                    'sla_due_at' => now()->addHours($priority->slaHours()),
                ]);
                $applied[] = 'set_priority:'.$value;
                $this->event($ticket, SupportTicketEventKind::PriorityChanged, $actor, ['priority' => $value]);
            } elseif ($type === AutomationAction::SetStatus && is_string($value)) {
                $status = SupportTicketStatus::from($value);
                if (! $ticket->status->canTransitionTo($status)) {
                    continue;
                }
                $ticket->update($this->statusAttributes($status));
                $applied[] = 'set_status:'.$value;
                $this->event($ticket, SupportTicketEventKind::StatusChanged, $actor, ['status' => $value]);
            } elseif ($type === AutomationAction::AssignTo && is_int($value)) {
                $employee = Employee::query()->where('company_id', $companyId)->where('id', $value)->first();
                if ($employee === null) {
                    continue;
                }
                $ticket->update(['assignee_id' => $employee->id]);
                $applied[] = 'assign_to:'.$employee->id;
                $this->event($ticket, SupportTicketEventKind::Assigned, $actor, ['assignee_id' => $employee->id]);
            } elseif ($type === AutomationAction::Notify && is_array($value)) {
                $employees = Employee::query()->where('company_id', $companyId)->whereIn('id', $value)->get();
                foreach ($employees as $employee) {
                    $this->notifications->notify(
                        $employee,
                        'support.automation',
                        __('Автоматизация: :name', ['name' => $rule->name]),
                        $ticket->subject,
                        $ticket,
                    );
                }
                $applied[] = 'notify:'.$employees->count();
            } elseif ($type === AutomationAction::CreateTask && is_array($value) && $actor !== null) {
                $employeeIds = Employee::query()
                    ->where('company_id', $companyId)
                    ->whereIn('id', is_array($value['employee_ids'] ?? null) ? $value['employee_ids'] : [])
                    ->pluck('id')
                    ->all();
                $priority = is_string($value['priority'] ?? null) && TaskPriority::tryFrom($value['priority']) !== null
                    ? $value['priority']
                    : TaskPriority::Medium->value;
                $task = $this->tasks->create($actor, [
                    'title' => (string) $value['title'],
                    'description' => __('Создано правилом :name по тикету :number', ['name' => $rule->name, 'number' => $ticket->number]),
                    'priority' => $priority,
                    'assignees' => $employeeIds === [] ? [] : [['employee_ids' => $employeeIds]],
                ]);
                $applied[] = 'create_task:'.$task->id;
            }
        }

        if ($applied === []) {
            return;
        }

        $this->event($ticket, SupportTicketEventKind::AutomationApplied, $actor, [
            'rule_id' => $rule->id,
            'rule' => $rule->name,
            'actions' => $applied,
        ]);
        $this->audit->log(
            $actor?->user()->first(),
            'support.automation_applied',
            'support_ticket',
            (int) $ticket->id,
            null,
            ['rule' => $rule->name, 'actions' => $applied],
            companyId: $companyId,
        );
    }

    /** @return array<string, mixed> */
    private function statusAttributes(SupportTicketStatus $status): array
    {
        $now = now();
        $attributes = ['status' => $status->value];
        if ($status === SupportTicketStatus::Resolved) {
            $attributes['resolved_at'] = $now;
        }
        if ($status === SupportTicketStatus::Closed) {
            $attributes['closed_at'] = $now;
        }

        return $attributes;
    }

    /** @param array<string, mixed> $payload */
    private function event(SupportTicket $ticket, SupportTicketEventKind $kind, ?Employee $actor, array $payload): void
    {
        $ticket->events()->create([
            'company_id' => $ticket->company_id,
            'kind' => $kind->value,
            'payload' => $payload,
            'actor_id' => $actor?->id,
        ]);
    }

    /** @param array<string, mixed> $filters */
    private function perPage(array $filters): int
    {
        return max(1, min(100, isset($filters['per_page']) ? (int) $filters['per_page'] : 25));
    }

    /** @param LengthAwarePaginator<AutomationRule> $page */
    private function meta(LengthAwarePaginator $page): array
    {
        return [
            'current_page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'last_page' => $page->lastPage(),
        ];
    }
}
