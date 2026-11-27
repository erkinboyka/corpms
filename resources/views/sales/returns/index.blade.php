@extends('layouts.tabler')
@section('workspace_layout', 'record')
@section('title', __('Возвраты продаж'))

@section('content')
<div class="page-header d-print-none">
    <div class="col">
        <div class="crm-eyebrow">{{ __('Клиенты · Продажи') }}</div>
        <h1 class="page-title mt-1">{{ __('Возвраты') }}</h1>
    </div>
</div>
<div class="card">
    <div class="card-header"><div class="card-title">{{ __('Реестр возвратов') }}</div></div>
    <div class="table-responsive">
        <table class="table table-vcenter card-table">
            <thead><tr>
                <th>{{ __('Номер') }}</th><th>{{ __('Заказ') }}</th><th>{{ __('Статус') }}</th>
                <th class="text-end">{{ __('Сумма') }}</th><th>{{ __('Дата') }}</th>
            </tr></thead>
            <tbody>
            @forelse ($returns as $return)
                <tr>
                    <td>{{ $return->number }}</td>
                    <td><a href="{{ route('sales.orders.show', $return->order_id) }}">{{ $return->order?->number ?? '—' }}</a></td>
                    <td><span class="crm-chip">{{ __($return->status->value) }}</span></td>
                    <td class="text-end">{{ number_format((float) $return->amount, 2, ',', ' ') }}</td>
                    <td>{{ $return->confirmed_at?->format('d.m.Y H:i') ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="text-secondary">{{ __('Возвратов нет') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="card-footer">{{ $returns->links() }}</div>
</div>
@endsection
