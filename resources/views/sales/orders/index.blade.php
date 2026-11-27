@extends('layouts.tabler')
@section('workspace_layout', 'record')
@section('title', __('Заказы продаж'))

@section('content')
<div class="page-header d-print-none">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Клиенты · Продажи') }}</div>
            <h1 class="page-title mt-1">{{ __('Заказы покупателей') }}</h1>
        </div>
        <div class="col-auto">
            <a class="btn btn-ghost-secondary me-1" href="{{ route('sales.quotes.index') }}">{{ __('Предложения') }}</a>
            <a class="btn btn-ghost-secondary" href="{{ route('sales.returns.index') }}">{{ __('Возвраты') }}</a>
        </div>
    </div>
</div>

@if ($canManage)
<div class="card mb-3">
    <div class="card-header"><div class="card-title">{{ __('Новый заказ') }}</div></div>
    <div class="card-body">
        <form method="post" action="{{ route('sales.orders.store') }}" data-submit-guard>
            @csrf
            <div class="row g-3">
                <div class="col-md-3">
                    <label class="form-label">{{ __('Клиент') }}<span class="req">*</span></label>
                    <select name="client_id" class="form-select" required>
                        <option value="">{{ __('Выберите клиента') }}</option>
                        @foreach ($clients as $client)
                            <option value="{{ $client->id }}" @selected(old('client_id') == $client->id)>{{ $client->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">{{ __('Склад отгрузки') }}<span class="req">*</span></label>
                    <select name="warehouse_id" class="form-select" required>
                        <option value="">{{ __('Выберите склад') }}</option>
                        @foreach ($warehouses as $warehouse)
                            <option value="{{ $warehouse->id }}" @selected(old('warehouse_id') == $warehouse->id)>{{ $warehouse->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">{{ __('Дата заказа') }}</label>
                    <input name="order_date" type="date" class="form-control" value="{{ old('order_date', now()->toDateString()) }}">
                </div>
                <div class="col-md-5">
                    <label class="form-label">{{ __('Примечание') }}</label>
                    <input name="notes" type="text" class="form-control" value="{{ old('notes') }}" maxlength="2000">
                </div>
            </div>
            <div class="mt-3" data-sale-items>
                <div class="row g-2 align-items-end mb-2 sale-item-row">
                    <div class="col-md-4"><select name="items[0][product_id]" class="form-select">
                        <option value="">{{ __('Произвольная позиция') }}</option>
                        @foreach ($products as $product)
                            <option value="{{ $product->id }}">{{ $product->name }}</option>
                        @endforeach
                    </select></div>
                    <div class="col-md-2"><input name="items[0][name]" class="form-control" maxlength="255"></div>
                    <div class="col-md-1"><input name="items[0][quantity]" type="number" step="0.001" min="0.001" class="form-control" value="1" required></div>
                    <div class="col-md-2"><input name="items[0][unit_price]" type="number" step="0.01" min="0" class="form-control" value="0" required></div>
                    <div class="col-md-1"><input name="items[0][discount_percent]" type="number" step="0.01" min="0" max="100" class="form-control" value="0"></div>
                    <div class="col-md-1"><input name="items[0][tax_rate]" type="number" step="0.01" min="0" max="100" class="form-control" value="0"></div>
                    <div class="col-md-1"><button type="button" class="btn btn-ghost-danger" data-remove-row><i class="ti ti-trash"></i></button></div>
                </div>
            </div>
            <button type="button" class="btn btn-ghost-secondary btn-sm" data-add-row>{{ __('Добавить позицию') }}</button>
            <button class="btn btn-primary ms-2">{{ __('Создать заказ') }}</button>
        </form>
    </div>
</div>
@endif

<div class="card">
    <div class="card-header"><div class="card-title">{{ __('Реестр заказов') }}</div></div>
    <div class="table-responsive">
        <table class="table table-vcenter card-table">
            <thead><tr>
                <th>{{ __('Номер') }}</th><th>{{ __('Клиент') }}</th><th>{{ __('Статус') }}</th>
                <th class="text-end">{{ __('Сумма') }}</th><th>{{ __('Отгрузка') }}</th><th></th>
            </tr></thead>
            <tbody>
            @forelse ($orders as $order)
                <tr>
                    <td><a href="{{ route('sales.orders.show', $order) }}">{{ $order->number }}</a></td>
                    <td>{{ $order->client?->name ?? '—' }}</td>
                    <td><span class="crm-chip">{{ __($order->status->value) }}</span></td>
                    <td class="text-end">{{ number_format((float) $order->total, 2, ',', ' ') }}</td>
                    <td>{{ $order->shipped_at?->format('d.m.Y') ?? '—' }}</td>
                    <td class="text-end"><a class="btn btn-sm btn-ghost-secondary" href="{{ route('sales.orders.show', $order) }}">{{ __('Открыть') }}</a></td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-secondary">{{ __('Заказов нет') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="card-footer">{{ $orders->links() }}</div>
</div>

@if ($canManage)
<template data-sale-item-template>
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
        <div class="col-md-1"><button type="button" class="btn btn-ghost-danger" data-remove-row><i class="ti ti-trash"></i></button></div>
    </div>
</template>
<script>
(function () {
    const root = document.querySelector('[data-sale-items]');
    if (!root) return;
    const template = document.querySelector('[data-sale-item-template]');
    let index = 1;
    document.querySelectorAll('[data-add-row]').forEach((button) => {
        button.addEventListener('click', () => root.insertAdjacentHTML('beforeend', template.innerHTML.replaceAll('__i__', String(index++))));
    });
    root.addEventListener('click', (event) => {
        const remove = event.target.closest('[data-remove-row]');
        if (remove && root.querySelectorAll('.sale-item-row').length > 1) remove.closest('.sale-item-row').remove();
    });
})();
</script>
@endif
@endsection
