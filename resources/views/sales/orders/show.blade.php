@extends('layouts.tabler')
@section('workspace_layout', 'record')
@section('title', __('Заказ') . ' ' . $order->number)

@section('content')
<div class="page-header d-print-none">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Клиенты · Продажи') }}</div>
            <h1 class="page-title mt-1">{{ __('Заказ') }} {{ $order->number }}</h1>
            <div class="text-secondary mt-1">{{ $order->client?->name ?? '—' }} · {{ $order->warehouse?->name ?? '—' }}</div>
        </div>
        <div class="col-auto">
            <a class="btn btn-ghost-secondary" href="{{ route('sales.orders.index') }}">{{ __('К списку') }}</a>
        </div>
    </div>
</div>

@if ($canManage)
<div class="mb-3">
    @if ($order->status === \App\Shared\Enums\SalesOrderStatus::Draft)
        <form method="post" action="{{ route('sales.orders.confirm', $order) }}" class="d-inline">@csrf
            <button class="btn btn-primary">{{ __('Подтвердить заказ') }}</button></form>
    @endif
    @if ($order->status->canInvoice())
        <form method="post" action="{{ route('sales.orders.invoice', $order) }}" class="d-inline">@csrf
            <button class="btn btn-ghost-secondary">{{ __('Выставить счёт') }}</button></form>
    @endif
    @if ($order->status->canShip())
        <form method="post" action="{{ route('sales.orders.ship', $order) }}" class="d-inline" data-confirm="{{ __('Провести отгрузку?') }}">@csrf
            <button class="btn btn-ghost-green">{{ __('Отгрузить') }}</button></form>
    @endif
</div>
@endif

<div class="crm-metrics">
    <div class="crm-metric">
        <div class="crm-metric__label">{{ __('Статус') }}</div>
        <div class="crm-metric__value"><span class="crm-chip">{{ __($order->status->value) }}</span></div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label">{{ __('Сумма') }}</div>
        <div class="crm-metric__value">{{ number_format((float) $order->total, 2, ',', ' ') }} {{ $order->currency }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label">{{ __('Оплачено') }}</div>
        <div class="crm-metric__value">{{ number_format($order->paidAmount(), 2, ',', ' ') }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label">{{ __('Отгружено') }}</div>
        <div class="crm-metric__value">{{ $order->shipped_at?->format('d.m.Y H:i') ?? '—' }}</div>
    </div>
</div>

<div class="card">
    <div class="card-header"><div class="card-title">{{ __('Позиции заказа') }}</div></div>
    <div class="table-responsive">
        <table class="table table-vcenter card-table">
            <thead><tr>
                <th>{{ __('Наименование') }}</th><th class="text-end">{{ __('Кол-во') }}</th>
                <th class="text-end">{{ __('Отгружено') }}</th><th class="text-end">{{ __('Цена') }}</th>
                <th class="text-end">{{ __('Сумма') }}</th>
            </tr></thead>
            <tbody>
            @forelse ($order->items as $item)
                <tr>
                    <td>{{ $item->name }}</td>
                    <td class="text-end">{{ rtrim(rtrim(number_format((float) $item->quantity, 3, '.', ''), '0'), '.') }}</td>
                    <td class="text-end">{{ rtrim(rtrim(number_format((float) $item->shipped_quantity, 3, '.', ''), '0'), '.') }}</td>
                    <td class="text-end">{{ number_format((float) $item->unit_price, 2, ',', ' ') }}</td>
                    <td class="text-end">{{ number_format((float) $item->line_total, 2, ',', ' ') }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="text-secondary">{{ __('Позиций нет') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>

@if ($order->invoice)
<div class="card mt-3">
    <div class="card-header">
        <div class="card-title">{{ __('Счёт') }} {{ $order->invoice->number }}</div>
        <span class="crm-chip">{{ __($order->invoice->status->value) }}</span>
    </div>
    <div class="card-body">
        <div class="row g-3">
            <div class="col-md-3"><div class="crm-metric__label">{{ __('Сумма') }}</div>
                <div class="crm-metric__value">{{ number_format((float) $order->invoice->amount, 2, ',', ' ') }}</div></div>
            <div class="col-md-3"><div class="crm-metric__label">{{ __('Остаток') }}</div>
                <div class="crm-metric__value">{{ number_format($order->invoice->remainingAmount(), 2, ',', ' ') }}</div></div>
            <div class="col-md-3"><div class="crm-metric__label">{{ __('Налог (данные документа)') }}</div>
                <div class="crm-metric__value">{{ number_format((float) $order->invoice->tax_amount, 2, ',', ' ') }}</div></div>
        </div>
    </div>
</div>
@endif

@if ($canManage && $order->status->canPay() && $accounts->isNotEmpty())
<div class="card mt-3">
    <div class="card-header"><div class="card-title">{{ __('Принять оплату') }}</div></div>
    <div class="card-body">
        <form method="post" action="{{ route('sales.orders.payments.store', $order) }}" class="row g-3" data-submit-guard>
            @csrf
            <div class="col-md-3"><label class="form-label">{{ __('Счёт') }}</label>
                <select name="account_id" class="form-select" required>
                    @foreach ($accounts as $account)
                        <option value="{{ $account->id }}">{{ $account->name }} · {{ $account->currency }}</option>
                    @endforeach
                </select></div>
            <div class="col-md-2"><label class="form-label">{{ __('Сумма') }}</label>
                <input name="amount" type="number" step="0.01" min="0.01" max="{{ $order->remainingAmount() }}" class="form-control" required></div>
            <div class="col-md-2"><label class="form-label">{{ __('Дата') }}</label>
                <input name="paid_at" type="date" class="form-control" value="{{ old('paid_at', now()->toDateString()) }}" required></div>
            <div class="col-md-2"><label class="form-label">{{ __('Способ') }}</label>
                <select name="method" class="form-select" required>
                    @foreach ($methods as $method)
                        <option value="{{ $method->value }}">{{ __($method->value) }}</option>
                    @endforeach
                </select></div>
            <div class="col-md-3"><label class="form-label">{{ __('Номер платёжки') }}</label>
                <input name="reference" class="form-control" maxlength="64" required>
                <div class="form-text">{{ __('Повтор того же номера не создаст платеж') }}</div></div>
            <div class="col-md-3"><label class="form-label">{{ __('Статья дохода') }}</label>
                <select name="category_id" class="form-select"><option value="">{{ __('Без статьи') }}</option>
                    @foreach ($incomeCategories as $category)
                        <option value="{{ $category->id }}">{{ $category->name }}</option>
                    @endforeach
                </select></div>
            <div class="col-12"><button class="btn btn-primary">{{ __('Провести оплату') }}</button></div>
        </form>
    </div>
</div>
@endif

<div class="card mt-3">
    <div class="card-header"><div class="card-title">{{ __('Возвраты') }}</div></div>
    <div class="table-responsive">
        <table class="table table-vcenter card-table">
            <thead><tr><th>{{ __('Номер') }}</th><th>{{ __('Статус') }}</th><th class="text-end">{{ __('Сумма') }}</th><th></th></tr></thead>
            <tbody>
            @forelse ($order->returns as $return)
                <tr>
                    <td>{{ $return->number }}</td>
                    <td><span class="crm-chip">{{ __($return->status->value) }}</span></td>
                    <td class="text-end">{{ number_format((float) $return->amount, 2, ',', ' ') }}</td>
                    <td class="text-end">
                        @if ($canManage && $return->status === \App\Shared\Enums\SalesReturnStatus::Draft)
                            <form method="post" action="{{ route('sales.returns.confirm', $return) }}" class="d-inline row g-2 align-items-end">
                                @csrf
                                <div class="col-auto"><select name="account_id" class="form-select form-select-sm" required>
                                    @foreach ($accounts as $account)
                                        <option value="{{ $account->id }}">{{ $account->name }}</option>
                                    @endforeach
                                </select></div>
                                <div class="col-auto"><select name="category_id" class="form-select form-select-sm">
                                    <option value="">{{ __('Без статьи') }}</option>
                                    @foreach ($expenseCategories as $category)
                                        <option value="{{ $category->id }}">{{ $category->name }}</option>
                                    @endforeach
                                </select></div>
                                <div class="col-auto"><button class="btn btn-sm btn-primary">{{ __('Провести') }}</button></div>
                            </form>
                            <form method="post" action="{{ route('sales.returns.cancel', $return) }}" class="d-inline">@csrf
                                <button class="btn btn-sm btn-ghost-danger">{{ __('Отменить') }}</button></form>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="4" class="text-secondary">{{ __('Возвратов нет') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>

@if ($canManage && in_array($order->status, [\App\Shared\Enums\SalesOrderStatus::Shipped, \App\Shared\Enums\SalesOrderStatus::Paid, \App\Shared\Enums\SalesOrderStatus::Returned], true))
<div class="card mt-3">
    <div class="card-header"><div class="card-title">{{ __('Оформить возврат') }}</div></div>
    <div class="card-body">
        <form method="post" action="{{ route('sales.returns.store', $order) }}" class="row g-3">
            @csrf
            <div class="col-md-3"><label class="form-label">{{ __('Номер возврата') }}</label>
                <input name="number" class="form-control" maxlength="32" placeholder="RET-…" required></div>
            <div class="col-md-3"><label class="form-label">{{ __('Позиция') }}</label>
                <select name="items[0][order_item_id]" class="form-select" required>
                    @foreach ($order->items as $item)
                        <option value="{{ $item->id }}">{{ $item->name }} ({{ __('отгружено') }} {{ $item->shipped_quantity }})</option>
                    @endforeach
                </select></div>
            <div class="col-md-2"><label class="form-label">{{ __('Количество') }}</label>
                <input name="items[0][quantity]" type="number" step="0.001" min="0.001" class="form-control" value="1" required></div>
            <div class="col-md-4"><label class="form-label">{{ __('Причина') }}</label>
                <input name="reason" class="form-control" maxlength="1000"></div>
            <div class="col-12"><button class="btn btn-primary">{{ __('Создать возврат') }}</button></div>
        </form>
    </div>
</div>
@endif
@endsection
