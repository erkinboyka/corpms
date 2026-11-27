<?php

declare(strict_types=1);

namespace App\Domains\Support\Services;

use App\Domains\Analytics\Services\AnalyticsService;
use App\Domains\Audit\Services\AuditService;
use App\Domains\Notifications\Services\NotificationService;
use App\Models\Company;
use App\Models\Employee;
use App\Models\SupportTicket;
use App\Models\SupportTicketEvent;
use App\Models\SupportTicketMessage;
use App\Models\User;
use App\Shared\Enums\SupportTicketChannel;
use App\Shared\Enums\SupportTicketEventKind;
use App\Shared\Enums\SupportTicketPriority;
use App\Shared\Enums\SupportTicketStatus;
use App\Support\NumberGenerator;
use App\Support\PermissionService;
use App\Support\TenantGuard;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Helpdesk: тикеты, SLA, история и внутренние уведомления.
 *
 * Все выборки ограничены компанией и scope права support.view. Мутации
 * проверяют tenant-связи, пишут аудит и при необходимости запускают
 * настраиваемые автоматизации. Реальная доставка email/Telegram не выполняется.
 */
final class SupportTicketService
{
    public function __construct(
        protected AuditService $audit,
        protected NotificationService $notifications,
        protected NumberGenerator $numbers,
        protected AutomationRuleService $automation,
        protected AnalyticsService $analytics,
        protected PermissionService $permissions,
    ) {}

    /** @param array<string, mixed> $filters @return array<string, mixed> */
    public function forUser(User $user, int $companyId, array $filters = []): array
    {
        $scope = $this->permissions->can($user, 'support.view');
        if ($scope === false) {
            throw ValidationException::withMessages(['permission' => __('Недостаточно прав для просмотра тикетов')]);
        }
        $employees = $this->analytics->accessibleEmployees($user, 'support.view')['employees'];

        return $this->forScope($companyId, $employees, $scope->value, $filters);
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @param  array<string, mixed>  $filters
     * @return array{items: array<int, array<string, mixed>>, meta: array<string, mixed>}
     */
    public function forScope(int $companyId, Collection $employees, string $scope, array $filters = []): array
    {
        return $this->presentTickets($companyId, $employees, $scope, $filters);
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @param  array<string, mixed>  $filters
     */
    public function tickets(int $companyId, Collection $employees, string $scope, array $filters = []): LengthAwarePaginator
    {
        $query = SupportTicket::query()
            ->where('company_id', $companyId)
            ->with(['client', 'assignee']);

        if ($scope !== 'company') {
            $employeeIds = $employees->pluck('id')->map(static fn ($id): int => (int) $id)->filter()->values()->all();
            $userIds = $employees->pluck('user_id')->map(static fn ($id): int => (int) $id)->filter()->values()->all();
            if ($employeeIds === [] && $userIds === []) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where(static function (Builder $query) use ($employeeIds, $userIds): void {
                    if ($employeeIds !== []) {
                        $query->whereIn('assignee_id', $employeeIds);
                    } else {
                        $query->whereRaw('1 = 0');
                    }
                    if ($userIds !== []) {
                        $query->orWhereIn('created_by', $userIds);
                    }
                });
            }
        }

        if (isset($filters['status']) && $filters['status'] !== '' && $filters['status'] !== 'all') {
            if ($filters['status'] === 'open') {
                $query->open();
            } else {
                $query->where('status', $filters['status']);
            }
        }
        if (isset($filters['priority']) && $filters['priority'] !== '' && $filters['priority'] !== 'all') {
            $query->where('priority', $filters['priority']);
        }
        if (isset($filters['assignee_id']) && $filters['assignee_id'] !== '') {
            $query->where('assignee_id', (int) $filters['assignee_id']);
        }
        if (isset($filters['q']) && trim((string) $filters['q']) !== '') {
            $needle = '%'.trim((string) $filters['q']).'%';
            $query->where(static function (Builder $query) use ($needle): void {
                $query->where('number', 'like', $needle)->orWhere('subject', 'like', $needle);
            });
        }

        return $query->orderByDesc('id')->paginate($this->perPage($filters));
    }

    /** @param array<string, mixed> $filters */
    public function presentTickets(int $companyId, Collection $employees, string $scope, array $filters = []): array
    {
        $page = $this->tickets($companyId, $employees, $scope, $filters);

        return [
            'items' => $page->getCollection()->map(fn (SupportTicket $ticket): array => $this->presentTicket($ticket))->all(),
            'meta' => $this->meta($page),
        ];
    }

    /** @return array<string, mixed> */
    public function presentTicket(SupportTicket $ticket): array
    {
        return [
            'id' => (int) $ticket->id,
            'number' => $ticket->number,
            'subject' => $ticket->subject,
            'description' => $ticket->description,
            'status' => $ticket->status->value,
            'priority' => $ticket->priority->value,
            'channel' => $ticket->channel->value,
            'client' => $ticket->client?->name,
            'assignee' => $ticket->assignee === null
                ? null
                : (trim(($ticket->assignee->last_name ?? '').' '.($ticket->assignee->first_name ?? '')) ?: null),
            'sla_due_at' => $ticket->sla_due_at?->toIso8601String(),
            'sla_breached' => $ticket->sla_breached_at !== null,
            'created_at' => $ticket->created_at?->toIso8601String(),
        ];
    }

    public function find(int $companyId, int $ticketId, ?Employee $me = null): SupportTicket
    {
        $ticket = SupportTicket::query()->where('company_id', $companyId)->findOrFail($ticketId);
        if ($me !== null) {
            TenantGuard::ensure($ticket, $me);
        }

        return $ticket->load(['client', 'deal', 'assignee', 'creator']);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(int $companyId, ?Employee $me, ?User $actor, array $input): SupportTicket
    {
        TenantGuard::ensureCompany($companyId, $me);
        $validated = $this->validateCreate($input);
        $businessKey = isset($validated['business_key']) ? (string) $validated['business_key'] : null;

        if ($businessKey !== null) {
            $existing = SupportTicket::query()
                ->where('company_id', $companyId)
                ->where('business_key', $businessKey)
                ->first();
            if ($existing !== null) {
                return $existing;
            }
        }

        $clientId = $this->reference($validated['client_id'] ?? null, 'crm_clients', $me);
        $dealId = $this->reference($validated['deal_id'] ?? null, 'crm_deals', $me);
        $assigneeId = $this->reference($validated['assignee_id'] ?? null, 'employees', $me);
        $priority = SupportTicketPriority::from($validated['priority'] ?? SupportTicketPriority::Medium->value);
        $slaHours = $priority->slaHours();

        $ticket = DB::transaction(function () use (
            $companyId,
            $me,
            $actor,
            $validated,
            $businessKey,
            $clientId,
            $dealId,
            $assigneeId,
            $priority,
            $slaHours,
        ): SupportTicket {
            $ticket = SupportTicket::query()->create([
                'company_id' => $companyId,
                'number' => $this->nextNumber($companyId),
                'subject' => $validated['subject'],
                'description' => $validated['description'],
                'status' => SupportTicketStatus::New->value,
                'priority' => $priority->value,
                'channel' => $validated['channel'],
                'client_id' => $clientId,
                'deal_id' => $dealId,
                'assignee_id' => $assigneeId,
                'requester_name' => $validated['requester_name'] ?? null,
                'requester_email' => $validated['requester_email'] ?? null,
                'requester_phone' => $validated['requester_phone'] ?? null,
                'sla_hours' => $slaHours,
                'sla_due_at' => now()->addHours($slaHours),
                'business_key' => $businessKey,
                'created_by' => $actor?->id,
            ]);

            $this->event($ticket, SupportTicketEventKind::Created, $me, [
                'channel' => $validated['channel'],
                'priority' => $priority->value,
            ]);
            $this->audit->log(
                $actor,
                'support.ticket_created',
                'support_ticket',
                (int) $ticket->id,
                null,
                ['number' => $ticket->number, 'subject' => $ticket->subject],
                companyId: $companyId,
            );

            return $ticket;
        });

        $this->notifyAssignee($ticket, 'support.ticket_created', __('Новый тикет :number', ['number' => $ticket->number]), $ticket->subject);
        $this->automation->evaluate($companyId, 'ticket_created', $ticket, $me);

        return $ticket->load(['client', 'deal', 'assignee', 'creator']);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function addMessage(
        int $companyId,
        ?Employee $me,
        ?User $actor,
        SupportTicket $ticket,
        array $input,
        bool $internal = false,
    ): SupportTicketMessage {
        TenantGuard::ensure($ticket, $me);
        $validated = Validator::make($input, [
            'body' => ['required', 'string', 'min:1', 'max:10000'],
            'is_internal' => ['sometimes', 'boolean'],
        ])->validate();
        $internal = (bool) ($validated['is_internal'] ?? $internal);

        $message = DB::transaction(function () use ($companyId, $actor, $ticket, $validated, $internal): SupportTicketMessage {
            $locked = SupportTicket::query()->where('id', $ticket->id)->lockForUpdate()->firstOrFail();
            $message = SupportTicketMessage::query()->create([
                'company_id' => $companyId,
                'ticket_id' => $locked->id,
                'author_id' => $actor?->employee?->id,
                'body' => $validated['body'],
                'is_internal' => $internal,
            ]);

            $attributes = [];
            if (! $internal && $locked->first_response_at === null) {
                $attributes['first_response_at'] = now();
            }
            if (! $internal && $locked->status === SupportTicketStatus::New) {
                $attributes = array_merge($attributes, $this->statusAttributes(SupportTicketStatus::Open));
            }
            if ($attributes !== []) {
                $locked->update($attributes);
            }

            $ticket->refresh();
            $this->event($ticket, SupportTicketEventKind::MessageAdded, $actor?->employee, [
                'message_id' => $message->id,
                'internal' => $internal,
            ]);
            $this->audit->log(
                $actor,
                'support.ticket_message_added',
                'support_ticket',
                (int) $ticket->id,
                null,
                ['message_id' => $message->id, 'internal' => $internal],
                companyId: $companyId,
            );

            return $message;
        });

        $this->notifyAssignee($ticket, 'support.message', __('Сообщение в тикете :number', ['number' => $ticket->number]), $ticket->subject);
        if (! $internal && $ticket->status === SupportTicketStatus::Open) {
            $this->automation->evaluate($companyId, 'ticket_status_changed', $ticket, $me);
        }

        return $message->load('author');
    }

    public function changeStatus(
        int $companyId,
        ?Employee $me,
        ?User $actor,
        SupportTicket $ticket,
        string $target,
    ): SupportTicket {
        TenantGuard::ensure($ticket, $me);
        $status = SupportTicketStatus::tryFrom($target);
        if ($status === null) {
            throw ValidationException::withMessages(['status' => __('Некорректный статус тикета')]);
        }
        if (! $ticket->status->canTransitionTo($status)) {
            throw ValidationException::withMessages(['status' => __('Недопустимый переход статуса')]);
        }

        $old = $this->presentTicket($ticket);
        DB::transaction(function () use ($companyId, $actor, $ticket, $status, $old): void {
            $locked = SupportTicket::query()->where('id', $ticket->id)->lockForUpdate()->firstOrFail();
            $locked->update($this->statusAttributes($status));
            $ticket->refresh();
            $this->event($ticket, SupportTicketEventKind::StatusChanged, $actor?->employee, ['status' => $status->value]);
            $this->audit->log(
                $actor,
                'support.ticket_status_changed',
                'support_ticket',
                (int) $ticket->id,
                ['status' => $old['status']],
                ['status' => $status->value],
                companyId: $companyId,
            );
        });

        $this->notifyCreator($ticket, 'support.status_changed', __('Статус тикета :number', ['number' => $ticket->number]), __('Новый статус: :status', ['status' => $status->value]));
        $this->automation->evaluate($companyId, 'ticket_status_changed', $ticket, $me);

        return $ticket->load(['client', 'deal', 'assignee', 'creator']);
    }

    public function assign(int $companyId, ?Employee $me, ?User $actor, SupportTicket $ticket, ?int $assigneeId): SupportTicket
    {
        TenantGuard::ensure($ticket, $me);
        $assigneeId = $this->reference($assigneeId, 'employees', $me);
        $old = $ticket->assignee_id;

        DB::transaction(function () use ($companyId, $actor, $ticket, $assigneeId, $old): void {
            $ticket->update(['assignee_id' => $assigneeId]);
            $this->event($ticket, SupportTicketEventKind::Assigned, $actor?->employee, ['assignee_id' => $assigneeId]);
            $this->audit->log(
                $actor,
                'support.ticket_assigned',
                'support_ticket',
                (int) $ticket->id,
                ['assignee_id' => $old],
                ['assignee_id' => $assigneeId],
                companyId: $companyId,
            );
        });

        if ($assigneeId !== null) {
            $employee = Employee::query()->where('company_id', $companyId)->find($assigneeId);
            if ($employee !== null) {
                $this->notifications->notify(
                    $employee,
                    'support.assigned',
                    __('Тикет назначен вам: :number', ['number' => $ticket->number]),
                    $ticket->subject,
                    $ticket,
                );
            }
        }

        return $ticket->load(['assignee', 'client']);
    }

    public function setPriority(int $companyId, ?Employee $me, ?User $actor, SupportTicket $ticket, string $priority): SupportTicket
    {
        TenantGuard::ensure($ticket, $me);
        $new = SupportTicketPriority::tryFrom($priority);
        if ($new === null) {
            throw ValidationException::withMessages(['priority' => __('Некорректный приоритет тикета')]);
        }
        $old = $ticket->priority->value;

        DB::transaction(function () use ($companyId, $actor, $ticket, $new, $old): void {
            $ticket->update([
                'priority' => $new->value,
                'sla_hours' => $new->slaHours(),
                'sla_due_at' => now()->addHours($new->slaHours()),
            ]);
            $this->event($ticket, SupportTicketEventKind::PriorityChanged, $actor?->employee, ['priority' => $new->value]);
            $this->audit->log(
                $actor,
                'support.ticket_priority_changed',
                'support_ticket',
                (int) $ticket->id,
                ['priority' => $old],
                ['priority' => $new->value],
                companyId: $companyId,
            );
        });

        return $ticket->load(['client', 'assignee']);
    }

    /** @return array<int, array<string, mixed>> */
    public function history(SupportTicket $ticket): array
    {
        return $ticket->events()->with('actor')->orderBy('id')->get()->map(static fn (SupportTicketEvent $event): array => [
            'id' => (int) $event->id,
            'kind' => $event->kind->value,
            'payload' => $event->payload ?? [],
            'actor' => $event->actor === null
                ? null
                : (trim(($event->actor->last_name ?? '').' '.($event->actor->first_name ?? '')) ?: null),
            'created_at' => $event->created_at?->toIso8601String(),
        ])->all();
    }

    /** Обход всех компаний для планировщика SLA. */
    public function markAllBreached(): int
    {
        $total = 0;
        foreach (Company::query()->pluck('id') as $companyId) {
            $total += $this->markBreached((int) $companyId);
        }

        return $total;
    }

    public function markBreached(int $companyId): int
    {
        $tickets = SupportTicket::query()
            ->where('company_id', $companyId)
            ->whereNull('sla_breached_at')
            ->whereNotNull('sla_due_at')
            ->where('sla_due_at', '<', now())
            ->whereIn('status', [
                SupportTicketStatus::New->value,
                SupportTicketStatus::Open->value,
                SupportTicketStatus::Pending->value,
            ])
            ->get();

        foreach ($tickets as $ticket) {
            DB::transaction(function () use ($ticket, $companyId): void {
                $locked = SupportTicket::query()->where('id', $ticket->id)->lockForUpdate()->firstOrFail();
                if ($locked->sla_breached_at !== null) {
                    return;
                }
                $locked->update(['sla_breached_at' => now()]);
                $ticket->refresh();
                $this->event($ticket, SupportTicketEventKind::SlaBreached, null, ['sla_due_at' => $ticket->sla_due_at?->toIso8601String()]);
                $this->audit->log(
                    null,
                    'support.ticket_sla_breached',
                    'support_ticket',
                    (int) $ticket->id,
                    null,
                    ['sla_due_at' => $ticket->sla_due_at?->toIso8601String()],
                    companyId: $companyId,
                );
            });
            $this->notifyAssignee($ticket, 'support.sla_breached', __('Нарушен SLA по тикету :number', ['number' => $ticket->number]), $ticket->subject);
        }

        return $tickets->count();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validateCreate(array $input): array
    {
        return Validator::make($input, [
            'subject' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:10000'],
            'priority' => ['sometimes', Rule::enum(SupportTicketPriority::class)],
            'channel' => ['required', Rule::enum(SupportTicketChannel::class)],
            'client_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'deal_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'assignee_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'requester_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'requester_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'requester_phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'business_key' => ['sometimes', 'nullable', 'string', 'max:128'],
        ])->validate();
    }

    private function reference(mixed $id, string $table, ?Employee $me): ?int
    {
        if ($id === null || $id === '') {
            return null;
        }
        TenantGuard::ensureReference($table, (int) $id, $me);

        return (int) $id;
    }

    private function nextNumber(int $companyId): string
    {
        $year = (int) now()->format('Y');
        $prefix = 'TK-'.$year.'-';
        $used = SupportTicket::query()
            ->where('company_id', $companyId)
            ->where('number', 'like', $prefix.'%')
            ->pluck('number');
        $next = $this->numbers->next('support_ticket:'.$companyId, $year, fn (): int => $this->numbers->maxSuffix($prefix, $used));

        return $prefix.str_pad((string) $next, 5, '0', STR_PAD_LEFT);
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

    /** @return array<string, mixed> */
    private function statusAttributes(SupportTicketStatus $status): array
    {
        $attributes = ['status' => $status->value];
        if ($status === SupportTicketStatus::Resolved) {
            $attributes['resolved_at'] = now();
        }
        if ($status === SupportTicketStatus::Closed) {
            $attributes['closed_at'] = now();
        }

        return $attributes;
    }

    private function notifyAssignee(SupportTicket $ticket, string $type, string $title, ?string $body): void
    {
        if ($ticket->assignee === null) {
            $this->notifyCreator($ticket, $type, $title, $body);

            return;
        }

        $this->notifications->notify($ticket->assignee, $type, $title, $body, $ticket);
    }

    private function notifyCreator(SupportTicket $ticket, string $type, string $title, ?string $body): void
    {
        if ($ticket->created_by === null) {
            return;
        }
        $employee = Employee::query()
            ->where('company_id', $ticket->company_id)
            ->where('user_id', $ticket->created_by)
            ->first();
        if ($employee !== null) {
            $this->notifications->notify($employee, $type, $title, $body, $ticket);
        }
    }

    /** @param array<string, mixed> $filters */
    private function perPage(array $filters): int
    {
        return max(1, min(100, isset($filters['per_page']) ? (int) $filters['per_page'] : 25));
    }

    /** @param LengthAwarePaginator<SupportTicket> $page */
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
