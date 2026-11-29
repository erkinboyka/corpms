<?php

declare(strict_types=1);

namespace App\Domains\Integrations\Services;

use App\Models\Employee;
use App\Models\PayrollLine;
use App\Models\PayrollPeriod;
use App\Models\User;
use App\Shared\Enums\PayrollComponentKind;
use App\Shared\Enums\PermissionScope;
use App\Support\EnumLabels;
use App\Support\PermissionService;
use App\Support\TenantGuard;
use Illuminate\Support\Collection;

/**
 * P2-2: экспорт ведомости для 1C/CSV.
 *
 * Формат не меняется: UTF-8 BOM, разделитель «;», русские заголовки и три
 * итоговые строки. JSON — детерминированное представление тех же видимых
 * строк. Область видимости всегда пересечение RBAC-права и tenant-владения.
 */
final class PayrollExportService
{
    public function __construct(protected PermissionService $permissions) {}

    /**
     * @param  PermissionScope|null  $tokenScope  дополнительный scope публичного API-токена
     * @return Collection<int, PayrollLine>
     */
    public function visibleLines(
        PayrollPeriod $period,
        User $actor,
        ?Employee $me = null,
        ?PermissionScope $tokenScope = null,
    ): Collection {
        $me ??= $this->permissions->employee($actor);
        \assert($me !== null);
        TenantGuard::ensure($period, $me);

        $effective = $this->permissions->can($actor, 'payroll.view');
        if ($effective === false) {
            abort(403, __('Недостаточно прав для экспорта ведомости'));
        }

        $scope = $this->narrow($effective, $tokenScope);

        $employeeIds = Employee::query()
            ->where('company_id', $me->company_id)
            ->when($scope === PermissionScope::Department, function ($query) use ($me): void {
                if ($me->department_id !== null) {
                    $query->where('department_id', $me->department_id);
                } else {
                    $query->whereKey($me->id);
                }
            })
            ->when($scope === PermissionScope::Own, fn ($query) => $query->whereKey($me->id))
            ->select('id');

        return $period->lines()
            ->with(['employee', 'component'])
            ->whereIn('employee_id', $employeeIds)
            ->get()
            ->sortBy([
                fn (PayrollLine $a, PayrollLine $b) => [$a->employee?->last_name, $a->employee?->first_name] <=> [$b->employee?->last_name, $b->employee?->first_name],
            ])
            ->values();
    }

    /**
     * @param  Collection<int, PayrollLine>  $lines
     */
    public function csv(PayrollPeriod $period, User $actor, ?Employee $me = null, ?PermissionScope $tokenScope = null): string
    {
        $lines = $this->visibleLines($period, $actor, $me, $tokenScope);

        $out = fopen('php://temp', 'w+');
        fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM для Excel/1C

        fputcsv($out, [__('Таб.№'), __('Сотрудник'), __('Компонент'), __('Тип'), __('Расчёт'), __('Кол-во'), __('Ставка'), __('Сумма'), __('Источник')], ';');

        foreach ($lines as $line) {
            fputcsv($out, [
                $line->employee?->employee_no ?? '',
                trim(($line->employee?->last_name ?? '').' '.($line->employee?->first_name ?? '')),
                $line->component?->name ?? '',
                EnumLabels::label('payroll_component_kind', $line->component?->kind?->value),
                EnumLabels::label('payroll_calculation', $line->component?->calculation?->value),
                number_format((float) $line->quantity, 2, '.', ''),
                number_format((float) $line->rate, 2, '.', ''),
                number_format((float) $line->amount, 2, '.', ''),
                EnumLabels::label('payroll_line_source', $line->source->value),
            ], ';');
        }

        [$gross, $deductions] = $this->totals($lines);
        fputcsv($out, ['', __('ИТОГО начислено'), '', '', '', '', '', number_format($gross, 2, '.', ''), ''], ';');
        fputcsv($out, ['', __('ИТОГО удержано'), '', '', '', '', '', number_format($deductions, 2, '.', ''), ''], ';');
        fputcsv($out, ['', __('К выплате'), '', '', '', '', '', number_format($gross - $deductions, 2, '.', ''), ''], ';');

        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    /** @return array<string, mixed> */
    public function json(
        PayrollPeriod $period,
        User $actor,
        ?Employee $me = null,
        ?PermissionScope $tokenScope = null,
    ): array {
        $lines = $this->visibleLines($period, $actor, $me, $tokenScope);
        [$gross, $deductions] = $this->totals($lines);

        $visibleEmployeeIds = $lines->pluck('employee_id')->unique()->all();

        return [
            'schema_version' => '1.1',
            'jurisdiction' => (string) config('corpms.payroll.jurisdiction', 'TJ'),
            'currency' => (string) config('corpms.payroll.currency', 'TJS'),
            'period' => [
                'id' => $period->id,
                'period_start' => $period->period_start->toDateString(),
                'period_end' => $period->period_end->toDateString(),
                'status' => $period->status->value,
            ],
            // REG-01: ставка и сумма налогов передаются как данные документа.
            'tax_data' => $period->taxData()
                ->with(['employee', 'component'])
                ->whereIn('employee_id', $visibleEmployeeIds)
                ->get()
                ->map(fn ($datum): array => [
                    'employee_no' => $datum->employee?->employee_no ?? '',
                    'component_code' => $datum->component?->code ?? '',
                    'rate' => $datum->rate === null ? null : number_format((float) $datum->rate, 2, '.', ''),
                    'amount' => number_format((float) $datum->amount, 2, '.', ''),
                    'provided_at' => $datum->provided_at?->toIso8601String(),
                ])
                ->all(),
            'totals' => [
                'gross' => number_format($gross, 2, '.', ''),
                'deductions' => number_format($deductions, 2, '.', ''),
                'net' => number_format($gross - $deductions, 2, '.', ''),
                'employees' => $lines->pluck('employee_id')->unique()->count(),
            ],
            'lines' => $lines->map(fn (PayrollLine $line): array => [
                'employee_no' => $line->employee?->employee_no ?? '',
                'employee' => trim(($line->employee?->last_name ?? '').' '.($line->employee?->first_name ?? '')),
                'component' => $line->component?->name ?? '',
                'component_code' => $line->component?->code ?? '',
                'kind' => $line->component?->kind?->value ?? '',
                'calculation' => $line->component?->calculation?->value ?? '',
                'quantity' => number_format((float) $line->quantity, 2, '.', ''),
                'rate' => number_format((float) $line->rate, 2, '.', ''),
                'amount' => number_format((float) $line->amount, 2, '.', ''),
                'source' => $line->source->value,
            ])->all(),
        ];
    }

    /**
     * @param  Collection<int, PayrollLine>  $lines
     * @return array{0: float, 1: float}
     */
    private function totals(Collection $lines): array
    {
        $gross = (float) $lines->filter(fn (PayrollLine $line) => $line->component?->kind === PayrollComponentKind::Earning)->sum('amount');
        $deductions = (float) $lines->filter(fn (PayrollLine $line) => $line->component?->kind === PayrollComponentKind::Deduction)->sum('amount');

        return [round($gross, 2), round($deductions, 2)];
    }

    private function narrow(PermissionScope $rbac, ?PermissionScope $token): PermissionScope
    {
        if ($token === null || $token->rank() >= $rbac->rank()) {
            return $rbac;
        }

        return $token;
    }
}
