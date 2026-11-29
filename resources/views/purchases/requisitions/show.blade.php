@extends('layouts.tabler')
@section('workspace_layout', 'record')

@section('title', __('Заявка') . ' ' . $requisition->number)

@section('content')
<div class="page-header d-print-none">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Склад') }} · {{ __('Закупки') }} · {{ __('Заявка') }}</div>
            <h1 class="page-title mt-1">{{ $requisition->number }} — {{ $requisition->title }}</h1>
            <div class="text-secondary mt-1">
                {{ __('Склад') }} {{ $requisition->warehouse?->name ?? '—' }} ·
                {{ __('Заявитель') }} {{ $requisition->requester ? trim($requisition->requester->last_name.' '.$requisition->requester->first_name) : '—' }}
            </div>
        </div>
        <div class="col-auto d-print-none">
            <a class="btn btn-ghost-secondary" href="{{ route('purchases.requisitions.index') }}"><i class="ti ti-arrow-left me-1"></i>{{ __('К списку') }}</a>
            @can('checkBoxPermission', 'purchases.manage')
                @if ($requisition->status->value === 'draft')
                    <form method="post" action="{{ route('purchases.requisitions.submit', $requisition) }}" class="d-inline">@csrf
                        <button class="btn btn-ghost-secondary me-1"><i class="ti ti-send me-1"></i>{{ __('Отправить') }}</button>
                    </form>
                @endif
                @if (in_array($requisition->status->value, ['draft', 'submitted'], true))
                    <form method="post" action="{{ route('purchases.requisitions.cancel', $requisition) }}" class="d-inline" data-confirm="{{ __('Отменить заявку') }} {{ $requisition->number }}?" data-confirm-danger="1">@csrf
                        <button class="btn btn-ghost-danger"><i class="ti ti-x me-1"></i>{{ __('Отменить') }}</button>
                    </form>
                @endif
                @if ($requisition->status->value === 'approved')
                    <form method="post" action="{{ route('purchases.requisitions.convert', $requisition) }}" class="d-inline">@csrf
                        <button class="btn btn-primary"><i class="ti ti-file-export me-1"></i>{{ __('Создать заказ') }}</button>
                    </form>
                @endif
            @endcan
            @can('checkBoxPermission', 'purchases.approve')
                @if ($requisition->status->value === 'submitted')
                    <form method="post" action="{{ route('purchases.requisitions.approve', $requisition) }}" class="d-inline">@csrf
                        <button class="btn btn-ghost-green"><i class="ti ti-check me-1"></i>{{ __('Согласовать') }}</button>
                    </form>
                @endif
            @endcan
        </div>
    </div>
</div>

@php
    $chip = match ($requisition->status->value) {
        'draft' => 'crm-chip--grey',
        'submitted' => '',
        'approved', 'converted' => 'crm-chip--green',
        default => 'crm-chip--red',
    };
@endphp
<div class="crm-metrics">
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-clipboard"></i>{{ __('Статус') }}</div>
        <div class="crm-metric__value" style="font-size: 1.1rem; padding-top: 6px;"><span class="crm-chip {{ $chip }}">{{ $requisition->status->label() }}</span></div>
        <div class="crm-metric__hint">{{ __('текущее состояние') }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-calendar"></i>{{ __('Нужна к') }}</div>
        <div class="crm-metric__value" style="font-size: 1.1rem; padding-top: 6px;">{{ $requisition->needed_by_date?->format('d.m.Y') ?? '—' }}</div>
        <div class="crm-metric__hint">{{ __('валюта') }} {{ $requisition->currency }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-building-store"></i>{{ __('Подразделение') }}</div>
        <div class="crm-metric__value" style="font-size: 1.1rem; padding-top: 6px;">{{ $requisition->department?->name ?? '—' }}</div>
        <div class="crm-metric__hint">{{ __('отдел заявителя') }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-truck-delivery"></i>{{ __('Предложения') }}</div>
        <div class="crm-metric__value" style="font-size: 1.1rem; padding-top: 6px;">{{ $requisition->quotes->count() }}</div>
        <div class="crm-metric__hint">{{ __('выбрано') }} {{ $requisition->selectedQuote?->number ?? '—' }}</div>
    </div>
</div>

@if ($requisition->notes || $requisition->single_source_reason || $requisition->rejected_reason)
<div class="card mb-3">
    <div class="card-body">
        @if ($requisition->notes)<div class="mb-1"><strong>{{ __('Примечание') }}:</strong> {{ $requisition->notes }}</div>@endif
        @if ($requisition->single_source_reason)<div class="mb-1"><strong>{{ __('Причина единственного поставщика') }}:</strong> {{ $requisition->single_source_reason }}</div>@endif
        @if ($requisition->rejected_reason)<div><strong>{{ __('Причина отклонения') }}:</strong> {{ $requisition->rejected_reason }}</div>@endif
    </div>
</div>
@endif

<div class="card mb-3">
    <div class="card-header"><div class="card-title">{{ __('Позиции заявки') }}</div></div>
    <div class="table-responsive">
        <table class="table table-sm table-vcenter card-table">
            <thead><tr>
                <th>{{ __('Наименование') }}</th>
                <th>{{ __('Характеристика') }}</th>
                <th class="text-end">{{ __('Кол-во') }}</th>
                <th>{{ __('Ед.') }}</th>
                <th class="text-end">{{ __('Оценка') }}</th>
            </tr></thead>
            <tbody>
                @forelse ($requisition->items as $item)
                    <tr>
                        <td>{{ $item->name }}</td>
                        <td>{{ $item->specification ?? '—' }}</td>
                        <td class="text-end">{{ rtrim(rtrim(number_format((float) $item->quantity, 3, '.', ''), '0'), '.') }}</td>
                        <td>{{ $item->unit ?? '—' }}</td>
                        <td class="text-end">{{ number_format((float) $item->estimated_price, 2, ',', ' ') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5">@include('partials.empty-state', ['icon' => 'list', 'title' => __('Позиций нет'), 'text' => __('Добавьте позиции при создании заявки.')])</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="card mb-3">
    <div class="card-header"><div class="card-title">{{ __('Сравнение предложений') }}</div></div>
    <div class="table-responsive">
        <table class="table table-sm table-vcenter card-table">
            <thead><tr>
                <th>{{ __('Номер') }}</th>
                <th>{{ __('Поставщик') }}</th>
                <th class="text-end">{{ __('Сумма') }}</th>
                <th class="text-end">{{ __('Срок, дн.') }}</th>
                <th>{{ __('Условия оплаты') }}</th>
                <th>{{ __('Статус') }}</th>
                <th class="text-end">{{ __('Действия') }}</th>
            </tr></thead>
            <tbody>
                @forelse ($quotes as $quote)
                    @php
                        $quoteChip = match ($quote->status->value) {
                            'selected' => 'crm-chip--green',
                            'submitted' => '',
                            default => 'crm-chip--grey',
                        };
                    @endphp
                    <tr>
                        <td>{{ $quote->number }}</td>
                        <td>{{ $quote->supplier?->name ?? '—' }}</td>
                        <td class="text-end">{{ number_format((float) $quote->total, 2, ',', ' ') }} {{ $quote->currency }}</td>
                        <td class="text-end">{{ $quote->lead_time_days ?? '—' }}</td>
                        <td>{{ $quote->payment_terms ?? '—' }}</td>
                        <td><span class="crm-chip {{ $quoteChip }}">{{ $quote->status->label() }}</span></td>
                        <td class="text-end">
                            @can('checkBoxPermission', 'purchases.manage')
                                @if ($quote->status->value === 'draft')
                                    <form method="post" action="{{ route('purchases.quotes.submit', $quote) }}" class="d-inline">@csrf
                                        <button class="btn btn-sm btn-ghost-secondary" title="{{ __('Подать') }}"><i class="ti ti-send"></i></button>
                                    </form>
                                    <form method="post" action="{{ route('purchases.quotes.reject', $quote) }}" class="d-inline">@csrf
                                        <button class="btn btn-sm btn-ghost-danger" title="{{ __('Отклонить') }}"><i class="ti ti-x"></i></button>
                                    </form>
                                @endif
                                @if ($quote->status->value === 'submitted')
                                    <form method="post" action="{{ route('purchases.quotes.select', $quote) }}" class="d-inline">@csrf
                                        <button class="btn btn-sm btn-ghost-green" title="{{ __('Выбрать') }}"><i class="ti ti-check"></i></button>
                                    </form>
                                    <form method="post" action="{{ route('purchases.quotes.reject', $quote) }}" class="d-inline">@csrf
                                        <button class="btn btn-sm btn-ghost-danger" title="{{ __('Отклонить') }}"><i class="ti ti-x"></i></button>
                                    </form>
                                @endif
                            @endcan
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7">@include('partials.empty-state', ['icon' => 'file-description', 'title' => __('Предложений пока нет'), 'text' => __('Добавьте предложения поставщиков для сравнения.')])</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

@if ($requisition->status->value === 'submitted')
    @can('checkBoxPermission', 'purchases.manage')
    <div class="card mb-3">
        <div class="card-header"><div class="card-title">{{ __('Добавить предложение') }}</div></div>
        <div class="card-body">
            <form method="post" action="{{ route('purchases.quotes.store', $requisition) }}" class="crm-form__row">
                @csrf
                <div class="crm-form__field">
                    <label class="form-label" for="quote-supplier">{{ __('Поставщик') }}<span class="req">*</span></label>
                    <select id="quote-supplier" name="supplier_id" class="form-select" required>
                        @foreach ($suppliers as $supplier)
                            <option value="{{ $supplier->id }}">{{ $supplier->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="crm-form__field">
                    <label class="form-label" for="quote-item">{{ __('Позиция заявки') }}<span class="req">*</span></label>
                    <select id="quote-item" name="items[0][requisition_item_id]" class="form-select" required>
                        @foreach ($requisition->items as $item)
                            <option value="{{ $item->id }}">{{ $item->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="crm-form__field">
                    <label class="form-label">{{ __('Кол-во') }}<span class="req">*</span></label>
                    <input type="number" name="items[0][quantity]" class="form-control" step="0.001" min="0.001" value="1" required>
                </div>
                <div class="crm-form__field">
                    <label class="form-label">{{ __('Цена') }}<span class="req">*</span></label>
                    <input type="number" name="items[0][unit_price]" class="form-control" step="0.01" min="0" value="0" required>
                </div>
                <div class="crm-form__field">
                    <label class="form-label">{{ __('Срок, дн.') }}</label>
                    <input type="number" name="lead_time_days" class="form-control" min="0" value="0">
                </div>
                <div class="crm-form__field d-flex align-items-end">
                    <button type="submit" class="btn btn-primary"><i class="ti ti-plus me-1"></i>{{ __('Добавить') }}</button>
                </div>
            </form>
        </div>
    </div>
    @endcan
@endif

@if ($requisition->status->value === 'submitted')
    @can('checkBoxPermission', 'purchases.manage')
    <div class="card">
        <div class="card-header"><div class="card-title">{{ __('Отклонить заявку') }}</div></div>
        <div class="card-body">
            <form method="post" action="{{ route('purchases.requisitions.reject', $requisition) }}" class="crm-form__row">
                @csrf
                <div class="crm-form__field">
                    <label class="form-label" for="req-reason">{{ __('Причина') }}</label>
                    <input type="text" id="req-reason" name="rejected_reason" class="form-control" maxlength="2000">
                </div>
                <div class="crm-form__field d-flex align-items-end">
                    <button type="submit" class="btn btn-ghost-danger"><i class="ti ti-x me-1"></i>{{ __('Отклонить') }}</button>
                </div>
            </form>
        </div>
    </div>
    @endcan
@endif

@if ($requisition->convertedOrder)
    <div class="card">
        <div class="card-body">
            {{ __('Создан заказ') }}
            <a href="{{ route('purchases.show', $requisition->convertedOrder) }}">{{ $requisition->convertedOrder->number }}</a>
            — {{ $crm_label('purchase_order_status', $requisition->convertedOrder->status->value) }}
        </div>
    </div>
@endif
@endsection
