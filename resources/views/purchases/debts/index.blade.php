@extends('layouts.tabler')
@section('workspace_layout', 'directory')

@section('title', __('Долги поставщикам'))

@section('content')
<div class="page-header d-print-none">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Склад') }} · {{ __('Закупки') }}</div>
            <h1 class="page-title mt-1">{{ __('Долги поставщикам') }}</h1>
            <div class="text-secondary mt-1">{{ __('Выставленные счета поставщиков с неоплаченным остатком') }}</div>
        </div>
        <div class="col-auto d-print-none">
            <a class="btn btn-ghost-secondary" href="{{ route('purchases.requisitions.index') }}"><i class="ti ti-arrow-left me-1"></i>{{ __('К заявкам') }}</a>
        </div>
    </div>
</div>

<div class="card">
    <div class="table-responsive">
        <table class="table table-hover table-vcenter card-table">
            <thead>
                <tr>
                    <th>{{ __('Счёт') }}</th>
                    <th>{{ __('Поставщик') }}</th>
                    <th>{{ __('Заказ') }}</th>
                    <th>{{ __('Срок оплаты') }}</th>
                    <th class="text-end">{{ __('Сумма') }}</th>
                    <th class="text-end">{{ __('Остаток') }}</th>
                    <th>{{ __('Статус') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($invoices as $invoice)
                    <tr>
                        <td>{{ $invoice->number }}</td>
                        <td>{{ $invoice->supplier_name ?? '—' }}</td>
                        <td>
                            @if ($invoice->purchaseOrder)
                                <a class="text-decoration-none" href="{{ route('purchases.show', $invoice->purchaseOrder) }}">{{ $invoice->purchaseOrder->number }}</a>
                            @else
                                —
                            @endif
                        </td>
                        <td class="text-secondary text-nowrap">{{ $invoice->due_date?->format('d.m.Y') ?? '—' }}</td>
                        <td class="text-end">{{ number_format((float) $invoice->amount, 2, ',', ' ') }} {{ $invoice->currency ?? 'TJS' }}</td>
                        <td class="text-end">{{ number_format((float) $invoice->remaining, 2, ',', ' ') }}</td>
                        <td>
                            @if ($invoice->overdue)
                                <span class="crm-chip crm-chip--red">{{ __('Просрочено') }}</span>
                            @else
                                <span class="crm-chip">{{ __('В срок') }}</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7">@include('partials.empty-state', ['icon' => 'wallet', 'title' => __('Задолженности нет'), 'text' => __('Открытых счетов поставщиков с остатком к оплате нет.')])</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
