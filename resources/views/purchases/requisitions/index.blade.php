@extends('layouts.tabler')
@section('workspace_layout', 'directory')

@section('title', __('Заявки на закупку'))

@section('content')
<div class="page-header d-print-none">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Склад') }} · {{ __('Закупки') }}</div>
            <h1 class="page-title mt-1">{{ __('Заявки на закупку') }}</h1>
            <div class="text-secondary mt-1">{{ __('Черновик → на согласовании → согласована → в заказ') }}</div>
        </div>
        <div class="col-auto d-print-none">
            <a class="btn btn-ghost-secondary me-1" href="{{ route('purchases.debts.index') }}"><i class="ti ti-wallet me-1"></i>{{ __('Долги поставщикам') }}</a>
            <a class="btn btn-ghost-secondary me-1" href="{{ route('purchases.index') }}"><i class="ti ti-arrow-left me-1"></i>{{ __('К заказам') }}</a>
            @can('checkBoxPermission', 'purchases.manage')
            <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#newRequisition"><i class="ti ti-plus me-1"></i>{{ __('Новая заявка') }}</button>
            @endcan
        </div>
    </div>
</div>

<form method="get" class="crm-toolbar">
    <div class="input-icon">
        <input type="search" name="q" class="form-control crm-search-input" value="{{ $search }}" placeholder="{{ __('Поиск: номер, название…') }}" aria-label="{{ __('Поиск заявки') }}">
        <span class="input-icon-addon"><i class="ti ti-search"></i></span>
    </div>
    <div>
        <label class="form-label" for="req-status">{{ __('Статус') }}</label>
        <select id="req-status" name="status" class="form-select" onchange="this.form.submit()">
            <option value="">{{ __('все') }}</option>
            @foreach ($statuses as $status)
                <option value="{{ $status->value }}" @selected($statusFilter === $status->value)>{{ $status->label() }}</option>
            @endforeach
        </select>
    </div>
    <div class="crm-toolbar__spacer"></div>
    <span class="crm-toolbar__count">{{ __('Всего') }} {{ $requisitions->total() }}</span>
</form>

<div class="card">
    <div class="table-responsive">
        <table class="table table-hover table-vcenter card-table">
            <thead>
                <tr>
                    <th>{{ __('Номер') }}</th>
                    <th>{{ __('Название') }}</th>
                    <th>{{ __('Склад') }}</th>
                    <th>{{ __('Статус') }}</th>
                    <th>{{ __('Нужна') }}</th>
                    <th class="text-end">{{ __('Действия') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($requisitions as $requisition)
                    @php
                        $chip = match ($requisition->status->value) {
                            'draft' => 'crm-chip--grey',
                            'submitted' => '',
                            'approved', 'converted' => 'crm-chip--green',
                            default => 'crm-chip--red',
                        };
                    @endphp
                    <tr>
                        <td>
                            <a class="crm-table__main text-decoration-none" href="{{ route('purchases.requisitions.show', $requisition) }}">{{ $requisition->number }}</a>
                            <div class="crm-table__sub">{{ __('позиций') }} {{ $requisition->items->count() }}</div>
                        </td>
                        <td>{{ $requisition->title }}</td>
                        <td>{{ $requisition->warehouse?->name ?? '—' }}</td>
                        <td><span class="crm-chip {{ $chip }}">{{ $requisition->status->label() }}</span></td>
                        <td class="text-secondary text-nowrap">{{ $requisition->needed_by_date?->format('d.m.Y') ?? '—' }}</td>
                        <td class="text-end">
                            <a class="btn btn-sm btn-ghost-secondary" href="{{ route('purchases.requisitions.show', $requisition) }}" title="{{ __('Открыть') }}"><i class="ti ti-eye"></i></a>
                            @can('checkBoxPermission', 'purchases.manage')
                                @if ($requisition->status->value === 'draft')
                                    <form method="post" action="{{ route('purchases.requisitions.submit', $requisition) }}" class="d-inline">@csrf
                                        <button class="btn btn-sm btn-ghost-secondary" title="{{ __('Отправить') }}"><i class="ti ti-send"></i></button>
                                    </form>
                                    <form method="post" action="{{ route('purchases.requisitions.cancel', $requisition) }}" class="d-inline">@csrf
                                        <button class="btn btn-sm btn-ghost-danger" title="{{ __('Отменить') }}"><i class="ti ti-x"></i></button>
                                    </form>
                                @endif
                            @endcan
                            @can('checkBoxPermission', 'purchases.approve')
                                @if ($requisition->status->value === 'submitted')
                                    <form method="post" action="{{ route('purchases.requisitions.approve', $requisition) }}" class="d-inline">@csrf
                                        <button class="btn btn-sm btn-ghost-green" title="{{ __('Согласовать') }}"><i class="ti ti-check"></i></button>
                                    </form>
                                @endif
                            @endcan
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6">@include('partials.empty-state', ['icon' => 'clipboard-list', 'title' => __('Заявок пока нет'), 'text' => __('Создайте заявку: укажите склад, позиции и отправьте на согласование.')])</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($requisitions->hasPages())
        <div class="card-footer">{{ $requisitions->links() }}</div>
    @endif
</div>

@can('checkBoxPermission', 'purchases.manage')
<div class="modal modal-blur fade" id="newRequisition" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg" role="document">
        <form class="modal-content" method="post" action="{{ route('purchases.requisitions.store') }}">
            @csrf
            <div class="modal-header"><h5 class="modal-title">{{ __('Новая заявка на закупку') }}</h5></div>
            <div class="modal-body">
                <div class="crm-form__row">
                    <div class="crm-form__field">
                        <label class="form-label" for="req-number">{{ __('Номер') }}</label>
                        <input type="text" id="req-number" name="number" class="form-control" value="{{ old('number') }}" maxlength="32" placeholder="{{ __('например, PR-2026-000001') }}">
                    </div>
                    <div class="crm-form__field">
                        <label class="form-label" for="req-title">{{ __('Название') }}<span class="req">*</span></label>
                        <input type="text" id="req-title" name="title" class="form-control" value="{{ old('title') }}" maxlength="150" required>
                    </div>
                    <div class="crm-form__field">
                        <label class="form-label" for="req-warehouse">{{ __('Склад') }}<span class="req">*</span></label>
                        <select id="req-warehouse" name="warehouse_id" class="form-select" required>
                            @foreach ($warehouses as $warehouse)
                                <option value="{{ $warehouse->id }}" @selected((string) old('warehouse_id') === (string) $warehouse->id)>{{ $warehouse->name }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <div class="crm-form__row">
                    <div class="crm-form__field">
                        <label class="form-label" for="req-needed">{{ __('Нужна к') }}</label>
                        <input type="date" id="req-needed" name="needed_by_date" class="form-control" value="{{ old('needed_by_date') }}">
                    </div>
                    <div class="crm-form__field">
                        <label class="form-label" for="req-notes">{{ __('Примечание') }}</label>
                        <input type="text" id="req-notes" name="notes" class="form-control" value="{{ old('notes') }}" maxlength="2000">
                    </div>
                    <div class="crm-form__field">
                        <label class="form-label" for="req-single">{{ __('Причина единственного поставщика') }}</label>
                        <input type="text" id="req-single" name="single_source_reason" class="form-control" value="{{ old('single_source_reason') }}" maxlength="2000">
                    </div>
                </div>
                <div class="crm-form__section">
                    <h3>{{ __('Позиции заявки') }}</h3>
                    <div class="crm-form__row">
                        <div class="crm-form__field mb-0">
                            <label class="form-label">{{ __('Товар') }}</label>
                            <select name="items[0][product_id]" class="form-select">
                                <option value="">{{ __('не указан') }}</option>
                                @foreach ($products as $product)
                                    <option value="{{ $product->id }}" @selected((string) old('items.0.product_id') === (string) $product->id)>{{ $product->name }} ({{ $product->sku }})</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="crm-form__field mb-0">
                            <label class="form-label">{{ __('Название') }}<span class="req">*</span></label>
                            <input type="text" name="items[0][name]" class="form-control" value="{{ old('items.0.name') }}" maxlength="150" required>
                        </div>
                        <div class="crm-form__field mb-0">
                            <label class="form-label">{{ __('Кол-во') }}<span class="req">*</span></label>
                            <input type="number" name="items[0][quantity]" class="form-control" step="0.001" min="0.001" value="{{ old('items.0.quantity', 1) }}" required>
                        </div>
                        <div class="crm-form__field mb-0">
                            <label class="form-label">{{ __('Оценка') }}</label>
                            <input type="number" name="items[0][estimated_price]" class="form-control" step="0.01" min="0" value="{{ old('items.0.estimated_price', 0) }}">
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Отмена') }}</button>
                <button type="submit" class="btn btn-primary">{{ __('Создать заявку') }}</button>
            </div>
        </form>
    </div>
</div>
@endcan
@endsection
