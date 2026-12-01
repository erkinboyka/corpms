@extends('layouts.tabler')
@section('workspace_layout', 'directory')
@section('title', __('Предложения продаж'))

@section('content')
@php
    $pageTotal = (float) $quotes->sum(static fn ($quote): float => (float) $quote->total);
    $pageDraft = $quotes->filter(static fn ($quote): bool => $quote->status->value === 'draft')->count();
    $pageOpen = $quotes->filter(static fn ($quote): bool => ! $quote->status->isConverted() && $quote->status->value !== 'rejected')->count();
    $pageSent = $quotes->filter(static fn ($quote): bool => $quote->status->value === 'sent')->count();
    $statusChips = [
        'draft' => 'crm-chip--grey',
        'sent' => 'crm-chip--cyan',
        'accepted' => 'crm-chip--green',
        'rejected' => 'crm-chip--red',
        'converted' => 'crm-chip--green',
    ];
@endphp

<div class="page-header d-print-none mb-3">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Клиенты · Продажи') }}</div>
            <h1 class="page-title mt-1">{{ __('Коммерческие предложения') }}</h1>
            <div class="text-secondary mt-1">
                {{ __('Всего') }} {{ $quotes->total() }} · {{ __('показаны') }} {{ $quotes->firstItem() ?? 0 }}–{{ $quotes->lastItem() ?? 0 }}
            </div>
        </div>
        <div class="col-auto d-print-none">
            <a class="btn btn-ghost-secondary me-1" href="{{ route('sales.dashboard.index') }}"><i class="ti ti-chart-dots me-1"></i>{{ __('Дашборд') }}</a>
            <a class="btn btn-ghost-secondary me-1" href="{{ route('sales.orders.index') }}"><i class="ti ti-file-invoice me-1"></i>{{ __('Заказы') }}</a>
            @if ($canManage)
                <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#newQuote"><i class="ti ti-plus me-1"></i>{{ __('Новое предложение') }}</button>
            @endif
        </div>
    </div>
</div>

<div class="crm-metrics mb-3">
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-file-text me-1"></i>{{ __('Всего предложений') }}</div>
        <div class="crm-metric__value">{{ $quotes->total() }}</div>
        <div class="crm-metric__hint">{{ __('по фильтру') }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-eye me-1"></i>{{ __('Открытых в выборке') }}</div>
        <div class="crm-metric__value">{{ $pageOpen }}</div>
        <div class="crm-metric__hint">{{ __('без итога') }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-send me-1"></i>{{ __('Отправлено в выборке') }}</div>
        <div class="crm-metric__value">{{ $pageSent }}</div>
        <div class="crm-metric__hint">{{ __('ожидают ответа') }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-coins me-1"></i>{{ __('Сумма в выборке') }}</div>
        <div class="crm-metric__value">{{ number_format($pageTotal, 2, ',', ' ') }}</div>
        <div class="crm-metric__hint">{{ config('corpms.sales.currency', 'TJS') }} · {{ $pageDraft }} {{ __('черновиков') }}</div>
    </div>
</div>

<form method="get" class="crm-toolbar d-print-none">
    <div class="input-icon">
        <input type="search" name="q" class="form-control crm-search-input" value="{{ $search }}" placeholder="{{ __('Номер или клиент…') }}" aria-label="{{ __('Поиск предложений') }}">
        <span class="input-icon-addon"><i class="ti ti-search"></i></span>
    </div>
    <select name="status" class="form-select" aria-label="{{ __('Статус') }}" data-auto-submit>
        <option value="open" @selected($status === 'open')>{{ __('Открытые') }}</option>
        <option value="all" @selected($status === 'all')>{{ __('Все') }}</option>
        @foreach ($statuses as $statusCase)
            <option value="{{ $statusCase->value }}" @selected($status === $statusCase->value)>{{ $crm_label('sales_quote_status', $statusCase->value) }}</option>
        @endforeach
    </select>
    <select name="per_page" class="form-select" aria-label="{{ __('Записей на странице') }}" data-auto-submit>
        @foreach ([10, 25, 50, 100] as $perPage)
            <option value="{{ $perPage }}" @selected((int) $quotes->perPage() === $perPage)>{{ $perPage }} {{ __('записей') }}</option>
        @endforeach
    </select>
    <div class="crm-toolbar__spacer"></div>
    <span class="crm-toolbar__count">{{ __('Показано') }} {{ $quotes->count() }} {{ __('из') }} {{ $quotes->total() }}</span>
    <button class="btn btn-ghost-secondary"><i class="ti ti-search me-1"></i>{{ __('Найти') }}</button>
</form>

<div class="card">
    <div class="card-header">
        <div class="card-title">{{ __('Реестр предложений') }}</div>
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
                    <th scope="col">{{ __('Дата') }}</th>
                    <th scope="col" class="text-end">{{ __('Действия') }}</th>
                </tr>
            </thead>
            <tbody>
            @forelse ($quotes as $quote)
                <tr>
                    <td class="crm-table-num">{{ $quote->number }}</td>
                    <td>
                        <div class="crm-table__main">{{ $quote->client?->name ?? '—' }}</div>
                        <div class="crm-table__sub">{{ $quote->notes ?: __('Без примечания') }}</div>
                    </td>
                    <td><span class="crm-chip {{ $statusChips[$quote->status->value] ?? 'crm-chip--grey' }}">{{ $crm_label('sales_quote_status', $quote->status->value) }}</span></td>
                    <td class="text-end crm-table-num">{{ number_format((float) $quote->total, 2, ',', ' ') }}</td>
                    <td class="text-secondary crm-table-num">{{ $quote->issue_date?->format('d.m.Y') ?? '—' }}</td>
                    <td class="text-end">
                        @if ($canManage)
                            @if ($quote->status->value === 'draft')
                                <form method="post" action="{{ route('sales.quotes.send', $quote) }}" class="d-inline" data-submit-guard>
                                    @csrf
                                    <button class="btn btn-sm btn-ghost-secondary crm-row-actions" title="{{ __('Отправить') }}"><i class="ti ti-send"></i></button>
                                </form>
                            @endif
                            @if ($quote->status->value === 'sent')
                                <form method="post" action="{{ route('sales.quotes.accept', $quote) }}" class="d-inline" data-submit-guard>
                                    @csrf
                                    <button class="btn btn-sm btn-ghost-green crm-row-actions" title="{{ __('Принять') }}"><i class="ti ti-check"></i></button>
                                </form>
                            @endif
                            @if (! $quote->status->isConverted())
                                <form method="post" action="{{ route('sales.quotes.convert', $quote) }}" class="d-inline-flex gap-1 align-items-center" data-submit-guard>
                                    @csrf
                                    <select name="warehouse_id" class="form-select form-select-sm w-auto" required aria-label="{{ __('Склад') }}">
                                        <option value="">{{ __('Склад') }}</option>
                                        @foreach ($warehouses as $warehouse)
                                            <option value="{{ $warehouse->id }}">{{ $warehouse->name }}</option>
                                        @endforeach
                                    </select>
                                    <button class="btn btn-sm btn-primary" title="{{ __('В заказ') }}"><i class="ti ti-arrow-right"></i></button>
                                </form>
                            @endif
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="6">@include('partials.empty-state', ['icon' => 'file-text', 'title' => __('Предложений нет'), 'text' => __('Создайте предложение или сбросьте фильтр.')])</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @if ($quotes->hasPages())
        <div class="card-footer">{{ $quotes->links('pagination::tabler') }}</div>
    @endif
</div>

@if ($canManage)
<div class="modal modal-blur fade" id="newQuote" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable" role="document">
        <form class="modal-content" method="post" action="{{ route('sales.quotes.store') }}" data-submit-guard>
            @csrf
            <div class="modal-header"><h5 class="modal-title">{{ __('Новое предложение') }}</h5></div>
            <div class="modal-body">
                <div class="crm-form__section">
                    <h3>{{ __('Клиент и даты') }}</h3>
                    <div class="crm-form__desc">{{ __('Клиент, срок действия и короткое примечание — одна строка') }}</div>
                    <div class="crm-form__row crm-form__row--3">
                        <div class="crm-form__field">
                            <label class="form-label" for="nq-client">{{ __('Клиент') }}<span class="req">*</span></label>
                            <select id="nq-client" name="client_id" class="form-select" required>
                                <option value="">{{ __('Выберите клиента') }}</option>
                                @foreach ($clients as $client)
                                    <option value="{{ $client->id }}" @selected((string) old('client_id') === (string) $client->id)>{{ $client->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="crm-form__field">
                            <label class="form-label" for="nq-issue">{{ __('Дата') }}<span class="req">*</span></label>
                            <input id="nq-issue" name="issue_date" type="date" class="form-control" value="{{ old('issue_date', now()->toDateString()) }}" required>
                        </div>
                        <div class="crm-form__field">
                            <label class="form-label" for="nq-valid">{{ __('Действует до') }}</label>
                            <input id="nq-valid" name="valid_until" type="date" class="form-control" value="{{ old('valid_until') }}">
                        </div>
                    </div>
                    <div class="crm-form__row">
                        <div class="crm-form__field">
                            <label class="form-label" for="nq-notes">{{ __('Примечание') }}</label>
                            <input id="nq-notes" name="notes" type="text" class="form-control" value="{{ old('notes') }}" maxlength="2000" placeholder="{{ __('Коротко о содержании предложения') }}">
                        </div>
                    </div>
                </div>

                <div class="crm-form__section mb-0">
                    <h3>{{ __('Позиции') }}</h3>
                    <div class="crm-form__desc">{{ __('Товар или произвольная услуга: количество, цена, скидка и ставка') }}</div>
                    <div data-quote-items>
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
                            <div class="col-md-1"><button type="button" class="btn btn-ghost-danger" data-quote-remove-row title="{{ __('Убрать') }}"><i class="ti ti-trash"></i></button></div>
                        </div>
                    </div>
                    <button type="button" class="btn btn-ghost-secondary btn-sm" data-quote-add-row><i class="ti ti-plus me-1"></i>{{ __('Добавить позицию') }}</button>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Отмена') }}</button>
                <button type="submit" class="btn btn-primary">{{ __('Создать предложение') }}</button>
            </div>
        </form>
    </div>
</div>

<template data-quote-item-template>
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
        <div class="col-md-1"><button type="button" class="btn btn-ghost-danger" data-quote-remove-row><i class="ti ti-trash"></i></button></div>
    </div>
</template>
<script nonce="{{ $cspNonce ?? '' }}">
(function () {
    const root = document.querySelector('[data-quote-items]');
    const template = document.querySelector('[data-quote-item-template]');
    if (!root || !template) return;
    let index = 1;
    document.querySelectorAll('[data-quote-add-row]').forEach((button) => {
        button.addEventListener('click', () => {
            root.insertAdjacentHTML('beforeend', template.innerHTML.replaceAll('__i__', String(index++)));
        });
    });
    root.addEventListener('click', (event) => {
        const remove = event.target.closest('[data-quote-remove-row]');
        if (remove && root.querySelectorAll('.sale-item-row').length > 1) remove.closest('.sale-item-row').remove();
    });
})();
</script>
@endif
@endsection
