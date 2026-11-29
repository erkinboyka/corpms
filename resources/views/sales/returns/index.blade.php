@extends('layouts.tabler')
@section('workspace_layout', 'directory')
@section('title', __('Возвраты продаж'))

@section('content')
@php
    $pageAmount = (float) $returns->sum(static fn ($return): float => (float) $return->amount);
    $pageDraft = $returns->filter(static fn ($return): bool => $return->status->value === 'draft')->count();
    $pageConfirmed = $returns->filter(static fn ($return): bool => $return->status->value === 'confirmed')->count();
    $statusChips = [
        'draft' => 'crm-chip--grey',
        'confirmed' => 'crm-chip--green',
        'cancelled' => 'crm-chip--red',
    ];
@endphp

<div class="page-header d-print-none mb-3">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Клиенты · Продажи') }}</div>
            <h1 class="page-title mt-1">{{ __('Возвраты') }}</h1>
            <div class="text-secondary mt-1">
                {{ __('Всего') }} {{ $returns->total() }} · {{ __('показаны') }} {{ $returns->firstItem() ?? 0 }}–{{ $returns->lastItem() ?? 0 }}
            </div>
        </div>
        <div class="col-auto d-print-none">
            <a class="btn btn-ghost-secondary me-1" href="{{ route('sales.orders.index') }}"><i class="ti ti-file-invoice me-1"></i>{{ __('К заказам') }}</a>
            <span class="crm-chip {{ $canManage ? 'crm-chip--green' : 'crm-chip--grey' }}">
                <i class="ti ti-{{ $canManage ? 'pencil' : 'eye' }} me-1"></i>{{ $canManage ? __('доступна правка') : __('только просмотр') }}
            </span>
        </div>
    </div>
</div>

<div class="crm-metrics mb-3">
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-rotate me-1"></i>{{ __('Всего возвратов') }}</div>
        <div class="crm-metric__value">{{ $returns->total() }}</div>
        <div class="crm-metric__hint">{{ __('по фильтру') }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-note me-1"></i>{{ __('Черновиков в выборке') }}</div>
        <div class="crm-metric__value">{{ $pageDraft }}</div>
        <div class="crm-metric__hint">{{ __('ждут проведения') }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-circle-check me-1"></i>{{ __('Проведено в выборке') }}</div>
        <div class="crm-metric__value">{{ $pageConfirmed }}</div>
        <div class="crm-metric__hint">{{ __('отражено в финансах') }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-coins me-1"></i>{{ __('Сумма в выборке') }}</div>
        <div class="crm-metric__value">{{ number_format($pageAmount, 2, ',', ' ') }}</div>
        <div class="crm-metric__hint">{{ config('corpms.sales.currency', 'TJS') }}</div>
    </div>
</div>

<form method="get" class="crm-toolbar d-print-none">
    <div class="input-icon">
        <input type="search" name="q" class="form-control crm-search-input" value="{{ $search }}" placeholder="{{ __('Номер возврата или заказа…') }}" aria-label="{{ __('Поиск возвратов') }}">
        <span class="input-icon-addon"><i class="ti ti-search"></i></span>
    </div>
    <select name="status" class="form-select" aria-label="{{ __('Статус') }}" onchange="this.form.submit()">
        <option value="">{{ __('Все статусы') }}</option>
        @foreach ($statuses as $statusCase)
            <option value="{{ $statusCase->value }}" @selected($status === $statusCase->value)>{{ $crm_label('sales_return_status', $statusCase->value) }}</option>
        @endforeach
    </select>
    <select name="per_page" class="form-select" aria-label="{{ __('Записей на странице') }}" onchange="this.form.submit()">
        @foreach ([10, 25, 50, 100] as $perPage)
            <option value="{{ $perPage }}" @selected((int) $returns->perPage() === $perPage)>{{ $perPage }} {{ __('записей') }}</option>
        @endforeach
    </select>
    <div class="crm-toolbar__spacer"></div>
    <span class="crm-toolbar__count">{{ __('Показано') }} {{ $returns->count() }} {{ __('из') }} {{ $returns->total() }}</span>
    <button class="btn btn-ghost-secondary"><i class="ti ti-search me-1"></i>{{ __('Найти') }}</button>
</form>

<div class="card">
    <div class="card-header">
        <div class="card-title">{{ __('Реестр возвратов') }}</div>
        <span class="crm-toolbar__count ms-auto">{{ __('Валюта') }}: {{ config('corpms.sales.currency', 'TJS') }}</span>
    </div>
    <div class="table-responsive">
        <table class="table table-hover table-vcenter card-table crm-thead-sticky">
            <thead>
                <tr>
                    <th scope="col">{{ __('Номер') }}</th>
                    <th scope="col">{{ __('Заказ') }}</th>
                    <th scope="col">{{ __('Статус') }}</th>
                    <th scope="col" class="text-end">{{ __('Сумма') }}</th>
                    <th scope="col">{{ __('Дата') }}</th>
                    <th scope="col" class="text-end">{{ __('Действия') }}</th>
                </tr>
            </thead>
            <tbody>
            @forelse ($returns as $return)
                <tr>
                    <td class="crm-table-num">{{ $return->number }}</td>
                    <td>
                        <a class="crm-table__main text-decoration-none" href="{{ route('sales.orders.show', $return->order_id) }}">{{ $return->order?->number ?? '—' }}</a>
                        <div class="crm-table__sub">{{ $return->reason ?: __('Причина не указана') }}</div>
                    </td>
                    <td><span class="crm-chip {{ $statusChips[$return->status->value] ?? 'crm-chip--grey' }}">{{ $crm_label('sales_return_status', $return->status->value) }}</span></td>
                    <td class="text-end crm-table-num">{{ number_format((float) $return->amount, 2, ',', ' ') }}</td>
                    <td class="text-secondary crm-table-num">{{ $return->confirmed_at?->format('d.m.Y H:i') ?? '—' }}</td>
                    <td class="text-end">
                        <a class="btn btn-sm btn-ghost-secondary crm-row-actions" href="{{ route('sales.orders.show', $return->order_id) }}" title="{{ __('Открыть заказ') }}"><i class="ti ti-chevron-right"></i></a>
                    </td>
                </tr>
            @empty
                <tr><td colspan="6">@include('partials.empty-state', ['icon' => 'rotate', 'title' => __('Возвратов нет'), 'text' => __('Оформить возврат можно на карточке отгруженного или оплаченного заказа.')])</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @if ($returns->hasPages())
        <div class="card-footer">{{ $returns->links('pagination::tabler') }}</div>
    @endif
</div>
@endsection
