@extends('layouts.tabler')
@section('workspace_layout', 'ledger')

@section('title', __('Финансы — прогноз денежного потока'))

@section('content')
@php
    $money = static fn (mixed $value): string => $value === null ? '—' : number_format((float) $value, 2, ',', ' ');
@endphp
<div class="page-header d-print-none">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Финансы') }}</div>
            <h1 class="page-title mt-1">{{ __('Прогноз денежного потока') }}</h1>
            <div class="text-secondary mt-1">{{ __('Остатки и проведённые потоки по месяцам и валютам') }}</div>
        </div>
    </div>
</div>

<form method="get" class="crm-toolbar">
    <input type="month" name="from" class="form-control" value="{{ substr($from ?? $forecast['from'], 0, 7) }}" aria-label="{{ __('Начало прогноза') }}" onchange="this.form.submit()">
    <select name="months" class="form-select" aria-label="{{ __('Месяцев') }}" onchange="this.form.submit()">
        @for ($option = 1; $option <= 12; $option++)
            <option value="{{ $option }}" @selected((int) $months === $option)>{{ $option }} {{ __('мес.') }}</option>
        @endfor
    </select>
    <button class="btn btn-ghost-secondary"><i class="ti ti-filter me-1"></i>{{ __('Показать') }}</button>
</form>

<div class="card mb-3">
    <div class="table-responsive">
        <table data-record-key="1" class="table table-hover table-vcenter card-table">
            <thead>
                <tr>
                    <th scope="col">{{ __('Месяц') }}</th>
                    <th scope="col">{{ __('Валюта') }}</th>
                    <th scope="col" class="text-end">{{ __('Начало') }}</th>
                    <th scope="col" class="text-end">{{ __('Приход') }}</th>
                    <th scope="col" class="text-end">{{ __('Расход') }}</th>
                    <th scope="col" class="text-end">{{ __('Нетто') }}</th>
                    <th scope="col" class="text-end">{{ __('Конец') }}</th>
                    <th scope="col" class="text-end">{{ __('В ') }}{{ $forecast['base_currency'] }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($forecast['months'] as $month)
                    @foreach ($month['by_currency'] as $currency => $values)
                        <tr>
                            <td class="text-secondary">{{ $month['month'] }}</td>
                            <td>{{ $currency }}</td>
                            <td class="text-end">{{ $money($values['opening']) }}</td>
                            <td class="text-end text-success">{{ $money($values['income']) }}</td>
                            <td class="text-end text-danger">{{ $money($values['expense']) }}</td>
                            <td class="text-end">{{ $money($values['net']) }}</td>
                            <td class="text-end fw-semibold">{{ $money($values['closing']) }}</td>
                            <td class="text-end">
                                @if ($loop->first)
                                    @if ($month['base_currency_totals'] === null)
                                        —
                                    @else
                                        {{ $money($month['base_currency_totals']['closing']) }}
                                    @endif
                                @endif
                            </td>
                        </tr>
                    @endforeach
                @empty
                    <tr><td colspan="8">@include('partials.empty-state', ['icon' => 'chart-bar', 'title' => __('Прогноз пуст'), 'text' => __('Нет счетов и операций за выбранный период.')])</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="card mb-3">
    <div class="card-header"><div class="card-title">{{ __('Ожидаемые документы без валюты') }}</div></div>
    <div class="table-responsive">
        <table data-record-key="0" class="table table-hover table-vcenter card-table">
            <thead>
                <tr>
                    <th scope="col">{{ __('Месяц') }}</th>
                    <th scope="col" class="text-end">{{ __('Ожидаемые поступления') }}</th>
                    <th scope="col" class="text-end">{{ __('Ожидаемые платежи') }}</th>
                    <th scope="col">{{ __('Валюта') }}</th>
                    <th scope="col">{{ __('Конвертация') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($forecast['legacy_documents'] as $monthKey => $legacy)
                    <tr>
                        <td class="text-secondary">{{ $monthKey }}</td>
                        <td class="text-end">{{ $money($legacy['receipts']) }}</td>
                        <td class="text-end">{{ $money($legacy['payments']) }}</td>
                        <td>{{ $legacy['currency'] ?? '—' }}</td>
                        <td>{{ $legacy['converted'] ?? '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5">@include('partials.empty-state', ['icon' => 'file', 'title' => __('Документов нет'), 'text' => __('В окне прогноза нет неоплаченных выставленных счетов.')])</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="card-footer text-secondary small">{{ __('У legacy-счетов нет валюты: суммы не добавляются к валютным потокам и не конвертируются.') }}</div>
</div>

<div class="card">
    <div class="card-header"><div class="card-title">{{ __('Ограничения') }}</div></div>
    <div class="card-body text-secondary small">
        <ul class="mb-0">
            @foreach ($forecast['limits'] as $limit)
                <li>{{ $limit }}</li>
            @endforeach
        </ul>
    </div>
</div>
@endsection
