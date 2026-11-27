@extends('layouts.tabler')
@section('workspace_layout', 'record')
@section('title', __('Дашборд продаж'))

@section('content')
@php
    $money = static fn ($value): string => $value === null ? '—' : number_format((float) $value, 2, ',', ' ').' TJS';
    $count = static fn ($value): string => $value === null ? '—' : (string) (int) $value;
    $percent = static fn ($value): string => $value === null ? '—' : number_format((float) $value, 1, ',', ' ').'%';
@endphp

<div class="page-header d-print-none">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Клиенты · Продажи') }}</div>
            <h1 class="page-title mt-1">{{ __('Дашборд продаж') }}</h1>
            <div class="text-muted">{{ __('Область данных') }}: {{ $report['scope']['label'] }} · {{ $report['scope']['employees'] }} {{ __('сотрудников') }}</div>
        </div>
        <div class="col-auto">
            <a class="btn btn-ghost-secondary me-1" href="{{ route('sales.quotes.index') }}">{{ __('Предложения') }}</a>
            <a class="btn btn-ghost-secondary me-1" href="{{ route('sales.orders.index') }}">{{ __('Заказы') }}</a>
            <a class="btn btn-ghost-secondary" href="{{ route('sales.returns.index') }}">{{ __('Возвраты') }}</a>
        </div>
    </div>
</div>

<div class="card mb-3">
    <div class="card-body">
        <form method="get" class="row g-2 align-items-end">
            <div class="col-sm-4 col-md-3">
                <label class="form-label" for="period-days">{{ __('Период конверсии, дней') }}</label>
                <input class="form-control" id="period-days" name="period_days" type="number" min="7" max="365" value="{{ (int) $report['period_days'] }}">
            </div>
            <div class="col-sm-4 col-md-3">
                <label class="form-label" for="stale-days">{{ __('Порог застарелых сделок, дней') }}</label>
                <input class="form-control" id="stale-days" name="stale_days" type="number" min="1" max="365" value="{{ (int) $report['stale_days'] }}">
            </div>
            <div class="col-auto">
                <button class="btn btn-primary">{{ __('Применить') }}</button>
            </div>
        </form>
    </div>
</div>

<div class="row row-cards mb-3">
    @foreach ($report['kpis'] as $kpi)
        <div class="col-sm-6 col-lg-3">
            <div class="card">
                <div class="card-body">
                    <div class="text-muted">{{ $kpi['label'] }}</div>
                    <div class="h3 mb-0">{{ $kpi['unit'] === 'money' ? $money($kpi['value']) : $count($kpi['value']) }}</div>
                </div>
            </div>
        </div>
    @endforeach
</div>

<div class="row row-cards mb-3">
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><div class="card-title">{{ __('Конверсия') }}</div></div>
            <div class="table-responsive">
                <table class="table table-vcenter card-table">
                    <thead><tr><th>{{ __('Этап') }}</th><th class="text-end">{{ __('Успешно') }}</th><th class="text-end">{{ __('Всего') }}</th><th class="text-end">{{ __('Процент') }}</th></tr></thead>
                    <tbody>
                    @foreach ($report['conversion'] as $step)
                        <tr>
                            <td>{{ $step['label'] }}</td>
                            <td class="text-end">{{ (int) $step['converted'] }}</td>
                            <td class="text-end">{{ (int) $step['total'] }}</td>
                            <td class="text-end">{{ $percent($step['percent']) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header">
                <div class="card-title">{{ __('Прогноз по воронке') }}</div>
                @if (! $report['can_view_crm'])
                    <span class="text-muted ms-auto">{{ __('Нет права crm.view') }}</span>
                @endif
            </div>
            <div class="card-body">
                @if ($report['forecast']['available'])
                    <p class="mb-3">{{ __('Взвешенный прогноз') }}: <strong>{{ $money($report['forecast']['weighted_total']) }}</strong> · {{ __('Открытые сделки') }}: {{ $money($report['forecast']['open_amount']) }}</p>
                    <div class="table-responsive">
                        <table class="table table-sm table-vcenter card-table">
                            <thead><tr><th>{{ __('Стадия') }}</th><th class="text-end">{{ __('Сделок') }}</th><th class="text-end">{{ __('Вероятность') }}</th><th class="text-end">{{ __('Прогноз') }}</th></tr></thead>
                            <tbody>
                            @forelse ($report['forecast']['by_stage'] as $row)
                                <tr>
                                    <td>{{ $row['name'] }}</td>
                                    <td class="text-end">{{ (int) $row['count'] }}</td>
                                    <td class="text-end">{{ (int) $row['probability'] }}%</td>
                                    <td class="text-end">{{ $money($row['weighted']) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="text-muted">{{ __('Открытых сделок нет') }}</td></tr>
                            @endforelse
                            </tbody>
                        </table>
                    </div>
                @else
                    <div class="text-muted">{{ __('Прогноз недоступен без права crm.view') }}</div>
                @endif
            </div>
        </div>
    </div>
</div>

<div class="row row-cards mb-3">
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><div class="card-title">{{ __('Застарелые сделки') }}</div></div>
            <div class="table-responsive">
                <table class="table table-sm table-vcenter card-table">
                    <thead><tr><th>{{ __('Сделка') }}</th><th>{{ __('Стадия') }}</th><th class="text-end">{{ __('Дней без изменений') }}</th><th class="text-end">{{ __('Сумма') }}</th></tr></thead>
                    <tbody>
                    @forelse ($report['stale_deals'] as $deal)
                        <tr>
                            <td><a href="{{ route('crm.deals.index') }}">{{ $deal['title'] }}</a></td>
                            <td>{{ $deal['stage'] }}</td>
                            <td class="text-end">{{ $deal['days_stale'] === null ? '—' : (int) $deal['days_stale'] }}@if ($deal['sla_breached']) <i class="ti ti-alert-triangle text-danger" aria-label="{{ __('SLA нарушен') }}"></i>@endif</td>
                            <td class="text-end">{{ $money($deal['amount']) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="text-muted">{{ __('Застарелых сделок нет') }}</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header">
                <div class="card-title">{{ __('Прогноз по дате закрытия') }}</div>
                <div class="ms-auto text-muted">{{ __('Взвешенно по вероятности стадии') }}</div>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-vcenter card-table">
                    <thead><tr><th>{{ __('Месяц') }}</th><th class="text-end">{{ __('Сделок') }}</th><th class="text-end">{{ __('Сумма') }}</th><th class="text-end">{{ __('Прогноз') }}</th></tr></thead>
                    <tbody>
                    @forelse ($report['forecast']['by_month'] as $row)
                        <tr>
                            <td>{{ $row['month'] === 'unscheduled' ? __('Без даты') : $row['month'] }}</td>
                            <td class="text-end">{{ (int) $row['count'] }}</td>
                            <td class="text-end">{{ $money($row['amount']) }}</td>
                            <td class="text-end">{{ $money($row['weighted']) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="text-muted">{{ __('Данных нет') }}</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <div class="card-title">{{ __('Сверка цепочки продаж') }}</div>
        <div class="ms-auto text-muted">{{ __('Отклонений') }}: {{ (int) $report['reconciliation']['total'] }}</div>
    </div>
    <div class="table-responsive">
        <table class="table table-vcenter card-table">
            <thead><tr><th>{{ __('Проверка') }}</th><th class="text-end">{{ __('Найдено') }}</th><th>{{ __('Примеры') }}</th></tr></thead>
            <tbody>
            @foreach ($report['reconciliation'] as $key => $check)
                @if ($key === 'total')
                    @continue
                @endif
                <tr>
                    <td>{{ $check['label'] }}</td>
                    <td class="text-end">{{ (int) $check['count'] }}</td>
                    <td>
                        @forelse ($check['items'] as $item)
                            <div>{{ $item['message'] }}</div>
                        @empty
                            <span class="text-muted">—</span>
                        @endforelse
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>
@endsection
