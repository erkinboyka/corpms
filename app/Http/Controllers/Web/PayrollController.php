<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domains\Audit\Services\AuditService;
use App\Domains\Integrations\Services\PayrollExportService;
use App\Domains\Payroll\Services\PayrollCalculationService;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeSalary;
use App\Models\PayrollLine;
use App\Models\PayrollPayment;
use App\Models\PayrollPeriod;
use App\Models\SalaryComponent;
use App\Shared\Enums\PayrollCalculation;
use App\Shared\Enums\PayrollComponentKind;
use App\Shared\Enums\PayrollPeriodStatus;
use App\Shared\Enums\PermissionScope;
use App\Support\PermissionService;
use App\Support\SingleFlightLock;
use App\Support\TenantGuard;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use LogicException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Зарплата (Этап A: Payroll Core): периоды-ведомости, расчёт/согласование/выплата,
 * оклады сотрудников и компоненты начислений.
 */
class PayrollController extends Controller
{
    public function __construct(
        protected PayrollCalculationService $payroll,
        protected PermissionService $permissions,
        protected AuditService $audit,
    ) {}

    /** Список ведомостей компании. */
    public function index(Request $request): View
    {
        $me = $request->user()->employee;
        \assert($me !== null);

        $scope = $this->permissions->can($request->user(), 'payroll.view');
        \assert($scope !== false, __('маршрут уже проверяет право'));
        $showAmounts = $scope === PermissionScope::Company;

        // UX-20: постранично, чтобы рост истории не замедлял страницу.
        $periods = PayrollPeriod::query()
            ->where('company_id', $me->company_id)
            ->orderByDesc('period_start')
            ->paginate(30)
            ->withQueryString();

        $salaryCount = EmployeeSalary::query()
            ->whereIn('employee_id', Employee::query()->where('company_id', $me->company_id)->select('id'))
            ->count();
        $componentCount = SalaryComponent::query()->where('company_id', $me->company_id)->count();

        return view('payroll.index', [
            'periods' => $periods,
            'canManage' => $this->permissions->check($request->user(), 'payroll.manage'),
            'showAmounts' => $showAmounts,
            'totals' => [
                'periods' => $periods->count(),
                'gross' => round((float) $periods->sum('gross_amount'), 2),
                'net' => round((float) $periods->sum('net_amount'), 2),
                'salaries' => $salaryCount,
                'components' => $componentCount,
            ],
        ]);
    }

    /** Создание периода на месяц (первое число — последнее). */
    public function store(Request $request): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);

        if ($me->company_id === null) {
            return back()->withErrors(['month' => __('У сотрудника не указана компания')])->withInput();
        }

        $validated = $request->validate([
            'month' => ['required', 'date_format:Y-m'],
        ]);

        $start = Carbon::parse($validated['month'].'-01');
        $end = $start->copy()->endOfMonth();

        // H-BL-01: проверка пересечения и вставка должны быть одной критической
        // секцией. Блокировки строк недостаточно, когда ещё нет ни одной
        // ведомости, поэтому дополнительно берём single-flight на компанию.
        $lockKey = 'payroll:period:'.$me->company_id;
        $token = SingleFlightLock::acquire($lockKey);

        if ($token === null) {
            return back()->withErrors(['month' => __('Ведомость создаётся другим запросом, повторите попытку')])->withInput();
        }

        try {
            $period = DB::transaction(function () use ($start, $end, $me): PayrollPeriod {
                $overlap = PayrollPeriod::query()
                    ->where('company_id', $me->company_id)
                    ->where('period_start', '<=', $end->toDateString())
                    ->where('period_end', '>=', $start->toDateString())
                    ->lockForUpdate()
                    ->first();

                if ($overlap !== null) {
                    throw ValidationException::withMessages([
                        'month' => __('Ведомость за этот период уже существует'),
                    ]);
                }

                return PayrollPeriod::query()->create([
                    'company_id' => $me->company_id,
                    'period_start' => $start->toDateString(),
                    'period_end' => $end->toDateString(),
                    'status' => PayrollPeriodStatus::Draft,
                ]);
            });
        } catch (QueryException) {
            // unique (company_id, period_start) — гонка; возвращаем 422, а не 500
            throw ValidationException::withMessages([
                'month' => __('Ведомость за этот период уже существует'),
            ]);
        } finally {
            SingleFlightLock::release($lockKey, $token);
        }

        $this->audit->log($request->user(), 'payroll.created', 'payroll_period', $period->id, null, [
            'period_start' => $period->period_start->toDateString(),
            'period_end' => $period->period_end->toDateString(),
        ]);

        return redirect()
            ->route('payroll.show', $period)
            ->with('status', 'Ведомость за '.$start->format('F Y').' создана');
    }

    /** Ведомость: строки по сотрудникам + детализация компонентов. */
    public function show(Request $request, PayrollPeriod $period): View
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        TenantGuard::ensure($period, $me);

        $scope = $this->permissions->can($request->user(), 'payroll.view');
        \assert($scope !== false, __('маршрут уже проверяет право'));

        $linesQuery = $period->lines()->with(['employee', 'component']);
        $linesQuery->whereIn('employee_id', $this->permissions->scopeEmployees(Employee::query(), $request->user(), 'payroll.view')->select('id'));

        /** @var Collection<int, PayrollLine> $lines */
        $lines = $linesQuery->get()->sortBy([
            fn (PayrollLine $a, PayrollLine $b) => [$a->employee?->last_name, $a->employee?->first_name] <=> [$b->employee?->last_name, $b->employee?->first_name],
        ])->values();

        // Сводка по сотрудникам: начислено / удержано / к выплате
        $summary = $lines->groupBy('employee_id')->map(function (Collection $employeeLines) {
            $gross = $employeeLines
                ->filter(fn (PayrollLine $l) => $l->component->kind === PayrollComponentKind::Earning)
                ->sum('amount');
            $deductions = $employeeLines
                ->filter(fn (PayrollLine $l) => $l->component->kind === PayrollComponentKind::Deduction)
                ->sum('amount');

            return [
                'employee' => $employeeLines->first()?->employee,
                'gross' => round((float) $gross, 2),
                'deductions' => round((float) $deductions, 2),
                'net' => round((float) $gross - (float) $deductions, 2),
                'lines' => $employeeLines->count(),
            ];
        })->sortKeysDesc()->values();

        // Итоги считаются по видимым строкам: dept-scope не утекают суммы других отделов
        $earnings = $lines
            ->filter(fn (PayrollLine $l) => $l->component->kind === PayrollComponentKind::Earning)
            ->sum('amount');
        $deductionTotal = $lines
            ->filter(fn (PayrollLine $l) => $l->component->kind === PayrollComponentKind::Deduction)
            ->sum('amount');

        return view('payroll.period', [
            'period' => $period,
            'lines' => $lines,
            'summary' => $summary,
            'totals' => [
                'gross' => round((float) $earnings, 2),
                'deductions' => round((float) $deductionTotal, 2),
                'net' => round((float) $earnings - (float) $deductionTotal, 2),
                'employees' => $summary->count(),
            ],
            'canManage' => $this->permissions->check($request->user(), 'payroll.manage'),
            'canApprove' => $this->permissions->check($request->user(), 'payroll.approve'),
            'taxEmployees' => Employee::query()
                ->where('company_id', $me->company_id)
                ->orderBy('last_name')
                ->get(['id', 'employee_no', 'first_name', 'last_name']),
            'taxComponents' => SalaryComponent::query()
                ->where('company_id', $me->company_id)
                ->where('kind', PayrollComponentKind::Deduction->value)
                ->where('calculation', PayrollCalculation::Manual->value)
                ->orderBy('code')
                ->get(['id', 'code', 'name']),
            'taxData' => $period->taxData()->with(['employee', 'component'])->get(),
        ]);
    }

    /** Расчёт из табеля и окладов. */
    public function calculate(Request $request, PayrollPeriod $period): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        TenantGuard::ensure($period, $me);

        $old = ['status' => $period->status->value];

        try {
            $this->payroll->calculate($period, $request->user());
        } catch (LogicException $e) {
            return back()->withErrors(['field' => $e->getMessage()]);
        }

        $skipped = $this->payroll->skippedEmployees;
        $this->audit->log($request->user(), 'payroll.calculated', 'payroll_period', $period->id, $old, [
            'status' => $period->refresh()->status->value,
            'gross' => $period->gross_amount,
            'net' => $period->net_amount,
            'skipped_employees' => $skipped,
        ]);

        $message = 'Ведомость рассчитана: начислено '.number_format((float) $period->gross_amount, 2, ',', ' ');
        if ($skipped !== []) {
            $message .= '. Внимание: без оклада пропущены '.implode(', ', $skipped).'; проверьте оклады до согласования';
        }

        return back()->with('status', $message);
    }

    /** Согласование: calculated → approved. */
    public function approve(Request $request, PayrollPeriod $period): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        TenantGuard::ensure($period, $me);

        $old = ['status' => $period->status->value];

        try {
            $this->payroll->approve($period, $request->user());
        } catch (LogicException $e) {
            return back()->withErrors(['field' => $e->getMessage()]);
        }

        $this->audit->log($request->user(), 'payroll.approved', 'payroll_period', $period->id, $old, [
            'status' => PayrollPeriodStatus::Approved->value,
        ]);

        return back()->with('status', __('Ведомость согласована'));
    }

    /** Выплата: approved → paid. */
    public function pay(Request $request, PayrollPeriod $period): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        TenantGuard::ensure($period, $me);

        $old = ['status' => $period->status->value];

        try {
            $this->payroll->pay($period, $request->user());
        } catch (LogicException $e) {
            return back()->withErrors(['field' => $e->getMessage()]);
        }

        $this->audit->log($request->user(), 'payroll.paid', 'payroll_period', $period->id, $old, [
            'status' => PayrollPeriodStatus::Paid->value,
            'net' => $period->net_amount,
            'reference' => $this->payroll->lastPaymentReference,
            'payments' => PayrollPayment::query()->where('period_id', $period->id)->count(),
        ]);

        return back()->with('status', __('Выплата зафиксирована'));
    }

    /**
     * REG-01: ставка и сумма налога — данные документа, а не авто-расчёт.
     * Сумма сохраняется введённой, ставка только справочная.
     */
    public function storeTaxData(Request $request, PayrollPeriod $period): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);
        TenantGuard::ensure($period, $me);

        $validated = $request->validate([
            'employee_id' => ['required', 'integer', Rule::exists('employees', 'id')
                ->where('company_id', $me->company_id)],
            'component_id' => ['required', 'integer', Rule::exists('salary_components', 'id')
                ->where('company_id', $me->company_id)
                ->where('kind', PayrollComponentKind::Deduction->value)
                ->where('calculation', PayrollCalculation::Manual->value)],
            'rate' => ['nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
            'amount' => ['required', 'numeric', 'min:0', 'max:999999999', 'decimal:0,2'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $old = [
            'status' => $period->status->value,
            'net' => $period->net_amount,
        ];

        try {
            $record = $this->payroll->saveTaxData($period, $validated, $request->user());
        } catch (LogicException $e) {
            return back()->withErrors(['field' => $e->getMessage()])->withInput();
        }

        $this->audit->log($request->user(), 'payroll.tax_data.saved', 'payroll_tax_data', $record->id, $old, [
            'employee_id' => $record->employee_id,
            'component_id' => $record->component_id,
            'rate' => $record->rate,
            'amount' => $record->amount,
            'status' => $period->refresh()->status->value,
            'net' => $period->net_amount,
        ]);

        return back()->with('status', __('Налоговые данные сохранены как данные документа; сумма не пересчитывалась из ставки'));
    }

    /** Экспорт ведомости CSV (UTF-8 BOM, разделитель «;» — как в табеле). */
    public function export(Request $request, PayrollPeriod $period): StreamedResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);

        // P2-2a: формат и scope экспорта живут в доменном сервисе, общая точка
        // используется и web-контроллером, и публичным API.
        $csv = app(PayrollExportService::class)
            ->csv($period, $request->user(), $me);

        $this->audit->log($request->user(), 'payroll.exported', 'payroll_period', $period->id, null, [
            'period_start' => $period->period_start->toDateString(),
        ]);

        $filename = 'payroll_'.$period->period_start->format('Y-m').'.csv';

        return response()->streamDownload(static function () use ($csv): void {
            echo $csv;
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Оклады и компоненты начислений. */
    public function salaries(Request $request): View
    {
        $me = $request->user()->employee;
        \assert($me !== null);

        $scope = $this->permissions->can($request->user(), 'payroll.view');
        \assert($scope !== false, __('маршрут уже проверяет право'));

        $employeesQuery = Employee::query()
            ->where('company_id', $me->company_id)
            ->where('status', 'active');
        $this->permissions->scopeEmployees($employeesQuery, $request->user(), 'payroll.view');
        $employees = $employeesQuery->orderBy('last_name')->get();

        $salaryRows = EmployeeSalary::query()
            ->with('employee')
            ->whereIn('employee_id', $employees->pluck('id'))
            ->whereNull('effective_to')
            ->orderByDesc('effective_from')
            ->get();

        $components = SalaryComponent::query()
            ->where('company_id', $me->company_id)
            ->orderBy('kind')
            ->orderBy('code')
            ->get();

        $withSalary = $salaryRows->pluck('employee_id')->unique()->count();
        $avgSalary = $withSalary > 0 ? round((float) $salaryRows->avg('base_amount'), 2) : 0;

        return view('payroll.salaries', [
            'employees' => $employees,
            'salaries' => $salaryRows,
            'components' => $components,
            'canManage' => $this->permissions->check($request->user(), 'payroll.manage'),
            'totals' => [
                'employees' => $employees->count(),
                'withSalary' => $withSalary,
                'avg' => $avgSalary,
                'components' => $components->count(),
                'active' => $components->where('is_active', true)->count(),
            ],
        ]);
    }

    /** Назначение оклада (предыдущий действующий закрывается днём раньше). */
    public function storeSalary(Request $request): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);

        $validated = $request->validate([
            'employee_id' => ['required', 'exists:employees,id'],
            'base_amount' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'currency' => ['required', 'string', 'size:3'],
            'effective_from' => ['required', 'date'],
        ]);

        $employee = Employee::query()->findOrFail((int) $validated['employee_id']);
        if ((int) $employee->company_id !== (int) $me->company_id) {
            abort(403, __('Сотрудник из другой компании'));
        }

        DB::transaction(function () use ($validated, $employee): void {
            // BL-11/DB-05: все правки окладов одного сотрудника сериализуются
            // блокировкой его строки — параллельные запросы не создадут два
            // открытых периода.
            Employee::query()->whereKey($employee->id)->lockForUpdate()->firstOrFail();

            $newFrom = Carbon::parse($validated['effective_from'])->startOfDay();
            $newFromString = $newFrom->toDateString();

            $sameDay = EmployeeSalary::query()
                ->where('employee_id', $employee->id)
                ->whereDate('effective_from', $newFromString)
                ->first();
            if ($sameDay !== null) {
                $sameDay->update([
                    'base_amount' => $validated['base_amount'],
                    'currency' => $validated['currency'],
                ]);

                return;
            }

            $next = EmployeeSalary::query()
                ->where('employee_id', $employee->id)
                ->whereDate('effective_from', '>', $newFromString)
                ->orderBy('effective_from')
                ->first();
            $effectiveTo = $next?->effective_from->copy()->subDay()->toDateString();

            // Закрываем любой период, пересекающий новую дату (не только null).
            EmployeeSalary::query()
                ->where('employee_id', $employee->id)
                ->whereDate('effective_from', '<=', $newFromString)
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $newFromString))
                ->update(['effective_to' => $newFrom->copy()->subDay()->toDateString()]);

            EmployeeSalary::query()->create([
                'employee_id' => $employee->id,
                'base_amount' => $validated['base_amount'],
                'currency' => $validated['currency'],
                'effective_from' => $newFromString,
                'effective_to' => $effectiveTo,
            ]);
        });

        $this->audit->log($request->user(), 'payroll.salary.set', 'employee', $employee->id, null, [
            'base_amount' => $validated['base_amount'],
            'currency' => $validated['currency'],
            'effective_from' => $validated['effective_from'],
        ]);

        return back()->with('status', 'Оклад обновлён: '.$employee->last_name.' '.$employee->first_name);
    }

    /** Новый компонент начисления/удержания. */
    public function storeComponent(Request $request): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9_.-]+$/',
                Rule::unique('salary_components', 'code')->where('company_id', $me->company_id)],
            'name' => ['required', 'string', 'max:120'],
            'kind' => ['required', Rule::enum(PayrollComponentKind::class)],
            'calculation' => ['required', Rule::enum(PayrollCalculation::class)],
            'rate' => ['required', 'numeric', 'min:0', 'max:999999999'],
        ]);

        $component = SalaryComponent::query()->create([
            'company_id' => $me->company_id,
            'code' => $validated['code'],
            'name' => $validated['name'],
            'kind' => $validated['kind'],
            'calculation' => $validated['calculation'],
            'rate' => $validated['rate'],
            'is_active' => true,
        ]);

        $this->audit->log($request->user(), 'payroll.component.created', 'salary_component', $component->id, null, [
            'code' => $component->code,
            'kind' => $component->kind->value,
            'calculation' => $component->calculation->value,
        ]);

        return back()->with('status', __('Компонент «').$component->name.__('» добавлен'));
    }

    /** Включение/выключение компонента (история строк не переписывается). */
    public function toggleComponent(Request $request, SalaryComponent $component): RedirectResponse
    {
        $me = $request->user()->employee;
        \assert($me !== null);

        if ((int) $component->company_id !== (int) $me->company_id) {
            abort(403, __('Компонент другой компании'));
        }

        $component->update(['is_active' => ! $component->is_active]);

        $this->audit->log($request->user(), 'payroll.component.toggled', 'salary_component', $component->id, [
            'is_active' => ! $component->is_active,
        ], [
            'is_active' => $component->is_active,
        ]);

        return back()->with('status', __('Компонент «').$component->name.'» '.($component->is_active ? __('включён') : __('выключен')));
    }
}
