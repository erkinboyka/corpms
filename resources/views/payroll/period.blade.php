@extends('layouts.tabler')
@section('workspace_layout', 'ledger')

@section('title', __('Ведомость') . ' ' . $period->label())

@php
    $statusChip = match ($period->status->value) {
        'draft' => 'crm-chip--grey',
        'calculated' => 'crm-chip--cyan',
        'approved' => 'crm-chip--blue',
        default => 'crm-chip--green',
    };
@endphp

@section('content')
<div class="page-header d-print-none mb-3">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Зарплата · ведомость') }}</div>
            <h1 class="page-title mt-1">{{ $period->label() }} <span class="crm-chip {{ $statusChip }} ms-2">{{ $crm_label('payroll_status', $period->status->value) }}</span></h1>
            <div class="text-secondary mt-1">{{ __('Период #') }}{{ $period->id }} · {{ $period->company?->name ?? '' }}</div>
        </div>
        <div class="col-auto d-print-none">
            <div class="d-flex gap-1 flex-wrap justify-content-end">
                <a class="btn btn-ghost-secondary" href="{{ route('payroll.index') }}"><i class="ti ti-arrow-left me-1"></i>{{ __('К списку') }}</a>
                <a class="btn btn-ghost-secondary" href="{{ route('payroll.export', $period) }}"><i class="ti ti-download me-1"></i>CSV</a>
                @if ($canManage && in_array($period->status->value, ['draft', 'calculated'], true))
                    <form method="post" action="{{ route('payroll.calculate', $period) }}" class="d-inline" data-submit-guard>
                        @csrf
                        <button class="btn btn-primary"><i class="ti ti-calculator me-1"></i>{{ $period->status->value === 'draft' ? __('Рассчитать') : __('Пересчитать') }}</button>
                    </form>
                @endif
                @if ($canApprove && $period->status->value === 'calculated')
                    <form method="post" action="{{ route('payroll.approve', $period) }}" class="d-inline" data-submit-guard data-confirm="{{ __('Согласовать ведомость                       ? После согласования будет доступна выплата') }}." data-confirm-danger="1">
                        @csrf
                        <button class="btn btn-primary"><i class="ti ti-check me-1"></i>{{ __('Согласовать') }}</button>
                    </form>
                @endif
                @if ($canApprove && $period->status->value === 'approved')
                    <form method="post" action="{{ route('payroll.pay', $period) }}" class="d-inline" data-submit-guard data-confirm="{{ __('Выплатить ведомость                        на сумму                                                 ? Действие необратимо') }}." data-confirm-danger="1">
                        @csrf
                        <button class="btn btn-primary"><i class="ti ti-cash me-1"></i>{{ __('Выплатить') }}</button>
                    </form>
                @endif
            </div>
        </div>
    </div>
</div>

<div class="crm-metrics">
    <div class="crm-metric">
        <div class="crm-metric__label" style="color: var(--crm-success);"><i class="ti ti-plus-circle"></i>{{ __('Начислено') }}</div>
        <div class="crm-metric__value">{{ number_format($totals['gross'], 2, ',', ' ') }}</div>
        <div class="crm-metric__hint">{{ __('все компоненты начислений') }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label" style="color: var(--crm-danger);"><i class="ti ti-minus-circle"></i>{{ __('Удержано') }}</div>
        <div class="crm-metric__value">{{ number_format($totals['deductions'], 2, ',', ' ') }}</div>
        <div class="crm-metric__hint">{{ __('авансы, налоги, прочее') }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label" style="color: var(--crm-info);"><i class="ti ti-cash-banknote"></i>{{ __('К выплате') }}</div>
        <div class="crm-metric__value">{{ number_format($totals['net'], 2, ',', ' ') }}</div>
        <div class="crm-metric__hint">{{ __('начислено минус удержания') }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-users"></i>{{ __('Сотрудников') }}</div>
        <div class="crm-metric__value">{{ $totals['employees'] }}</div>
        <div class="crm-metric__hint">{{ __('в расчёте · строк') }} {{ $lines->count() }}</div>
    </div>
</div>

@if ($canManage && in_array($period->status->value, ['draft', 'calculated'], true))
    <div class="card mb-3">
        <div class="card-header">
            <h2 class="card-title bm-section-title">{{ __('Налоговые данные документа (REG-01)') }}</h2>
            <span class="crm-chip ms-auto">{{ __('без авто-расчёта') }}</span>
        </div>
        <div class="card-body">
            <div class="text-secondary small mb-3">
                {{ __('Юрисдикция') }}: {{ config('corpms.payroll.jurisdiction') }} ·
                {{ __('Валюта') }}: {{ config('corpms.payroll.currency') }} ·
                {{ __('Ставка сохраняется справочно, сумма берётся из документа и не пересчитывается') }}
            </div>
            <form method="post" action="{{ route('payroll.tax-data.store', $period) }}" class="row g-3" data-submit-guard>
                @csrf
                <div class="col-md-3">
                    <label class="form-label">{{ __('Сотрудник') }}<span class="req">*</span></label>
                    <select name="employee_id" class="form-select" required>
                        <option value="">{{ __('Выберите') }}</option>
                        @foreach ($taxEmployees as $taxEmployee)
                            <option value="{{ $taxEmployee->id }}">{{ $taxEmployee->last_name }} {{ $taxEmployee->first_name }} ({{ $taxEmployee->employee_no }})</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label">{{ __('Компонент удержания') }}<span class="req">*</span></label>
                    <select name="component_id" class="form-select" required>
                        <option value="">{{ __('Выберите') }}</option>
                        @foreach ($taxComponents as $taxComponent)
                            <option value="{{ $taxComponent->id }}">{{ $taxComponent->code }} — {{ $taxComponent->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">{{ __('Ставка, % (справочно)') }}</label>
                    <input name="rate" type="number" step="0.01" min="0" max="100" class="form-control" value="{{ old('rate') }}">
                </div>
                <div class="col-md-2">
                    <label class="form-label">{{ __('Сумма') }}<span class="req">*</span></label>
                    <input name="amount" type="number" step="0.01" min="0" class="form-control" value="{{ old('amount') }}" required>
                </div>
                <div class="col-md-2">
                    <label class="form-label">{{ __('Примечание') }}</label>
                    <input name="note" class="form-control" maxlength="255" value="{{ old('note') }}">
                </div>
                <div class="col-12">
                    <button class="btn btn-primary btn-sm" @if ($taxComponents->isEmpty()) disabled @endif>
                        <i class="ti ti-file-plus me-1"></i>{{ __('Сохранить данные документа') }}
                    </button>
                    @if ($taxComponents->isEmpty())
                        <span class="text-secondary small ms-2">{{ __('Сначала создайте удержание с расчётом «Вручную» на странице окладов') }}</span>
                    @endif
                </div>
            </form>

            @if ($taxData->isNotEmpty())
                <div class="table-responsive mt-3">
                    <table class="table table-sm card-table mb-0">
                        <thead>
                            <tr>
                                <th>{{ __('Сотрудник') }}</th><th>{{ __('Компонент') }}</th>
                                <th class="text-end">{{ __('Ставка') }}</th><th class="text-end">{{ __('Сумма') }}</th>
                                <th>{{ __('Источник') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($taxData as $datum)
                                <tr>
                                    <td>{{ $datum->employee?->last_name }} {{ $datum->employee?->first_name }}</td>
                                    <td>{{ $datum->component?->code }}</td>
                                    <td class="text-end">{{ $datum->rate === null ? '—' : number_format((float) $datum->rate, 2, ',', ' ') }}</td>
                                    <td class="text-end">{{ number_format((float) $datum->amount, 2, ',', ' ') }}</td>
                                    <td class="text-secondary small">{{ $datum->providedBy?->name ?? '—' }} · {{ $datum->provided_at?->format('d.m.Y H:i') ?? '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
@endif

@if ($period->status->value === 'draft' && $lines->isEmpty())
    <div class="card">
        <div class="crm-empty">
            <span class="crm-empty__icon"><i class="ti ti-calculator"></i></span>
            <div class="crm-empty__title">{{ __('Ведомость не рассчитана') }}</div>
            <div class="crm-empty__text">{{ __('Расчёт соберёт строки из табеля (отработанные часы и переработки) и окладов сотрудников по активным компонентам компании') }}</div>
            @if ($canManage)
                <form method="post" action="{{ route('payroll.calculate', $period) }}" data-submit-guard>
                    @csrf
                    <button class="btn btn-primary btn-sm"><i class="ti ti-calculator me-1"></i>{{ __('Рассчитать') }}</button>
                </form>
            @endif
        </div>
    </div>
@else
    <div class="card mb-3">
        <div class="card-header">
            <h2 class="card-title bm-section-title">{{ __('Сводка по сотрудникам') }}</h2>
            <span class="crm-chip ms-auto">{{ $summary->count() }} {{ __('чел') }}</span>
        </div>
        <div class="table-responsive">
            <table data-record-key="0" class="table table-hover table-vcenter card-table mb-0">
                <thead>
                    <tr>
                        <th scope="col">{{ __('Сотрудник') }}</th><th scope="col" class="text-end">{{ __('Начислено') }}</th><th scope="col" class="text-end">{{ __('Удержано') }}</th>
                        <th scope="col" class="text-end">{{ __('К выплате') }}</th><th scope="col" class="text-end">{{ __('Строк') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($summary as $row)
                        <tr>
                            <td>
                                <div class="crm-table__main">{{ $row['employee']?->last_name }} {{ $row['employee']?->first_name }}</div>
                                <div class="crm-table__sub">{{ $row['employee']?->employee_no ?? '' }}</div>
                            </td>
                            <td class="text-end crm-table-num">{{ number_format($row['gross'], 2, ',', ' ') }}</td>
                            <td class="text-end crm-table-num">{{ number_format($row['deductions'], 2, ',', ' ') }}</td>
                            <td class="text-end crm-table-num fw-semibold">{{ number_format($row['net'], 2, ',', ' ') }}</td>
                            <td class="text-end text-secondary">{{ $row['lines'] }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="text-secondary">{{ __('Строки расчёта отсутствуют в пределах вашего области доступа') }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <h2 class="card-title bm-section-title">{{ __('Детализация начислений') }}</h2>
            <span class="crm-chip ms-auto">{{ $lines->count() }} {{ __('строк') }}</span>
        </div>
        <div class="table-responsive">
            <table data-record-key="0" class="table table-hover table-vcenter card-table mb-0">
                <thead>
                    <tr>
                        <th scope="col">{{ __('Сотрудник') }}</th><th scope="col">{{ __('Компонент') }}</th><th scope="col">{{ __('Тип') }}</th><th scope="col">{{ __('Расчёт') }}</th>
                        <th scope="col" class="text-end">{{ __('Кол-во') }}</th><th scope="col" class="text-end">{{ __('Ставка') }}</th><th scope="col" class="text-end">{{ __('Сумма') }}</th><th scope="col">{{ __('Источник') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($lines as $line)
                        <tr>
                            <td>
                                <div class="crm-table__main">{{ $line->employee?->last_name }} {{ $line->employee?->first_name }}</div>
                                <div class="crm-table__sub">{{ $line->employee?->employee_no ?? '' }}</div>
                            </td>
                            <td>{{ $line->component?->name }}</td>
                            <td>
                                <span class="crm-chip {{ $line->component?->kind?->value === 'deduction' ? 'crm-chip--red' : 'crm-chip--green' }}">
                                    {{ $crm_label('payroll_component_kind', $line->component?->kind?->value) }}
                                </span>
                            </td>
                            <td class="text-secondary small">{{ $crm_label('payroll_calculation', $line->component?->calculation?->value) }}</td>
                            <td class="text-end crm-table-num">{{ number_format((float) $line->quantity, 2, ',', ' ') }}</td>
                            <td class="text-end crm-table-num">{{ number_format((float) $line->rate, 2, ',', ' ') }}</td>
                            <td class="text-end crm-table-num fw-semibold">{{ number_format((float) $line->amount, 2, ',', ' ') }}</td>
                            <td><span class="crm-chip {{ $line->source->value === 'manual' ? 'crm-chip--orange' : 'crm-chip--grey' }}">{{ $crm_label('payroll_line_source', $line->source->value) }}</span></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8">
                                @include('partials.empty-state', [
                                    'icon' => 'calculator',
                                    'title' => __('Строк пока нет'),
                                    'text' => __('Нажмите «Рассчитать» — строки соберутся из табеля и окладов.'),
                                ])
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if ($period->calculated_at || $period->approved_at || $period->paid_at)
        <div class="card mt-3">
            <div class="card-header"><h2 class="card-title bm-section-title">{{ __('История ведомости') }}</h2></div>
            <div class="card-body">
                <div class="crm-timeline">
                    @if ($period->calculated_at)
                        <div class="crm-timeline__item">
                            <div class="crm-timeline__time">{{ $period->calculated_at->format('d.m.Y H:i') }}</div>
                            <div class="crm-timeline__title"><strong>{{ __('Рассчитано') }}</strong></div>
                            <div class="crm-timeline__text">{{ $period->calculatedBy?->name ?? '—' }} {{ __('начислено') }} {{ number_format($totals['gross'], 2, ',', ' ') }}</div>
                        </div>
                    @endif
                    @if ($period->approved_at)
                        <div class="crm-timeline__item">
                            <div class="crm-timeline__time">{{ $period->approved_at->format('d.m.Y H:i') }}</div>
                            <div class="crm-timeline__title"><strong>{{ __('Согласовано') }}</strong></div>
                            <div class="crm-timeline__text">{{ $period->approvedBy?->name ?? '—' }}</div>
                        </div>
                    @endif
                    @if ($period->paid_at)
                        <div class="crm-timeline__item">
                            <div class="crm-timeline__time">{{ $period->paid_at->format('d.m.Y H:i') }}</div>
                            <div class="crm-timeline__title"><strong>{{ __('Выплачено') }}</strong></div>
                            <div class="crm-timeline__text">{{ $period->paidBy?->name ?? '—' }} · {{ number_format($totals['net'], 2, ',', ' ') }}</div>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    @endif
@endif
@endsection
