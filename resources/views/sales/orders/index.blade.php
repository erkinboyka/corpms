@extends('layouts.tabler')
@section('workspace_layout', 'directory')
@section('title', __('Заказы продаж'))

@section('content')
@php
    $pageTotal = (float) $orders->sum(static fn ($order): float => (float) $order->total);
    $pageOpen = $orders->filter(static fn ($order): bool => ! $order->status->isClosed())->count();
    $pageShipped = $orders->filter(static fn ($order): bool => $order->shipped_at !== null)->count();
    $pageDraft = $orders->filter(static fn ($order): bool => $order->status->value === 'draft')->count();
    $statusChips = [
        'draft' => 'crm-chip--grey',
        'confirmed' => 'crm-chip--cyan',
        'invoiced' => 'crm-chip--cyan',
        'shipped' => 'crm-chip--green',
        'paid' => 'crm-chip--green',
        'cancelled' => 'crm-chip--red',
        'returned' => 'crm-chip--red',
    ];
@endphp

<div class="page-header d-print-none mb-3">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Клиенты · Продажи') }}</div>
            <h1 class="page-title mt-1">{{ __('Заказы покупателей') }}</h1>
            <div class="text-secondary mt-1">
                {{ __('Всего') }} {{ $orders->total() }} · {{ __('показаны') }} {{ $orders->firstItem() ?? 0 }}–{{ $orders->lastItem() ?? 0 }}
            </div>
        </div>
        <div class="col-auto d-print-none">
            <a class="btn btn-ghost-secondary me-1" href="{{ route('sales.quotes.index') }}"><i class="ti ti-file-text me-1"></i>{{ __('Предложения') }}</a>
            <a class="btn btn-ghost-secondary me-1" href="{{ route('sales.returns.index') }}"><i class="ti ti-rotate me-1"></i>{{ __('Возвраты') }}</a>
            @if ($canManage)
                <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#newOrder"><i class="ti ti-plus me-1"></i>{{ __('Новый заказ') }}</button>
            @endif
        </div>
    </div>
</div>

<div class="crm-metrics mb-3">
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-file-invoice me-1"></i>{{ __('Всего заказов') }}</div>
        <div class="crm-metric__value">{{ $orders->total() }}</div>
        <div class="crm-metric__hint">{{ __('по фильтру') }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-eye me-1"></i>{{ __('Открытых в выборке') }}</div>
        <div class="crm-metric__value">{{ $pageOpen }}</div>
        <div class="crm-metric__hint">{{ $pageDraft }} {{ __('черновиков') }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-truck me-1"></i>{{ __('Отгружено в выборке') }}</div>
        <div class="crm-metric__value">{{ $pageShipped }}</div>
        <div class="crm-metric__hint">{{ __('с датой отгрузки') }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-coins me-1"></i>{{ __('Сумма в выборке') }}</div>
        <div class="crm-metric__value">{{ number_format($pageTotal, 2, ',', ' ') }}</div>
        <div class="crm-metric__hint">{{ config('corpms.sales.currency', 'TJS') }}</div>
    </div>
</div>

<form method="get" class="crm-toolbar d-print-none">
    <div class="input-icon">
        <input type="search" name="q" class="form-control crm-search-input" value="{{ $search }}" placeholder="{{ __('Номер или клиент…') }}" aria-label="{{ __('Поиск заказов') }}">
        <span class="input-icon-addon"><i class="ti ti-search"></i></span>
    </div>
    <select name="status" class="form-select" aria-label="{{ __('Статус') }}" data-auto-submit>
        <option value="open" @selected($status === 'open')>{{ __('Открытые') }}</option>
        <option value="all" @selected($status === 'all')>{{ __('Все') }}</option>
        @foreach ($statuses as $statusCase)
            <option value="{{ $statusCase->value }}" @selected($status === $statusCase->value)>{{ $crm_label('sales_order_status', $statusCase->value) }}</option>
        @endforeach
    </select>
    <select name="per_page" class="form-select" aria-label="{{ __('Записей на странице') }}" data-auto-submit>
        @foreach ([10, 25, 50, 100] as $perPage)
            <option value="{{ $perPage }}" @selected((int) $orders->perPage() === $perPage)>{{ $perPage }} {{ __('записей') }}</option>
        @endforeach
    </select>
    <div class="crm-toolbar__spacer"></div>
    <span class="crm-toolbar__count">{{ __('Показано') }} {{ $orders->count() }} {{ __('из') }} {{ $orders->total() }}</span>
    <button class="btn btn-ghost-secondary"><i class="ti ti-search me-1"></i>{{ __('Найти') }}</button>
</form>

<div class="card">
    <div class="card-header">
        <div class="card-title">{{ __('Реестр заказов') }}</div>
        <span class="crm-toolbar__count ms-auto">{{ __('Валюта') }}: {{ config('corpms.sales.currency', 'TJS') }}</span>
    </div>
    <div class="table-responsive">
        <table class="table table-hover table-vcenter card-table crm-thead-sticky">
            <thead>
                <tr>
                    <th scope="col">{{ __('Номер') }}</th>
                    <th scope="col">{{ __('Клиент') }}</th>
                    <th scope="col">{{ __('Статус') }}</th>
                    <th scope="col" class="text-end">{{ __('Сумма') }}</th>
                    <th scope="col">{{ __('Отгрузка') }}</th>
                    <th scope="col" class="text-end">{{ __('Действия') }}</th>
                </tr>
            </thead>
            <tbody>
            @forelse ($orders as $order)
                <tr>
                    <td><a class="crm-table__main text-decoration-none" href="{{ route('sales.orders.show', $order) }}">{{ $order->number }}</a></td>
                    <td>
                        <div class="crm-table__main">{{ $order->client?->name ?? '—' }}</div>
                        <div class="crm-table__sub">{{ $order->warehouse?->name ?? __('Склад не указан') }}</div>
                    </td>
                    <td><span class="crm-chip {{ $statusChips[$order->status->value] ?? 'crm-chip--grey' }}">{{ $crm_label('sales_order_status', $order->status->value) }}</span></td>
                    <td class="text-end crm-table-num">{{ number_format((float) $order->total, 2, ',', ' ') }}</td>
                    <td class="text-secondary crm-table-num">{{ $order->shipped_at?->format('d.m.Y') ?? '—' }}</td>
                    <td class="text-end">
                        <a class="btn btn-sm btn-ghost-secondary crm-row-actions" href="{{ route('sales.orders.show', $order) }}" title="{{ __('Открыть') }}"><i class="ti ti-chevron-right"></i></a>
                    </td>
                </tr>
            @empty
                <tr><td colspan="6">@include('partials.empty-state', ['icon' => 'file-invoice', 'title' => __('Заказов нет'), 'text' => __('Создайте заказ вручную или сконвертируйте принятое предложение.')])</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @if ($orders->hasPages())
        <div class="card-footer">{{ $orders->links('pagination::tabler') }}</div>
    @endif
</div>

@if ($canManage)
<div class="modal modal-blur fade" id="newOrder" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable" role="document">
        <form class="modal-content" method="post" action="{{ route('sales.orders.store') }}" data-submit-guard>
            @csrf
            <div class="modal-header"><h5 class="modal-title">{{ __('Новый заказ') }}</h5></div>
            <div class="modal-body">
                <div class="crm-form__section">
                    <h3>{{ __('Клиент и склад') }}</h3>
                    <div class="crm-form__desc">{{ __('Откуда отгружаем, кому и когда — без прокрутки длинной формы') }}</div>
                    <div class="crm-form__row crm-form__row--3">
                        <div class="crm-form__field">
                            <label class="form-label" for="no-client">{{ __('Клиент') }}<span class="req">*</span></label>
                            <select id="no-client" name="client_id" class="form-select" required>
                                <option value="">{{ __('Выберите клиента') }}</option>
                                @foreach ($clients as $client)
                                    <option value="{{ $client->id }}" @selected((string) old('client_id') === (string) $client->id)>{{ $client->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="crm-form__field">
                            <label class="form-label" for="no-warehouse">{{ __('Склад отгрузки') }}<span class="req">*</span></label>
                            <select id="no-warehouse" name="warehouse_id" class="form-select" required>
                                <option value="">{{ __('Выберите склад') }}</option>
                                @foreach ($warehouses as $warehouse)
                                    <option value="{{ $warehouse->id }}" @selected((string) old('warehouse_id') === (string) $warehouse->id)>{{ $warehouse->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="crm-form__field">
                            <label class="form-label" for="no-date">{{ __('Дата заказа') }}</label>
                            <input id="no-date" name="order_date" type="date" class="form-control" value="{{ old('order_date', now()->toDateString()) }}">
                        </div>
                    </div>
                    <div class="crm-form__row">
                        <div class="crm-form__field">
                            <label class="form-label" for="no-notes">{{ __('Примечание') }}</label>
                            <input id="no-notes" name="notes" type="text" class="form-control" value="{{ old('notes') }}" maxlength="2000" placeholder="{{ __('Коротко о заказе') }}">
                        </div>
                    </div>
                </div>

                <div class="crm-form__section mb-0">
                    <h3>{{ __('Позиции') }}</h3>
                    <div class="crm-form__desc">{{ __('Количество и цена обязательны; скидка и ставка — по необходимости') }}</div>
                    <div data-order-items>
                        <div class="row g-2 align-items-end mb-2 sale-item-row">
                            <div class="col-md-4">
                                <label class="form-label">{{ __('Товар / услуга') }}</label>
                                <select name="items[0][product_id]" class="form-select">
                                    <option value="">{{ __('Произвольная позиция') }}</option>
                                    @foreach ($products as $product)
                                        <option value="{{ $product->id }}">{{ $product->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-2"><label class="form-label">{{ __('Название') }}</label>
                                <input name="items[0][name]" class="form-control" maxlength="255" placeholder="{{ __('если не выбран товар') }}"></div>
                            <div class="col-md-1"><label class="form-label">{{ __('Кол-во') }}</label>
                                <input name="items[0][quantity]" type="number" step="0.001" min="0.001" class="form-control" value="1" required></div>
                            <div class="col-md-2"><label class="form-label">{{ __('Цена') }}</label>
                                <input name="items[0][unit_price]" type="number" step="0.01" min="0" class="form-control" value="0" required></div>
                            <div class="col-md-1"><label class="form-label">{{ __('Скидка %') }}</label>
                                <input name="items[0][discount_percent]" type="number" step="0.01" min="0" max="100" class="form-control" value="0"></div>
                            <div class="col-md-1"><label class="form-label">{{ __('Ставка %') }}</label>
                                <input name="items[0][tax_rate]" type="number" step="0.01" min="0" max="100" class="form-control" value="0"></div>
                            <div class="col-md-1"><button type="button" class="btn btn-ghost-danger" data-order-remove-row title="{{ __('Убрать') }}"><i class="ti ti-trash"></i></button></div>
                        </div>
                    </div>
                    <button type="button" class="btn btn-ghost-secondary btn-sm" data-order-add-row><i class="ti ti-plus me-1"></i>{{ __('Добавить позицию') }}</button>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Отмена') }}</button>
                <button type="submit" class="btn btn-primary">{{ __('Создать заказ') }}</button>
            </div>
        </form>
    </div>
</div>

<template data-order-item-template>
    <div class="row g-2 align-items-end mb-2 sale-item-row">
        <div class="col-md-4"><select name="items[__i__][product_id]" class="form-select">
            <option value="">{{ __('Произвольная позиция') }}</option>
            @foreach ($products as $product)
                <option value="{{ $product->id }}">{{ $product->name }}</option>
            @endforeach
        </select></div>
        <div class="col-md-2"><input name="items[__i__][name]" class="form-control" maxlength="255"></div>
        <div class="col-md-1"><input name="items[__i__][quantity]" type="number" step="0.001" min="0.001" class="form-control" value="1"></div>
        <div class="col-md-2"><input name="items[__i__][unit_price]" type="number" step="0.01" min="0" class="form-control" value="0"></div>
        <div class="col-md-1"><input name="items[__i__][discount_percent]" type="number" step="0.01" min="0" max="100" class="form-control" value="0"></div>
        <div class="col-md-1"><input name="items[__i__][tax_rate]" type="number" step="0.01" min="0" max="100" class="form-control" value="0"></div>
        <div class="col-md-1"><button type="button" class="btn btn-ghost-danger" data-order-remove-row><i class="ti ti-trash"></i></button></div>
    </div>
</template>
<script nonce="{{ $cspNonce ?? '' }}">
(function () {
    const root = document.querySelector('[data-order-items]');
    const template = document.querySelector('[data-order-item-template]');
    if (!root || !template) return;
    let index = 1;
    document.querySelectorAll('[data-order-add-row]').forEach((button) => {
        button.addEventListener('click', () => {
            root.insertAdjacentHTML('beforeend', template.innerHTML.replaceAll('__i__', String(index++)));
        });
    });
    root.addEventListener('click', (event) => {
        const remove = event.target.closest('[data-order-remove-row]');
        if (remove && root.querySelectorAll('.sale-item-row').length > 1) remove.closest('.sale-item-row').remove();
    });
})();
</script>
@endif
@endsection
