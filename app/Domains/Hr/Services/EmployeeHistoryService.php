<?php

declare(strict_types=1);

namespace App\Domains\Hr\Services;

use App\Domains\Audit\Services\AuditService;
use App\Domains\Notifications\Services\NotificationService;
use App\Models\Employee;
use App\Models\EmployeeHistory;
use App\Models\User;
use App\Shared\Enums\EmployeeHistoryEvent;
use App\Shared\Enums\EmploymentType;
use App\Support\EnumLabels;
use App\Support\TenantGuard;
use Illuminate\Database\Eloquent\Casts\Json;
use Illuminate\Support\Facades\DB;

/**
 * HR-03: кадровая история и оформленные переводы.
 *
 * История — append-only: employee обновляется и одновременно пишется запись
 * с состоянием «до/после», автором, датой, приказом и причиной. Повтор вызова
 * с тем же event_id возвращает сохранённую запись и не меняет сотрудника.
 * При параллельном старте без event_id возможно дублирование — вызывающая
 * сторона обязана передавать явный ключ для идемпотентности.
 */
class EmployeeHistoryService
{
    private const WATCHED = ['department_id', 'position_id', 'manager_id', 'work_schedule_id', 'status', 'employment_type'];

    private const REFERENCES = [
        'department_id' => 'departments',
        'position_id' => 'positions',
        'manager_id' => 'employees',
        'work_schedule_id' => 'work_schedules',
    ];

    public function __construct(
        protected AuditService $audit,
        protected NotificationService $notifications,
    ) {}

    /** Первичная запись при приёме сотрудника. */
    public function recordHire(Employee $employee, User $actor, ?string $eventId = null): ?EmployeeHistory
    {
        TenantGuard::ensureEmployee($employee, $actor->employee);

        $eventId = $this->normalizeEventId($eventId);
        if ($eventId !== null) {
            $existing = EmployeeHistory::query()
                ->where('company_id', $employee->company_id)
                ->where('event_id', $eventId)
                ->first();
            if ($existing !== null) {
                return $existing;
            }
        }

        $state = $this->state($employee);
        $payload = [
            'employee_id' => (int) $employee->id,
            'event_type' => EmployeeHistoryEvent::Hired->value,
            'state' => $state,
        ];

        return $this->store($employee, $actor, EmployeeHistoryEvent::Hired, [], $state, [
            'event_id' => $eventId,
            'effective_from' => $employee->hired_at?->toDateString() ?? $employee->created_at?->toDateString() ?? now()->toDateString(),
            'payload' => $payload,
        ]);
    }

    /**
     * Применяет кадровые изменения и пишет историю. Возвращает null, когда
     * отслеживаемые поля не изменились.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $meta  event_id, effective_from, order_no, reason
     */
    public function applyChanges(Employee $employee, array $attributes, User $actor, array $meta = []): ?EmployeeHistory
    {
        TenantGuard::ensureEmployee($employee, $actor->employee);

        $changes = array_intersect_key($attributes, array_flip(self::WATCHED));
        if ($changes === []) {
            return null;
        }

        foreach (self::REFERENCES as $field => $table) {
            if (array_key_exists($field, $changes) && $changes[$field] !== null && $changes[$field] !== '') {
                TenantGuard::ensureReference($table, (int) $changes[$field], $actor->employee);
            }
        }

        $eventId = $this->normalizeEventId($meta['event_id'] ?? null);
        $replay = $eventId !== null ? $this->replay($employee, $eventId) : null;
        if ($replay !== null) {
            return $replay;
        }

        return DB::transaction(function () use ($employee, $actor, $changes, $meta, $eventId): ?EmployeeHistory {
            $fresh = Employee::query()->whereKey($employee->id)->lockForUpdate()->firstOrFail();
            TenantGuard::ensureEmployee($fresh, $actor->employee);

            if ($eventId !== null) {
                $existing = $this->replay($fresh, $eventId);
                if ($existing !== null) {
                    return $existing;
                }
            }

            $before = $this->state($fresh);
            $after = $before;
            foreach ($changes as $field => $value) {
                $after[$field] = $this->scalar($value);
            }

            $diff = [];
            foreach ($after as $field => $value) {
                if (($before[$field] ?? null) !== $value) {
                    $diff[$field] = ['from' => $before[$field] ?? null, 'to' => $value];
                }
            }

            if ($diff === []) {
                return null;
            }

            $eventType = $this->eventType($diff);
            $fresh->update($changes);
            $employee->forceFill($changes);

            $history = $this->store($fresh, $actor, $eventType, $before, $after, [
                'event_id' => $eventId,
                'effective_from' => $meta['effective_from'] ?? now()->toDateString(),
                'order_no' => $meta['order_no'] ?? null,
                'reason' => $meta['reason'] ?? null,
                'payload' => [
                    'employee_id' => (int) $fresh->id,
                    'changes' => $changes,
                ],
            ]);

            $this->notifications->notify(
                $fresh,
                'employee_history_recorded',
                __('Кадровое изменение'),
                __('По сотруднику зафиксировано изменение: :event', [
                    'event' => EnumLabels::label('employee_history_event', $eventType->value, $eventType->value),
                ]),
                $fresh,
                NotificationService::CHANNEL_APP,
            );

            return $history;
        });
    }

    /** @param  array<string, mixed>  $options */
    private function store(
        Employee $employee,
        User $actor,
        EmployeeHistoryEvent $eventType,
        array $before,
        array $after,
        array $options,
    ): ?EmployeeHistory {
        $eventId = $this->normalizeEventId($options['event_id'] ?? null);
        if ($eventId !== null) {
            $existing = $this->replay($employee, $eventId);
            if ($existing !== null) {
                return $existing;
            }
        }

        $payload = $this->payloadForHash($options['payload'] ?? [], $actor, $eventType);

        $history = EmployeeHistory::create([
            'company_id' => $employee->company_id,
            'employee_id' => $employee->id,
            'event_type' => $eventType,
            'effective_from' => $options['effective_from'] ?? now()->toDateString(),
            'from_state' => $before,
            'to_state' => $after,
            'order_no' => $options['order_no'] ?? null,
            'reason' => $options['reason'] ?? null,
            'actor_id' => $actor->id,
            'event_id' => $eventId,
            'payload_hash' => $this->hash($payload),
        ]);

        $this->audit->log(
            $actor,
            $eventType === EmployeeHistoryEvent::Hired ? 'employee.hired' : 'employee.history_recorded',
            'employee_history',
            (int) $history->id,
            $before,
            ['event_type' => $eventType->value, 'after' => $after, 'order_no' => $options['order_no'] ?? null],
        );

        return $history;
    }

    private function normalizeEventId(?string $eventId): ?string
    {
        if ($eventId === null) {
            return null;
        }

        $eventId = trim($eventId);

        return $eventId === '' ? null : $eventId;
    }

    /** Явный replay: одна и та же запись не создаётся повторно в рамках компании. */
    private function replay(Employee $employee, string $eventId): ?EmployeeHistory
    {
        return EmployeeHistory::query()
            ->where('company_id', $employee->company_id)
            ->where('event_id', $eventId)
            ->first();
    }

    /** @param  array<string, mixed>  $diff */
    private function eventType(array $diff): EmployeeHistoryEvent
    {
        $fields = array_keys($diff);

        if ($fields === ['status']) {
            return EmployeeHistoryEvent::StatusChanged;
        }

        if ($fields === ['employment_type']) {
            return EmployeeHistoryEvent::EmploymentTypeChanged;
        }

        return EmployeeHistoryEvent::Transfer;
    }

    /** @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function payloadForHash(array $payload, User $actor, EmployeeHistoryEvent $eventType): array
    {
        return $payload + [
            'actor_id' => (int) $actor->id,
            'event_type' => $eventType->value,
        ];
    }

    /** @return array<string, string|int|null> */
    private function state(Employee $employee): array
    {
        $state = [];
        foreach (self::WATCHED as $field) {
            $state[$field] = $this->scalar($employee->getAttribute($field));
        }

        // Legacy-записи создавались без employment_type; БД уже дала default.
        $state['employment_type'] ??= EmploymentType::FullTime->value;

        return $state;
    }

    private function scalar(mixed $value): string|int|null
    {
        if ($value instanceof \BackedEnum) {
            return (string) $value->value;
        }

        if (is_bool($value)) {
            return $value ? 1 : 0;
        }

        return $value === null || is_scalar($value) ? $value : Json::encode($value);
    }

    /** @param  array<string, mixed>  $payload */
    private function hash(array $payload): string
    {
        return hash('sha256', Json::encode(self::canonical($payload)));
    }

    /** @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private static function canonical(array $payload): array
    {
        ksort($payload);
        foreach ($payload as $key => $value) {
            if (is_array($value)) {
                $payload[$key] = self::canonical($value);
            }
        }

        return $payload;
    }
}
