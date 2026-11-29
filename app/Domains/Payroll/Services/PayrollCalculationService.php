<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Services;

use App\Domains\Payroll\Calculation\PayrollAmounts;
use App\Domains\Workflow\WorkflowEngine;
use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\EmployeeSalary;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\PayrollLine;
use App\Models\PayrollPayment;
use App\Models\PayrollPeriod;
use App\Models\PayrollTaxData;
use App\Models\SalaryComponent;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Shared\Enums\EmployeeStatus;
use App\Shared\Enums\LeaveStatus;
use App\Shared\Enums\LeaveType;
use App\Shared\Enums\PayrollCalculation;
use App\Shared\Enums\PayrollComponentKind;
use App\Shared\Enums\PayrollLineSource;
use App\Shared\Enums\PayrollPeriodStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Детерминированный расчётный движок зарплаты (Этап A: Payroll Core).
 *
 * Правила (никакого ИИ в суммах — только проверяемые формулы):
 *   fixed     — earning: оклад сотрудника; deduction: сумма из rate компонента
 *   hourly    — отработанные часы из табеля × rate
 *   overtime  — часы переработки из табеля × rate
 *   percent   — процент от оклада (rate / 100)
 *   manual    — фиксированная сумма из rate (премия/аванс по решению)
 *
 * Статусная машина периода: draft → calculated → approved → paid.
 * Пересчёт разрешён только из draft/calculated; назад — никогда.
 */
class PayrollCalculationService
{
    /**
     * Сотрудники, пропущенные при последнем расчёте (нет действующего оклада).
     * Контроллер обязан показать это предупреждение пользователю и записать в аудит.
     *
     * @var list<string>
     */
    public array $skippedEmployees = [];

    /** Референс платежей, созданных последней выплатой. */
    public ?string $lastPaymentReference = null;

    public function __construct(protected WorkflowEngine $engine) {}

    /** Пересчёт ведомости из табеля и окладов. Ручные строки (source=manual) сохраняются. */
    public function calculate(PayrollPeriod $period, User $actor): PayrollPeriod
    {
        $this->skippedEmployees = [];

        return DB::transaction(function () use ($period, $actor): PayrollPeriod {
            $period = PayrollPeriod::query()->whereKey($period->id)->lockForUpdate()->firstOrFail();
            if (in_array($period->status, [PayrollPeriodStatus::Draft, PayrollPeriodStatus::Calculated], true) === false) {
                throw new LogicException(__('Пересчёт возможен только для черновика или рассчитанного периода'));
            }

            // BL-10: переход проверяется декларативной машиной состояний до мутаций.
            $fromStatus = $period->status->value;
            $this->engine->assert(
                WorkflowEngine::SUBJECT_PAYROLL,
                $fromStatus,
                PayrollPeriodStatus::Calculated->value,
                __('Пересчёт возможен только для черновика или рассчитанного периода'),
            );

            $start = $period->period_start->toDateString();
            $end = $period->period_end->toDateString();

            $components = SalaryComponent::query()
                ->where('company_id', $period->company_id)
                ->where('is_active', true)
                // BL-12: manual-компоненты создаются только ручной корректировкой,
                // активный флаг не должен превращать их в авто-начисление для всех.
                ->where('calculation', '!=', PayrollCalculation::Manual->value)
                ->get();

            if ($components->isEmpty()) {
                throw new LogicException(__('В компании нет активных компонентов начисления'));
            }

            // Сотрудники компании, работавшие в периоде (включая уволенных в периоде —
            // окончательный расчёт при увольнении)
            $employees = Employee::query()
                ->where('company_id', $period->company_id)
                ->where(fn ($q) => $q->whereNull('hired_at')->orWhere('hired_at', '<=', $end))
                ->where(function ($q) use ($start) {
                    $q->where('status', EmployeeStatus::Active->value)
                        ->orWhere(fn ($q2) => $q2
                            ->where('status', EmployeeStatus::Dismissed->value)
                            ->where('fired_at', '>=', $start));
                })
                ->get();

            $employeeIds = $employees->pluck('id');

            // Оклады, действующие в периоде; при пересечении берём самый свежий effective_from
            $salaries = EmployeeSalary::query()
                ->whereIn('employee_id', $employeeIds)
                ->where('effective_from', '<=', $end)
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $start))
                ->orderByDesc('effective_from')
                ->get()
                ->groupBy('employee_id');

            // Табель за период (детерминированные минуты — источник часов)
            $attendance = AttendanceRecord::query()
                ->whereIn('employee_id', $employeeIds)
                ->whereBetween('date', [$start, $end])
                ->get(['employee_id', 'worked_minutes', 'overtime_minutes'])
                ->groupBy('employee_id');

            // Одобренные оплачиваемые отпуска за период: vacation/sick/business_leave
            // (day_off/other не оплачиваются). Раньше отпуска игнорировались полностью —
            // почасовой сотрудник в отпуске получал 0, хотя отпуск оплачивается.
            $paidLeaveDays = LeaveRequest::query()
                ->whereIn('employee_id', $employeeIds)
                ->where('status', LeaveStatus::Approved->value)
                ->whereIn('type', [
                    LeaveType::Vacation->value,
                    LeaveType::Sick->value,
                    LeaveType::BusinessLeave->value,
                ])
                ->where('from_date', '<=', $end)
                ->where('to_date', '>=', $start)
                ->get(['employee_id', 'from_date', 'to_date'])
                ->groupBy('employee_id');

            // Старые строки расчёта заменяем; ручные остаются нетронутыми
            $period->lines()->where('source', PayrollLineSource::Auto->value)->delete();

            $created = 0;
            foreach ($employees as $employee) {
                /** @var EmployeeSalary|null $salary */
                $salary = $salaries->get($employee->id)?->first();
                if ($salary === null) {
                    // Раньше молча пропускалось: ведомость выглядела полной, хотя
                    // сотрудник не получил ни одной строки. Фиксируем и отдаём наверх.
                    $this->skippedEmployees[] = trim($employee->last_name.' '.$employee->first_name).' (#'.$employee->employee_no.')';

                    continue;
                }

                $base = (float) $salary->base_amount;
                $minutes = $attendance->get($employee->id);
                $workedHours = round((int) ($minutes?->sum('worked_minutes') ?? 0) / 60, 2);
                $overtimeHours = round((int) ($minutes?->sum('overtime_minutes') ?? 0) / 60, 2);

                // оплачиваемый отпуск идёт в часы hourly-компонента (отпуск ≠ прогул)
                $workedHours = round($workedHours + $this->paidLeaveHours($employee, $paidLeaveDays->get($employee->id), $start, $end), 2);

                foreach ($components as $component) {
                    $row = $this->lineRow($component, $period->id, $employee->id, $base, $workedHours, $overtimeHours);
                    if ($row === null) {
                        continue;
                    }
                    PayrollLine::query()->create($row);
                    $created++;
                }
            }

            if ($created === 0 && $period->lines()->count() === 0) {
                throw new LogicException(__('Нет данных для расчёта: нужны оклады сотрудников и активные компоненты'));
            }

            $this->refreshTotals($period, $actor);
            $this->engine->record(
                WorkflowEngine::SUBJECT_PAYROLL,
                $period->id,
                $fromStatus,
                PayrollPeriodStatus::Calculated->value,
                'calculate',
                $actor,
            );

            return $period->refresh();
        });
    }

    /**
     * Часы оплачиваемого отпуска сотрудника за период.
     *
     * Считаем по календарным дням пересечения отпуска с периодом, исключая
     * выходные и праздники (в них отпуск не оплачивается — они и так не рабочие).
     * Часы в день берутся из графика сотрудника; без графика — 8 ч.
     */
    protected function paidLeaveHours(Employee $employee, ?Collection $leaves, string $start, string $end): float
    {
        if ($leaves === null || $leaves->isEmpty()) {
            return 0.0;
        }

        $hoursPerDay = $this->scheduledHoursPerDay($employee);
        if ($hoursPerDay <= 0) {
            return 0.0;
        }

        $periodStart = Carbon::parse($start);
        $periodEnd = Carbon::parse($end);

        $holidays = Holiday::query()
            ->where(fn ($query) => $query->where('company_id', $employee->company_id)->orWhereNull('company_id'))
            ->where('is_day_off', true)
            ->whereDate('date', '>=', $start)
            ->whereDate('date', '<=', $end)
            ->pluck('date')
            ->map(fn ($d) => $d instanceof Carbon ? $d->toDateString() : (string) $d)
            ->all();
        $holidays = array_flip($holidays);

        $days = [];
        foreach ($leaves as $leave) {
            $from = Carbon::parse($leave->from_date)->startOfDay();
            $to = Carbon::parse($leave->to_date)->startOfDay();

            $from = $from->lt($periodStart) ? $periodStart : $from;
            $to = $to->gt($periodEnd) ? $periodEnd : $to;

            for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
                if (in_array($day->dayOfWeekIso, [6, 7], true)) {
                    continue; // выходной
                }
                if (isset($holidays[$day->toDateString()])) {
                    continue; // праздник
                }
                $days[$day->toDateString()] = true;
            }
        }

        return round(count($days) * $hoursPerDay, 2);
    }

    /** Часы в день по графику сотрудника (график − перерыв); без графика — 8 ч. */
    protected function scheduledHoursPerDay(Employee $employee): float
    {
        /** @var WorkSchedule|null $schedule */
        $schedule = $employee->workSchedule;

        if ($schedule === null || ! is_string($schedule->start_time) || ! is_string($schedule->end_time)) {
            return 8.0;
        }

        $start = Carbon::parse($schedule->start_time);
        $end = Carbon::parse($schedule->end_time);

        $span = (int) $start->diffInMinutes($end, true);

        $break = 0;
        if (is_string($schedule->break_start ?? null) && is_string($schedule->break_end ?? null)) {
            $break = (int) Carbon::parse($schedule->break_start)
                ->diffInMinutes(Carbon::parse($schedule->break_end), true);
        }

        return round(max(0, $span - $break) / 60, 2);
    }

    /** Согласование ведомости: calculated → approved. */
    public function approve(PayrollPeriod $period, User $actor): PayrollPeriod
    {
        return DB::transaction(function () use ($period, $actor): PayrollPeriod {
            $period = PayrollPeriod::query()->whereKey($period->id)->lockForUpdate()->firstOrFail();
            if ($period->status !== PayrollPeriodStatus::Calculated) {
                throw new LogicException(__('Согласовать можно только рассчитанную ведомость'));
            }

            $fromStatus = $period->status->value;
            $this->engine->assert(WorkflowEngine::SUBJECT_PAYROLL, $fromStatus, PayrollPeriodStatus::Approved->value);

            $period->update([
                'status' => PayrollPeriodStatus::Approved,
                'approved_at' => now(),
                'approved_by' => $actor->id,
            ]);
            $this->engine->record(
                WorkflowEngine::SUBJECT_PAYROLL,
                $period->id,
                $fromStatus,
                PayrollPeriodStatus::Approved->value,
                'approve',
                $actor,
            );

            return $period->refresh();
        });
    }

    /** Выплата: approved → paid. Финальный статус, откатов нет. */
    public function pay(PayrollPeriod $period, User $actor): PayrollPeriod
    {
        $this->lastPaymentReference = null;

        return DB::transaction(function () use ($period, $actor): PayrollPeriod {
            $period = PayrollPeriod::query()->whereKey($period->id)->lockForUpdate()->firstOrFail();
            if ($period->status !== PayrollPeriodStatus::Approved) {
                throw new LogicException(__('Выплатить можно только согласованную ведомость'));
            }

            $fromStatus = $period->status->value;
            $this->engine->assert(WorkflowEngine::SUBJECT_PAYROLL, $fromStatus, PayrollPeriodStatus::Paid->value);

            // BL-08: статус меняется только вместе с финансовыми записями.
            $centsByEmployee = [];
            foreach ($period->lines()->with('component')->get() as $line) {
                $amountCents = (int) round(((float) $line->amount) * 100);
                $isEarning = $line->component->kind === PayrollComponentKind::Earning;
                $centsByEmployee[$line->employee_id] = ($centsByEmployee[$line->employee_id] ?? 0)
                    + ($isEarning ? $amountCents : -$amountCents);
            }

            $payable = array_filter($centsByEmployee, static fn (int $cents): bool => $cents > 0);
            if ($payable === [] || (float) $period->net_amount <= 0) {
                throw new LogicException(__('Ведомость не содержит сумм к выплате'));
            }

            $reference = 'PAY-'.$period->id.'-'.strtoupper(Str::random(10));
            $paidAt = now();
            foreach ($payable as $employeeId => $cents) {
                $currency = EmployeeSalary::query()
                    ->where('employee_id', $employeeId)
                    ->orderByDesc('effective_from')
                    ->value('currency') ?: (string) config('corpms.payroll.currency', 'TJS');

                PayrollPayment::create([
                    'company_id' => $period->company_id,
                    'period_id' => $period->id,
                    'employee_id' => $employeeId,
                    'amount' => $cents / 100,
                    'currency' => $currency,
                    'reference' => $reference,
                    'paid_at' => $paidAt,
                    'paid_by' => $actor->id,
                ]);
            }

            $period->update([
                'status' => PayrollPeriodStatus::Paid,
                'paid_at' => $paidAt,
                'paid_by' => $actor->id,
            ]);
            $this->engine->record(
                WorkflowEngine::SUBJECT_PAYROLL,
                $period->id,
                $fromStatus,
                PayrollPeriodStatus::Paid->value,
                'pay',
                $actor,
                $reference,
            );

            $this->lastPaymentReference = $reference;

            return $period->refresh();
        });
    }

    /**
     * Строка ведомости или null, если по правилу сумма равна нулю.
     *
     * Арифметика — в целых центах (int), чтобы исключить накопление
     * float-погрешности при умножении и суммировании денег.
     *
     * @return array<string, mixed>|null
     */
    protected function lineRow(
        SalaryComponent $component,
        int $periodId,
        int $employeeId,
        float $base,
        float $workedHours,
        float $overtimeHours,
    ): ?array {
        $rate = (float) $component->rate;

        $line = PayrollAmounts::line(
            $component->calculation,
            $component->kind,
            $base,
            $rate,
            $workedHours,
            $overtimeHours,
        );

        if ($line['amount_cents'] <= 0) {
            return null; // нулевые строки не показываем
        }

        return [
            'period_id' => $periodId,
            'employee_id' => $employeeId,
            'component_id' => $component->id,
            'quantity' => $line['quantity'],
            'rate' => $line['rate'],
            'amount' => $line['amount_cents'] / 100,
            'source' => PayrollLineSource::Auto->value,
            'note' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    /**
     * Пересчёт итогов периода по всем строкам (включая данные документа).
     * Суммирование — в целых центах; статус явно задаётся вызывающим.
     */
    protected function refreshTotals(PayrollPeriod $period, User $actor, ?PayrollPeriodStatus $status = null): void
    {
        /** @var Collection<int, PayrollLine> $lines */
        $lines = $period->lines()->with('component')->get();

        $grossCents = $lines
            ->filter(fn (PayrollLine $l) => $l->component->kind === PayrollComponentKind::Earning)
            ->sum(fn (PayrollLine $l) => PayrollAmounts::cents($l->amount));

        $deductionCents = $lines
            ->filter(fn (PayrollLine $l) => $l->component->kind === PayrollComponentKind::Deduction)
            ->sum(fn (PayrollLine $l) => PayrollAmounts::cents($l->amount));

        $status ??= PayrollPeriodStatus::Calculated;
        $values = [
            'status' => $status,
            'gross_amount' => $grossCents / 100,
            'deduction_amount' => $deductionCents / 100,
            'net_amount' => PayrollAmounts::net($grossCents, $deductionCents) / 100,
            'employees_count' => $lines->pluck('employee_id')->unique()->count(),
        ];

        if ($status === PayrollPeriodStatus::Calculated) {
            $values['calculated_at'] = now();
            $values['calculated_by'] = $actor->id;
        }

        $period->update($values);
    }

    /**
     * REG-01: сохранить ставку/сумму налога как данные документа.
     *
     * Сумма берётся из запроса как есть и никогда не выводится из ставки: правила
     * начисления налогов ТР не утверждены. Строка ведомости создаётся с source=manual
     * и поэтому не затирается авто-пересчётом.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveTaxData(PayrollPeriod $period, array $data, User $actor): PayrollTaxData
    {
        return DB::transaction(function () use ($period, $data, $actor): PayrollTaxData {
            /** @var PayrollPeriod $period */
            $period = PayrollPeriod::query()->whereKey($period->id)->lockForUpdate()->firstOrFail();
            if (in_array($period->status, [PayrollPeriodStatus::Draft, PayrollPeriodStatus::Calculated], true) === false) {
                throw new LogicException(__('Налоговые данные можно менять только в черновике или рассчитанной ведомости'));
            }

            $employeeId = (int) $data['employee_id'];
            $componentId = (int) $data['component_id'];
            $rate = isset($data['rate']) && $data['rate'] !== '' && $data['rate'] !== null
                ? (float) $data['rate']
                : null;

            $record = PayrollTaxData::query()->updateOrCreate(
                [
                    'period_id' => $period->id,
                    'employee_id' => $employeeId,
                    'component_id' => $componentId,
                ],
                [
                    'company_id' => $period->company_id,
                    'rate' => $rate,
                    'amount' => (float) $data['amount'],
                    'note' => $data['note'] ?? null,
                    'provided_by' => $actor->id,
                    'provided_at' => now(),
                ],
            );

            $amountCents = PayrollAmounts::cents($data['amount']);
            PayrollLine::query()->updateOrCreate(
                [
                    'period_id' => $period->id,
                    'employee_id' => $employeeId,
                    'component_id' => $componentId,
                    'source' => PayrollLineSource::Manual->value,
                ],
                [
                    'quantity' => 1,
                    'rate' => $rate ?? 0,
                    'amount' => $amountCents / 100,
                    'note' => trim(__('Данные документа (REG-01)').' '.((string) ($data['note'] ?? ''))),
                ],
            );

            $this->refreshTotals($period, $actor, $period->status);

            return $record;
        });
    }
}
