@extends('layouts.tabler')
@section('title', __('Каталог KPI'))

@section('content')
<div class="page-header d-print-none mb-3">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('BI-витрина') }}</div>
            <h1 class="page-title mt-1">{{ __('Каталог KPI') }}</h1>
            <div class="text-secondary mt-1">{{ __('Определения метрик, происхождение, формула и сверка с источниками') }}</div>
        </div>
        <div class="col-auto d-print-none">
            <form method="get" class="d-inline-flex gap-2">
                <input type="month" name="month" value="{{ $month }}" class="form-control" aria-label="{{ __('Месяц') }}">
                <button class="btn btn-primary">{{ __('Показать') }}</button>
            </form>
            @if ($canManage)
                <a class="btn btn-ghost-secondary ms-1" href="{{ route('bi.catalog', ['month' => $month, 'rebuild' => 1]) }}">{{ __('Пересобрать') }}</a>
            @endif
        </div>
    </div>
</div>

<div class="crm-form__section mb-3">
    <h3>{{ __('Каталог метрик') }}</h3>
    <div class="table-responsive">
        <table class="table table-vcenter card-table">
            <thead><tr><th>{{ __('Код') }}</th><th>{{ __('Название') }}</th><th>{{ __('Ед.') }}</th><th>{{ __('Тип') }}</th><th>{{ __('Источник') }}</th><th>{{ __('Формула') }}</th></tr></thead>
            <tbody>
                @foreach ($catalog as $code => $meta)
                    <tr>
                        <td><code>{{ $code }}</code></td>
                        <td>{{ $meta['label'] }}</td>
                        <td>{{ $meta['unit'] }}</td>
                        <td>{{ $meta['kind'] }}</td>
                        <td>{{ $meta['origin'] ?? '—' }}</td>
                        <td class="text-secondary small">{{ $meta['formula'] ?? '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>

<div class="crm-form__section">
    <h3>{{ __('Сверка с источниками') }} ({{ $from }} — {{ $to }})</h3>
    <div class="table-responsive">
        <table class="table table-vcenter card-table">
            <thead><tr><th>{{ __('Метрика') }}</th><th>{{ __('BI') }}</th><th>{{ __('Источник') }}</th><th>{{ __('Разница') }}</th><th>{{ __('Статус') }}</th></tr></thead>
            <tbody>
                @foreach ($reconciliation as $row)
                    <tr>
                        <td>{{ $row['label'] }} <code class="small">{{ $row['code'] }}</code></td>
                        <td>{{ $row['bi'] }}</td>
                        <td>{{ $row['source'] }}</td>
                        <td>{{ $row['diff'] }}</td>
                        <td>
                            @if ($row['ok'])
                                <span class="crm-chip crm-chip--green">{{ __('Совпадает') }}</span>
                            @else
                                <span class="crm-chip crm-chip--red">{{ __('Расхождение') }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@endsection