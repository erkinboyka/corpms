<?php

declare(strict_types=1);

namespace App\Domains\Attendance\Services;

use App\Models\AttendanceAnomaly;
use App\Models\AttendanceRecord;
use App\Models\BiometricEvent;
use App\Models\Employee;
use App\Models\WorkSchedule;
use App\Shared\Enums\AnomalyType;
use App\Shared\Enums\AttendanceStatus;
use App\Support\Concurrency;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Обработка биометрических событий → табель (п. 27, 28, 29, 71 ТЗ).
 *
 * Поток: BiometricEventReceived → ValidateEvent → IdentifyEmployee
 *        → CreateAttendanceRecord → CalculateStatus → DispatchNotifications
 */
class AttendanceService
{
    public function __construct(protected ?AttendanceCalculationService $calculation = null) {}

    /** Единый приоритетный слой расчёта (создаётся лениво для прямых new AttendanceService). */
    protected function calculation(): AttendanceCalculationService
    {
        return $this->calculation ??= new AttendanceCalculationService;
    }

    /** @return array<string, mixed>|null */
    private function windowFor(Employee $employee, Carbon $day, ?WorkSchedule $schedule = null): ?array
    {
        return $this->calculation()->shiftWindow($employee, $day, $schedule);
    }

    /**
     * HR-03: выход после полуночи относится к ночной смене предыдущего дня,
     * если в табеле есть незакрытый приход и смена разрешает переход через 00:00.
     */
    private function eventDay(Employee $employee, BiometricEvent $event): Carbon
    {
        $occurredAt = Carbon::parse($event->occurred_at);
        $day = $occurredAt->copy()->startOfDay();
        if ($event->direction !== 'out') {
            return $day;
        }

        $previous = $day->copy()->subDay();
        $open = AttendanceRecord::query()
            ->where('employee_id', $employee->id)
            ->whereDate('date', $previous->toDateString())
            ->whereNotNull('clock_in_at')
            ->whereNull('clock_out_at')
            ->first();
        if ($open === null) {
            return $day;
        }

        $window = $this->windowFor($employee, $previous);
        if ($window === null || $window['crosses_midnight'] !== true) {
            return $day;
        }
        if ($occurredAt->greaterThan($window['end']->copy()->addMinutes(60))) {
            return $day;
        }

        return $previous;
    }

    /**
     * Применяет биометрическое событие к табелю.
     * Идемпотентность по event_uuid обеспечена на уровне BP (unique).
     */
    /**
     * H-BL-02: параллельные события одного дня не должны давать 500 на
     * unique (employee_id, date). При конфликте повторяем идемпотентное
     * применение на свежей записи: уже зафиксированный приход/выход
     * вернётся без повторной записи.
     */
    public function applyEvent(Employee $employee, BiometricEvent $event, ?WorkSchedule $schedule = null): AttendanceRecord
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                return DB::transaction(fn (): AttendanceRecord => $this->applyEventOnce($employee, $event, $schedule));
            } catch (QueryException $exception) {
                if (! Concurrency::isUniqueViolation($exception) || $attempt === 2) {
                    throw $exception;
                }
            }
        }

        throw new \LogicException('Недостижимая ветка');
    }

    private function applyEventOnce(Employee $employee, BiometricEvent $event, ?WorkSchedule $schedule): AttendanceRecord
    {
        $day = $this->eventDay($employee, $event);
        $record = AttendanceRecord::query()
            ->where('employee_id', $employee->id)
            ->where('date', $day)
            ->lockForUpdate()
            ->first() ?? new AttendanceRecord([
                'employee_id' => $employee->id,
                'date' => $day,
            ]);

        $schedule ??= $this->scheduleFor($employee, $day->toDateString());
        $window = $this->windowFor($employee, $day, $schedule);
        $override = $this->calculation()->resolve($employee, $day);

        if ($event->direction === 'in') {
            if ($record->exists && $record->clock_in_at !== null) {
                // Повторный «приход» после уже зафиксированного «выхода» —
                // некорректная последовательность, а не безобидный дубль.
                if ($record->clock_out_at !== null
                    && Carbon::parse($event->occurred_at)->greaterThan(Carbon::parse($record->clock_out_at))) {
                    $this->markAnomaly($employee, $day, AnomalyType::DirectionMismatch, __('Приход зафиксирован после выхода'));
                }

                return $record;
            }

            if ($record->clock_out_at !== null
                && Carbon::parse($event->occurred_at)->greaterThan(Carbon::parse($record->clock_out_at))) {
                $this->markAnomaly($employee, $day, AnomalyType::DirectionMismatch, __('Приход зафиксирован после выхода'));
            }

            $record->clock_in_at = $event->occurred_at;
            // Происхождение отметки не перезаписывается, если день уже
            // определён приоритетным источником (например, APPROVED offsite).
            if ($override === null) {
                $record->source = 'biometric';
            }
            $record->status = $this->statusOnArrival($record->clock_in_at, $schedule, $day, (int) $employee->company_id, $window);
            $record->late_minutes = $this->lateMinutes($record->clock_in_at, $schedule, $day, $window);
            $record->scheduled_minutes = $window !== null
                ? (int) $window['start']->diffInMinutes($window['end'], true)
                : 0;
        } else {
            if ($record->clock_out_at !== null) {
                return $record;
            }

            if ($record->clock_in_at !== null
                && Carbon::parse($event->occurred_at)->lessThanOrEqualTo(Carbon::parse($record->clock_in_at))) {
                $this->markAnomaly($employee, $day, AnomalyType::DirectionMismatch, __('Выход предшествует приходу'));
            }

            $record->clock_out_at = $event->occurred_at;
            $this->recalculateForDate($record, $schedule, $day, $window);
        }

        $record->schedule_snapshot = [
            'work_schedule_id' => $schedule?->id,
            'shift_id' => $window['shift_id'] ?? null,
            'start_time' => $window !== null ? $window['start']->format('H:i:s') : null,
            'end_time' => $window !== null ? $window['end']->format('H:i:s') : null,
            'end_date' => $window !== null ? $window['end']->toDateString() : null,
            'break_start' => $window !== null && $window['break_start'] !== null ? $window['break_start']->format('H:i:s') : null,
            'break_end' => $window !== null && $window['break_end'] !== null ? $window['break_end']->format('H:i:s') : null,
            'grace_minutes' => $window['grace_minutes'] ?? 10,
            'is_night' => (bool) ($window['is_night'] ?? false),
            'crosses_midnight' => (bool) ($window['crosses_midnight'] ?? false),
        ];

        // Приоритет источников (отпуск, больничный, командировка, APPROVED
        // offsite, выходной) перекрывает «опоздание» и прочие face-страты.
        $this->calculation()->applyTo($record, $day);

        $record->save();

        return $record;
    }

    /** Статус прихода: выходной / отсутствует график / вовремя / опоздал. */
    /** @param array<string, mixed>|null $window */
    public function statusOnArrival(
        Carbon $clockIn,
        ?WorkSchedule $schedule,
        Carbon $day,
        ?int $companyId = null,
        ?array $window = null,
    ): AttendanceStatus {
        if ($this->isDayOff($day, $companyId ?? $schedule?->company_id, $schedule)) {
            return AttendanceStatus::Weekend;
        }

        if ($schedule === null) {
            return AttendanceStatus::Present;
        }

        $window ??= $this->calculation()->windowForSchedule($day, $schedule);
        $late = $this->lateMinutes($clockIn, $schedule, $day, $window);

        return $late > ($window['grace_minutes'] ?? 10)
            ? AttendanceStatus::Late
            : AttendanceStatus::OnTime;
    }

    /** Пересчёт: worked / late / early leave / overtime (п. 28, 33 ТЗ). */
    public function recompute(AttendanceRecord $record, ?WorkSchedule $schedule = null): AttendanceRecord
    {
        $day = Carbon::parse($record->date)->startOfDay();
        $schedule ??= $this->scheduleFor($record->employee, $day->toDateString());
        $this->recalculateForDate($record, $schedule, $day, $this->windowFor($record->employee, $day, $schedule));
        $record->save();

        return $record;
    }

    /** @param array<string, mixed>|null $window */
    public function recalculateForDate(AttendanceRecord $record, ?WorkSchedule $schedule, Carbon $day, ?array $window = null): void
    {
        $window ??= $this->windowFor($record->employee, $day, $schedule);
        $this->recalculateRaw($record, $schedule, $day, $window);
        $this->calculation()->applyTo($record, $day);
    }

    /** @param array<string, mixed>|null $window */
    protected function recalculateRaw(AttendanceRecord $record, ?WorkSchedule $schedule, Carbon $day, ?array $window = null): void
    {
        $zero = static function (AttendanceRecord $r) {
            $r->late_minutes = 0;
            $r->early_leave_minutes = 0;
            $r->overtime_minutes = 0;
            $r->break_minutes = 0;
            $r->worked_minutes = 0;
            $r->scheduled_minutes = 0;
        };

        if ($record->clock_in_at === null || $record->clock_out_at === null) {
            $zero($record);

            return;
        }

        // BL-13: diffInMinutes(abs) превращал «выход раньше прихода» в
        // положительные отработанные минуты. При нарушенном порядке событий
        // часы не начисляются до ручной корректировки.
        if ($record->clock_out_at->lessThanOrEqualTo($record->clock_in_at)) {
            $scheduled = $record->scheduled_minutes;
            $zero($record);
            $record->scheduled_minutes = $scheduled;

            return;
        }

        if ($schedule === null) {
            $zero($record);
            $record->worked_minutes = (int) $record->clock_in_at->diffInMinutes($record->clock_out_at, true);
            $record->status = AttendanceStatus::Present;

            return;
        }

        $window ??= $this->calculation()->windowForSchedule($day, $schedule);
        if ($window === null) {
            $zero($record);
            $record->worked_minutes = (int) $record->clock_in_at->diffInMinutes($record->clock_out_at, true);
            $record->status = AttendanceStatus::Present;

            return;
        }

        $scheduledStart = $window['start'];
        $scheduledEnd = $window['end'];

        $record->late_minutes = $this->lateMinutes($record->clock_in_at, $schedule, $day, $window);
        $record->scheduled_minutes = (int) $scheduledStart->diffInMinutes($scheduledEnd, true);

        $record->early_leave_minutes = $record->clock_out_at->lt($scheduledEnd)
            ? (int) $record->clock_out_at->diffInMinutes($scheduledEnd, true)
            : 0;

        $record->overtime_minutes = $record->clock_out_at->gt($scheduledEnd)
            ? (int) $scheduledEnd->diffInMinutes($record->clock_out_at, true)
            : 0;

        $breakMinutes = $this->breakMinutes($schedule, $day, $window);
        $span = (int) $record->clock_in_at->diffInMinutes($record->clock_out_at, true);
        $record->break_minutes = $breakMinutes;
        $record->worked_minutes = $span >= $breakMinutes
            ? max(0, $span - $breakMinutes)
            : $span;

        if ($record->late_minutes > 0) {
            $record->status = AttendanceStatus::Late;
        } elseif ($record->early_leave_minutes > 0) {
            $record->status = AttendanceStatus::EarlyLeave;
        } elseif ($record->overtime_minutes > 0) {
            $record->status = AttendanceStatus::Overtime;
        } else {
            $record->status = AttendanceStatus::OnTime;
        }
    }

    /** @param array<string, mixed>|null $window */
    public function lateMinutes(Carbon $clockIn, ?WorkSchedule $schedule, Carbon $day, ?array $window = null): int
    {
        if ($schedule === null || is_string($schedule->start_time) === false) {
            return 0;
        }

        $window ??= $this->calculation()->windowForSchedule($day, $schedule);
        if ($window === null) {
            return 0;
        }

        $scheduledStart = $window['start'];
        $grace = (int) ($window['grace_minutes'] ?? 10);

        if ($clockIn->lessThanOrEqualTo($scheduledStart->copy()->addMinutes($grace))) {
            return 0;
        }

        // опоздание меряем от планового старта, grace НЕ выдаёт минуту бесплатно (по ТЗ статус LATE от grace)
        return (int) $scheduledStart->diffInMinutes($clockIn, true);
    }

    /** рабочий график на день: назначение по сотруднику > текущий график сотрудника */
    public function scheduleFor(Employee $employee, string $dateString): ?WorkSchedule
    {
        return $this->calculation()->scheduleFor($employee, Carbon::parse($dateString)->startOfDay());
    }

    public function isDayOff(Carbon $day, ?int $companyId = null, ?WorkSchedule $schedule = null): bool
    {
        return $this->calculation()->isDayOffFor($day, $companyId, $schedule);
    }

    public function detectMissingCheckout(Carbon $day): int
    {
        $records = AttendanceRecord::query()
            ->whereDate('date', $day->toDateString())
            ->whereNotNull('clock_in_at')
            ->whereNull('clock_out_at')
            ->get();

        foreach ($records as $record) {
            // BL-14: без выхода часы не могут быть достоверными — пересчитываем
            // запись и оставляем явную аномалию до ручной корректировки.
            $this->recompute($record);
            $this->markAnomaly(
                $record->employee,
                $day,
                AnomalyType::MissingCheckout,
                __('Не зафиксирован выход — требуется корректировка табеля'),
            );
        }

        return $records->count();
    }

    /** Идемпотентная регистрация аномалии табеля. */
    protected function markAnomaly(Employee $employee, Carbon $day, AnomalyType $type, string $description): void
    {
        AttendanceAnomaly::updateOrCreate(
            ['employee_id' => $employee->id, 'date' => $day->toDateString(), 'type' => $type],
            ['description' => $description, 'status' => 'open'],
        );
    }

    /** @param array<string, mixed>|null $window */
    protected function breakMinutes(?WorkSchedule $schedule, Carbon $day, ?array $window = null): int
    {
        if ($schedule === null) {
            return 0;
        }

        $window ??= $this->calculation()->windowForSchedule($day, $schedule);
        if ($window === null || $window['break_start'] === null || $window['break_end'] === null) {
            return 0;
        }

        return max(0, (int) $window['break_start']->diffInMinutes($window['break_end'], true));
    }
}
