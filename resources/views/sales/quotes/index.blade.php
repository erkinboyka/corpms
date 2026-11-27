@extends('layouts.tabler')
@section('workspace_layout', 'record')
@section('title', __('Предложения продаж'))

@section('content')
<div class="page-header d-print-none">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Клиенты · Продажи') }}</div>
            <h1 class="page-title mt-1">{{ __('Коммерческие предложения') }}</h1>
        </div>
        <div class="col-auto">
            <a class="btn btn-ghost-secondary" href="{{ route('sales.orders.index') }}">{{ __('Заказы') }}</a>
        </div>
    </div>
</div>

@if ($canManage)
<div class="card mb-3">
    <div class="card-header"><div class="card-title">{{ __('Новое предложение') }}</div></div>
    <div class="card-body">
        <form method="post" action="{{ route('sales.quotes.store') }}" data-submit-guard>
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
                    <label class="form-label">{{ __('Дата') }}<span class="req">*</span></label>
                    <input name="issue_date" type="date" class="form-control" value="{{ old('issue_date', now()->toDateString()) }}" required>
                </div>
                <div class="col-md-2">
                    <label class="form-label">{{ __('Действует до') }}</label>
                    <input name="valid_until" type="date" class="form-control" value="{{ old('valid_until') }}">
                </div>
                <div class="col-md-5">
                    <label class="form-label">{{ __('Примечание') }}</label>
                    <input name="notes" type="text" class="form-control" value="{{ old('notes') }}" maxlength="2000">
                </div>
            </div>
            <div class="mt-3" data-sale-items>
                <div class="row g-2 align-items-end mb-2 sale-item-row">
                    <div class="col-md-4"><label class="form-label">{{ __('Товар / услуга') }}</label>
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
                    <div class="col-md-1"><button type="button" class="btn btn-ghost-danger" data-remove-row title="{{ __('Убрать') }}"><i class="ti ti-trash"></i></button></div>
                </div>
            </div>
            <button type="button" class="btn btn-ghost-secondary btn-sm" data-add-row>{{ __('Добавить позицию') }}</button>
            <button class="btn btn-primary ms-2">{{ __('Создать предложение') }}</button>
        </form>
    </div>
</div>
@endif

<div class="card">
    <div class="card-header">
        <div class="card-title">{{ __('Реестр предложений') }}</div>
        <span class="text-secondary ms-auto">{{ __('Валюта') }}: {{ config('corpms.sales.currency', 'TJS') }}</span>
    </div>
    <div class="table-responsive">
        <table class="table table-vcenter card-table">
            <thead><tr>
                <th>{{ __('Номер') }}</th><th>{{ __('Клиент') }}</th><th>{{ __('Статус') }}</th>
                <th class="text-end">{{ __('Сумма') }}</th><th class="text-end">{{ __('Действия') }}</th>
            </tr></thead>
            <tbody>
            @forelse ($quotes as $quote)
                <tr>
                    <td>{{ $quote->number }}</td>
                    <td>{{ $quote->client?->name ?? '—' }}</td>
                    <td><span class="crm-chip">{{ __($quote->status->value) }}</span></td>
                    <td class="text-end">{{ number_format((float) $quote->total, 2, ',', ' ') }}</td>
                    <td class="text-end">
                        @if ($canManage)
                            @if ($quote->status === \App\Shared\Enums\SalesQuoteStatus::Draft)
                                <form method="post" action="{{ route('sales.quotes.send', $quote) }}" class="d-inline">@csrf
                                    <button class="btn btn-sm btn-ghost-secondary">{{ __('Отправить') }}</button></form>
                            @endif
                            @if ($quote->status === \App\Shared\Enums\SalesQuoteStatus::Sent)
                                <form method="post" action="{{ route('sales.quotes.accept', $quote) }}" class="d-inline">@csrf
                                    <button class="btn btn-sm btn-ghost-green">{{ __('Принять') }}</button></form>
                            @endif
                            @if (! $quote->status->isConverted())
                                <form method="post" action="{{ route('sales.quotes.convert', $quote) }}" class="d-inline">@csrf
                                    <select name="warehouse_id" class="form-select form-select-sm d-inline-block w-auto" required>
                                        <option value="">{{ __('Склад') }}</option>
                                        @foreach ($warehouses ?? [] as $warehouse)
                                            <option value="{{ $warehouse->id }}">{{ $warehouse->name }}</option>
                                        @endforeach
                                    </select>
                                    <button class="btn btn-sm btn-primary">{{ __('В заказ') }}</button></form>
                            @endif
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="text-secondary">{{ __('Предложений нет') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="card-footer">{{ $quotes->links() }}</div>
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
        button.addEventListener('click', () => {
            const html = template.innerHTML.replaceAll('__i__', String(index++));
            root.insertAdjacentHTML('beforeend', html);
        });
    });
    root.addEventListener('click', (event) => {
        const remove = event.target.closest('[data-remove-row]');
        if (remove && root.querySelectorAll('.sale-item-row').length > 1) remove.closest('.sale-item-row').remove();
    });
})();
</script>
@endif
@endsection
