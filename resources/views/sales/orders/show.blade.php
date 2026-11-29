@extends('layouts.tabler')
@section('workspace_layout', 'record')
@section('title', __('Заказ') . ' ' . $order->number)

@section('content')
@php
    $currency = $order->currency ?: config('corpms.sales.currency', 'TJS');
    $money = static fn ($value): string => number_format((float) $value, 2, ',', ' ').' '.$currency;
    $quantity = static fn ($value): string => rtrim(rtrim(number_format((float) $value, 3, '.', ''), '0'), '.');
    $statusChips = [
        'draft' => 'crm-chip--grey', 'confirmed' => 'crm-chip--cyan', 'invoiced' => 'crm-chip--cyan',
        'shipped' => 'crm-chip--green', 'paid' => 'crm-chip--green',
        'cancelled' => 'crm-chip--red', 'returned' => 'crm-chip--red',
    ];
    $returnChips = ['draft' => 'crm-chip--grey', 'confirmed' => 'crm-chip--green', 'cancelled' => 'crm-chip--red'];
@endphp

<div class="page-header d-print-none mb-3">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Клиенты · Продажи') }} · {{ __('Заказы') }}</div>
            <h1 class="page-title mt-1">{{ __('Заказ') }} {{ $order->number }}</h1>
            <div class="text-secondary mt-1">
                <span class="crm-table__main">{{ $order->client?->name ?? '—' }}</span>
                <span class="crm-table__sub">{{ $order->warehouse?->name ?? __('Склад не указан') }} · {{ $order->order_date?->format('d.m.Y') ?? '—' }}</span>
            </div>
        </div>
        <div class="col-auto d-print-none">
            <a class="btn btn-ghost-secondary" href="{{ route('sales.orders.index') }}"><i class="ti ti-arrow-left me-1"></i>{{ __('К списку') }}</a>
        </div>
    </div>
</div>

@if ($canManage)
    <div class="crm-toolbar d-print-none">
        <span class="crm-chip {{ $statusChips[$order->status->value] ?? 'crm-chip--grey' }}">{{ $crm_label('sales_order_status', $order->status->value) }}</span>
        <div class="crm-toolbar__spacer"></div>
        @if ($order->status->value === 'draft')
            <form method="post" action="{{ route('sales.orders.confirm', $order) }}" class="d-inline" data-submit-guard>
                @csrf
                <button class="btn btn-primary btn-sm"><i class="ti ti-check me-1"></i>{{ __('Подтвердить заказ') }}</button>
            </form>
        @endif
        @if ($order->status->canInvoice())
            <form method="post" action="{{ route('sales.orders.invoice', $order) }}" class="d-inline" data-submit-guard>
                @csrf
                <button class="btn btn-ghost-secondary btn-sm"><i class="ti ti-file-invoice me-1"></i>{{ __('Выставить счёт') }}</button>
            </form>
        @endif
        @if ($order->status->canShip())
            <form method="post" action="{{ route('sales.orders.ship', $order) }}" class="d-inline" data-confirm="{{ __('Провести отгрузку?') }}" data-submit-guard>
                @csrf
                <button class="btn btn-ghost-green btn-sm"><i class="ti ti-truck me-1"></i>{{ __('Отгрузить') }}</button>
            </form>
        @endif
    </div>
@endif

<div class="crm-metrics mb-3">
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-info-circle me-1"></i>{{ __('Статус') }}</div>
        <div class="crm-metric__value">
            <span class="crm-chip {{ $statusChips[$order->status->value] ?? 'crm-chip--grey' }}">{{ $crm_label('sales_order_status', $order->status->value) }}</span>
        </div>
        <div class="crm-metric__hint">{{ $order->creator?->name ?? '—' }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-coins me-1"></i>{{ __('Сумма') }}</div>
        <div class="crm-metric__value">{{ $money($order->total) }}</div>
        <div class="crm-metric__hint">{{ __('валюта заказа') }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-credit-card me-1"></i>{{ __('Оплачено') }}</div>
        <div class="crm-metric__value">{{ $money($order->paidAmount()) }}</div>
        <div class="crm-metric__hint">{{ $money($order->remainingAmount()) }} {{ __('остаток') }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-truck me-1"></i>{{ __('Отгружено') }}</div>
        <div class="crm-metric__value">{{ $order->shipped_at?->format('d.m.Y H:i') ?? '—' }}</div>
        <div class="crm-metric__hint">{{ __('дата отгрузки') }}</div>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <div class="card-title">{{ __('Позиции заказа') }}</div>
        <span class="crm-toolbar__count ms-auto">{{ $order->items->count() }} {{ __('позиций') }}</span>
    </div>
    <div class="table-responsive">
        <table class="table table-hover table-vcenter card-table crm-thead-sticky">
            <thead><tr>
                <th scope="col">{{ __('Наименование') }}</th>
                <th scope="col" class="text-end">{{ __('Кол-во') }}</th>
                <th scope="col" class="text-end">{{ __('Отгружено') }}</th>
                <th scope="col" class="text-end">{{ __('Цена') }}</th>
                <th scope="col" class="text-end">{{ __('Сумма') }}</th>
            </tr></thead>
            <tbody>
            @forelse ($order->items as $item)
                <tr>
                    <td>
                        <div class="crm-table__main">{{ $item->name }}</div>
                        @if ($item->product)<div class="crm-table__sub">{{ $item->product->sku }}</div>@endif
                    </td>
                    <td class="text-end crm-table-num">{{ $quantity($item->quantity) }}</td>
                    <td class="text-end crm-table-num">{{ $quantity($item->shipped_quantity) }}</td>
                    <td class="text-end crm-table-num">{{ $money($item->unit_price) }}</td>
                    <td class="text-end crm-table-num">{{ $money($item->line_total) }}</td>
                </tr>
            @empty
                <tr><td colspan="5">@include('partials.empty-state', ['icon' => 'package', 'title' => __('Позиций нет'), 'text' => __('Добавьте позиции при создании заказа.')])</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>

@if ($order->invoice)
    <div class="card mt-3">
        <div class="card-header">
            <div class="card-title">{{ __('Счёт') }} {{ $order->invoice->number }}</div>
            <span class="crm-chip crm-chip--cyan ms-auto">{{ $crm_label('fin_invoice_status', $order->invoice->status->value) }}</span>
        </div>
        <div class="card-body">
            <div class="crm-form__section mb-0">
                <div class="crm-form__desc">{{ __('Суммы из документа: сверяйте их с оплатой и позициями заказа') }}</div>
                <div class="crm-form__row crm-form__row--3">
                    <div class="crm-form__field">
                        <div class="crm-metric__label">{{ __('Сумма') }}</div>
                        <div class="crm-metric__value">{{ $money($order->invoice->amount) }}</div>
                    </div>
                    <div class="crm-form__field">
                        <div class="crm-metric__label">{{ __('Остаток') }}</div>
                        <div class="crm-metric__value">{{ $money($order->invoice->remainingAmount()) }}</div>
                    </div>
                    <div class="crm-form__field">
                        <div class="crm-metric__label">{{ __('Налог (данные документа)') }}</div>
                        <div class="crm-metric__value">{{ $money($order->invoice->tax_amount) }}</div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endif

@if ($canManage && $order->status->canPay() && $accounts->isNotEmpty())
    <div class="card mt-3">
        <div class="card-header"><div class="card-title">{{ __('Принять оплату') }}</div></div>
        <div class="card-body">
            <form method="post" action="{{ route('sales.orders.payments.store', $order) }}" data-submit-guard>
                <div class="crm-form__section mb-0">
                    <div class="crm-form__desc">{{ __('Счёт, сумма, дата и способ платежа — одна компактная форма') }}</div>
                    <div class="crm-form__row crm-form__row--3">
                        <div class="crm-form__field">
                            <label class="form-label" for="op-account">{{ __('Счёт') }}</label>
                            <select id="op-account" name="account_id" class="form-select" required>
                                @foreach ($accounts as $account)
                                    <option value="{{ $account->id }}">{{ $account->name }} · {{ $account->currency }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="crm-form__field">
                            <label class="form-label" for="op-amount">{{ __('Сумма') }}</label>
                            <input id="op-amount" name="amount" type="number" step="0.01" min="0.01" max="{{ $order->remainingAmount() }}" class="form-control" required>
                        </div>
                        <div class="crm-form__field">
                            <label class="form-label" for="op-date">{{ __('Дата') }}</label>
                            <input id="op-date" name="paid_at" type="date" class="form-control" value="{{ old('paid_at', now()->toDateString()) }}" required>
                        </div>
                    </div>
                    <div class="crm-form__row crm-form__row--3">
                        <div class="crm-form__field">
                            <label class="form-label" for="op-method">{{ __('Способ') }}</label>
                            <select id="op-method" name="method" class="form-select" required>
                                @foreach ($methods as $method)
                                    <option value="{{ $method->value }}" @selected(old('method') === $method->value)>{{ $crm_label('fin_payment_method', $method->value) }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="crm-form__field">
                            <label class="form-label" for="op-reference">{{ __('Номер платёжки') }}</label>
                            <input id="op-reference" name="reference" class="form-control" maxlength="64" required>
                            <div class="form-text">{{ __('Повтор того же номера не создаст платёж') }}</div>
                        </div>
                        <div class="crm-form__field">
                            <label class="form-label" for="op-category">{{ __('Статья дохода') }}</label>
                            <select id="op-category" name="category_id" class="form-select"><option value="">{{ __('Без статьи') }}</option>
                                @foreach ($incomeCategories as $category)
                                    <option value="{{ $category->id }}">{{ $category->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <button class="btn btn-primary"><i class="ti ti-credit-card me-1"></i>{{ __('Провести оплату') }}</button>
                </div>
            </form>
        </div>
    </div>
@endif

<div class="card mt-3">
    <div class="card-header">
        <div class="card-title">{{ __('Возвраты') }}</div>
        <span class="crm-toolbar__count ms-auto">{{ $order->returns->count() }}</span>
    </div>
    <div class="table-responsive">
        <table class="table table-hover table-vcenter card-table">
            <thead><tr>
                <th scope="col">{{ __('Номер') }}</th>
                <th scope="col">{{ __('Статус') }}</th>
                <th scope="col" class="text-end">{{ __('Сумма') }}</th>
                <th scope="col" class="text-end">{{ __('Действия') }}</th>
            </tr></thead>
            <tbody>
            @forelse ($order->returns as $return)
                <tr>
                    <td><span class="crm-table__main">{{ $return->number }}</span></td>
                    <td><span class="crm-chip {{ $returnChips[$return->status->value] ?? 'crm-chip--grey' }}">{{ $crm_label('sales_return_status', $return->status->value) }}</span></td>
                    <td class="text-end crm-table-num">{{ $money($return->amount) }}</td>
                    <td class="text-end">
                        @if ($canManage && $return->status->value === 'draft')
                            <form method="post" action="{{ route('sales.returns.confirm', $return) }}" class="d-inline-flex gap-1 align-items-center" data-submit-guard>
                                @csrf
                                <select name="account_id" class="form-select form-select-sm w-auto" required aria-label="{{ __('Счёт') }}">
                                    @foreach ($accounts as $account)
                                        <option value="{{ $account->id }}">{{ $account->name }}</option>
                                    @endforeach
                                </select>
                                <select name="category_id" class="form-select form-select-sm w-auto" aria-label="{{ __('Статья расхода') }}">
                                    <option value="">{{ __('Без статьи') }}</option>
                                    @foreach ($expenseCategories as $category)
                                        <option value="{{ $category->id }}">{{ $category->name }}</option>
                                    @endforeach
                                </select>
                                <button class="btn btn-sm btn-primary"><i class="ti ti-check"></i></button>
                            </form>
                            <form method="post" action="{{ route('sales.returns.cancel', $return) }}" class="d-inline" data-submit-guard>
                                @csrf
                                <button class="btn btn-sm btn-ghost-danger"><i class="ti ti-x"></i></button>
                            </form>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="4">@include('partials.empty-state', ['icon' => 'rotate', 'title' => __('Возвратов нет'), 'text' => __('Возврат оформляется только по отгруженным позициям.')])</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>

@if ($canManage && in_array($order->status, [\App\Shared\Enums\SalesOrderStatus::Shipped, \App\Shared\Enums\SalesOrderStatus::Paid, \App\Shared\Enums\SalesOrderStatus::Returned], true))
    <div class="card mt-3">
        <div class="card-header"><div class="card-title">{{ __('Оформить возврат') }}</div></div>
        <div class="card-body">
            <form method="post" action="{{ route('sales.returns.store', $order) }}" data-submit-guard>
                <div class="crm-form__section mb-0">
                    <div class="crm-form__desc">{{ __('Номер, позиция и количество — без лишних полей') }}</div>
                    <div class="crm-form__row crm-form__row--3">
                        <div class="crm-form__field">
                            <label class="form-label" for="rt-number">{{ __('Номер возврата') }}</label>
                            <input id="rt-number" name="number" class="form-control" maxlength="32" placeholder="RET-…" required>
                        </div>
                        <div class="crm-form__field">
                            <label class="form-label" for="rt-item">{{ __('Позиция') }}</label>
                            <select id="rt-item" name="items[0][order_item_id]" class="form-select" required>
                                @foreach ($order->items as $item)
                                    <option value="{{ $item->id }}">{{ $item->name }} ({{ __('отгружено') }} {{ $quantity($item->shipped_quantity) }})</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="crm-form__field">
                            <label class="form-label" for="rt-quantity">{{ __('Количество') }}</label>
                            <input id="rt-quantity" name="items[0][quantity]" type="number" step="0.001" min="0.001" class="form-control" value="1" required>
                        </div>
                    </div>
                    <div class="crm-form__row">
                        <div class="crm-form__field">
                            <label class="form-label" for="rt-reason">{{ __('Причина') }}</label>
                            <input id="rt-reason" name="reason" class="form-control" maxlength="1000">
                        </div>
                    </div>
                    <button class="btn btn-primary"><i class="ti ti-plus me-1"></i>{{ __('Создать возврат') }}</button>
                </div>
            </form>
        </div>
    </div>
@endif
@endsection
