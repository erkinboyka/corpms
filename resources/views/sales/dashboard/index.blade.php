@extends('layouts.tabler')
@section('workspace_layout', 'overview')
@section('title', __('Дашборд продаж'))

@section('content')
@php
    $money = static fn ($value): string => $value === null ? '—' : number_format((float) $value, 2, ',', ' ').' TJS';
    $count = static fn ($value): string => $value === null ? '—' : (string) (int) $value;
    $percent = static fn ($value): string => $value === null ? '—' : number_format((float) $value, 1, ',', ' ').'%';
    $limit = (int) request('limit', 10);
@endphp

<div class="page-header d-print-none mb-3">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Клиенты · Продажи') }}</div>
            <h1 class="page-title mt-1">{{ __('Дашборд продаж') }}</h1>
            <div class="text-secondary mt-1">
                {{ __('Область данных') }}:
                <span class="crm-chip crm-chip--cyan">{{ $report['scope']['label'] }}</span>
                {{ $report['scope']['employees'] }} {{ __('сотрудников') }}
            </div>
        </div>
        <div class="col-auto d-print-none">
            <a class="btn btn-ghost-secondary me-1" href="{{ route('sales.quotes.index') }}"><i class="ti ti-file-text me-1"></i>{{ __('Предложения') }}</a>
            <a class="btn btn-ghost-secondary me-1" href="{{ route('sales.orders.index') }}"><i class="ti ti-file-invoice me-1"></i>{{ __('Заказы') }}</a>
            <a class="btn btn-ghost-secondary" href="{{ route('sales.returns.index') }}"><i class="ti ti-rotate me-1"></i>{{ __('Возвраты') }}</a>
        </div>
    </div>
</div>

<form method="get" class="crm-toolbar d-print-none">
    <div class="input-icon">
        <input class="form-control" id="period-days" name="period_days" type="number" min="7" max="365" value="{{ (int) $report['period_days'] }}" aria-label="{{ __('Период конверсии, дней') }}">
        <span class="input-icon-addon"><i class="ti ti-calendar-event"></i></span>
    </div>
    <div class="input-icon">
        <input class="form-control" id="stale-days" name="stale_days" type="number" min="1" max="365" value="{{ (int) $report['stale_days'] }}" aria-label="{{ __('Порог застарелых сделок, дней') }}">
        <span class="input-icon-addon"><i class="ti ti-alert-circle"></i></span>
    </div>
    <select name="limit" class="form-select" aria-label="{{ __('Строк в таблицах') }}">
        @foreach ([5, 10, 20, 50] as $option)
            <option value="{{ $option }}" @selected($limit === $option)>{{ $option }} {{ __('строк') }}</option>
        @endforeach
    </select>
    <div class="crm-toolbar__spacer"></div>
    <span class="crm-toolbar__count">{{ __('Период') }} {{ (int) $report['period_days'] }} {{ __('дн.') }} · {{ __('порог SLA') }} {{ (int) $report['stale_days'] }} {{ __('дн.') }}</span>
    <button class="btn btn-ghost-secondary"><i class="ti ti-search me-1"></i>{{ __('Применить') }}</button>
</form>

<div class="crm-metrics mb-3">
    @foreach ($report['kpis'] as $kpi)
        <div class="crm-metric">
            <div class="crm-metric__label">
                <i class="ti ti-{{ $kpi['unit'] === 'money' ? 'coins' : 'chart-dots' }} me-1"></i>{{ $kpi['label'] }}
            </div>
            <div class="crm-metric__value">{{ $kpi['unit'] === 'money' ? $money($kpi['value']) : $count($kpi['value']) }}</div>
        </div>
    @endforeach
</div>

<div class="row g-3 mb-3">
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header">
                <div class="card-title">{{ __('Конверсия') }}</div>
                <span class="crm-toolbar__count ms-auto">{{ __('за выбранный период') }}</span>
            </div>
            <div class="table-responsive">
                <table class="table table-hover table-vcenter card-table crm-thead-sticky">
                    <thead><tr>
                        <th scope="col">{{ __('Этап') }}</th>
                        <th scope="col" class="text-end">{{ __('Успешно') }}</th>
                        <th scope="col" class="text-end">{{ __('Всего') }}</th>
                        <th scope="col" class="text-end">{{ __('Процент') }}</th>
                    </tr></thead>
                    <tbody>
                    @forelse ($report['conversion'] as $step)
                        <tr>
                            <td><span class="crm-table__main">{{ $step['label'] }}</span></td>
                            <td class="text-end crm-table-num">{{ (int) $step['converted'] }}</td>
                            <td class="text-end crm-table-num">{{ (int) $step['total'] }}</td>
                            <td class="text-end">
                                <span class="crm-chip {{ $step['percent'] !== null && $step['percent'] >= 50 ? 'crm-chip--green' : 'crm-chip--grey' }}">{{ $percent($step['percent']) }}</span>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4">@include('partials.empty-state', ['icon' => 'chart-funnel', 'title' => __('Данных нет'), 'text' => __('За выбранный период нет событий по воронке продаж.')])</td></tr>
                    @endforelse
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
                    <span class="crm-chip crm-chip--grey ms-auto">{{ __('Нет права crm.view') }}</span>
                @endif
            </div>
            <div class="card-body">
                @if ($report['forecast']['available'])
                    <div class="crm-metrics mb-3">
                        <div class="crm-metric">
                            <div class="crm-metric__label"><i class="ti ti-trending-up me-1"></i>{{ __('Взвешенный прогноз') }}</div>
                            <div class="crm-metric__value">{{ $money($report['forecast']['weighted_total']) }}</div>
                        </div>
                        <div class="crm-metric">
                            <div class="crm-metric__label"><i class="ti ti-briefcase me-1"></i>{{ __('Открытые сделки') }}</div>
                            <div class="crm-metric__value">{{ $money($report['forecast']['open_amount']) }}</div>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover table-vcenter card-table">
                            <thead><tr>
                                <th scope="col">{{ __('Стадия') }}</th>
                                <th scope="col" class="text-end">{{ __('Сделок') }}</th>
                                <th scope="col" class="text-end">{{ __('Вероятность') }}</th>
                                <th scope="col" class="text-end">{{ __('Прогноз') }}</th>
                            </tr></thead>
                            <tbody>
                            @forelse ($report['forecast']['by_stage'] as $row)
                                <tr>
                                    <td><span class="crm-table__main">{{ $row['name'] }}</span></td>
                                    <td class="text-end crm-table-num">{{ (int) $row['count'] }}</td>
                                    <td class="text-end crm-table-num">{{ (int) $row['probability'] }}%</td>
                                    <td class="text-end crm-table-num">{{ $money($row['weighted']) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="4">@include('partials.empty-state', ['icon' => 'target', 'title' => __('Открытых сделок нет'), 'text' => __('Прогноз появится после создания активных сделок.')])</td></tr>
                            @endforelse
                            </tbody>
                        </table>
                    </div>
                @else
                    @include('partials.empty-state', ['icon' => 'eye-off', 'title' => __('Прогноз недоступен'), 'text' => __('Для расчёта нужно право crm.view.')])
                @endif
            </div>
        </div>
    </div>
</div>

<div class="row g-3 mb-3">
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header">
                <div class="card-title">{{ __('Застарелые сделки') }}</div>
                <span class="crm-toolbar__count ms-auto">{{ __('порог') }} {{ (int) $report['stale_days'] }} {{ __('дн.') }}</span>
            </div>
            <div class="table-responsive">
                <table class="table table-hover table-vcenter card-table">
                    <thead><tr>
                        <th scope="col">{{ __('Сделка') }}</th>
                        <th scope="col">{{ __('Стадия') }}</th>
                        <th scope="col" class="text-end">{{ __('Дней без изменений') }}</th>
                        <th scope="col" class="text-end">{{ __('Сумма') }}</th>
                    </tr></thead>
                    <tbody>
                    @forelse ($report['stale_deals'] as $deal)
                        <tr>
                            <td><a class="crm-table__main text-decoration-none" href="{{ route('crm.deals.index') }}">{{ $deal['title'] }}</a></td>
                            <td><span class="crm-chip crm-chip--grey">{{ $deal['stage'] }}</span></td>
                            <td class="text-end crm-table-num">
                                {{ $deal['days_stale'] === null ? '—' : (int) $deal['days_stale'] }}
                                @if ($deal['sla_breached'])<i class="ti ti-alert-triangle text-danger ms-1" aria-label="{{ __('SLA нарушен') }}"></i>@endif
                            </td>
                            <td class="text-end crm-table-num">{{ $money($deal['amount']) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4">@include('partials.empty-state', ['icon' => 'circle-check', 'title' => __('Застарелых сделок нет'), 'text' => __('Все активные сделки обновлялись в пределах порога.')])</td></tr>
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
                <span class="crm-toolbar__count ms-auto">{{ __('взвешенно по вероятности стадии') }}</span>
            </div>
            <div class="table-responsive">
                <table class="table table-hover table-vcenter card-table">
                    <thead><tr>
                        <th scope="col">{{ __('Месяц') }}</th>
                        <th scope="col" class="text-end">{{ __('Сделок') }}</th>
                        <th scope="col" class="text-end">{{ __('Сумма') }}</th>
                        <th scope="col" class="text-end">{{ __('Прогноз') }}</th>
                    </tr></thead>
                    <tbody>
                    @forelse ($report['forecast']['by_month'] as $row)
                        <tr>
                            <td><span class="crm-table__main">{{ $row['month'] === 'unscheduled' ? __('Без даты') : $row['month'] }}</span></td>
                            <td class="text-end crm-table-num">{{ (int) $row['count'] }}</td>
                            <td class="text-end crm-table-num">{{ $money($row['amount']) }}</td>
                            <td class="text-end crm-table-num">{{ $money($row['weighted']) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4">@include('partials.empty-state', ['icon' => 'calendar-event', 'title' => __('Данных нет'), 'text' => __('Нет сделок с планируемой датой закрытия.')])</td></tr>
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
        <span class="crm-chip {{ (int) $report['reconciliation']['total'] > 0 ? 'crm-chip--red' : 'crm-chip--green' }} ms-auto">
            {{ __('Отклонений') }}: {{ (int) $report['reconciliation']['total'] }}
        </span>
    </div>
    <div class="table-responsive">
        <table class="table table-hover table-vcenter card-table crm-thead-sticky">
            <thead><tr>
                <th scope="col">{{ __('Проверка') }}</th>
                <th scope="col" class="text-end">{{ __('Найдено') }}</th>
                <th scope="col">{{ __('Примеры') }}</th>
            </tr></thead>
            <tbody>
            @foreach ($report['reconciliation'] as $key => $check)
                @continue($key === 'total')
                <tr>
                    <td><span class="crm-table__main">{{ $check['label'] }}</span></td>
                    <td class="text-end crm-table-num">
                        <span class="crm-chip {{ (int) $check['count'] > 0 ? 'crm-chip--red' : 'crm-chip--green' }}">{{ (int) $check['count'] }}</span>
                    </td>
                    <td>
                        @forelse ($check['items'] as $item)
                            <div class="crm-table__sub">{{ $item['message'] }}</div>
                        @empty
                            <span class="text-secondary">—</span>
                        @endforelse
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>
@endsection
