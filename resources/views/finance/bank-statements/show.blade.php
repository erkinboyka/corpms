@extends('layouts.tabler')
@section('workspace_layout', 'record')

@section('title', __('Финансы — выписка ') . $statement->id)

@section('content')
@php
    $money = static fn (mixed $value): string => $value === null ? '—' : number_format((float) $value, 2, ',', ' ');
@endphp
<div class="page-header d-print-none">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Финансы · Выписка') }}</div>
            <h1 class="page-title mt-1">{{ $statement->account?->name ?? __('Выписка') }} №{{ $statement->id }}</h1>
            <div class="text-secondary mt-1 d-flex align-items-center gap-2 flex-wrap">
                <span class="crm-chip {{ $statement->status->value === 'reconciled' ? 'crm-chip--green' : 'crm-chip--grey' }}">{{ $statement->status->label() }}</span>
                <span>{{ $statement->period_start ?? '—' }} — {{ $statement->period_end ?? '—' }}</span>
                <span>{{ $statement->currency }}</span>
            </div>
        </div>
        <div class="col-auto d-print-none">
            <a class="btn btn-ghost-secondary" href="{{ route('finance.bank-statements.index') }}">{{ __('К списку') }}</a>
            @can('checkBoxPermission', 'finance.manage')
                <form method="post" action="{{ route('finance.bank-statements.reconcile', $statement) }}" class="d-inline" data-submit-guard>@csrf
                    <button class="btn btn-primary"><i class="ti ti-link me-1"></i>{{ __('Сверить') }}</button>
                </form>
            @endcan
        </div>
    </div>
</div>

<div class="crm-metrics">
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-list"></i>{{ __('Строк') }}</div>
        <div class="crm-metric__value" style="font-size: 1.2rem; padding-top: 8px;">{{ (int) $statement->row_count }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label" style="color: var(--crm-success);"><i class="ti ti-check"></i>{{ __('Сопоставлено') }}</div>
        <div class="crm-metric__value" style="font-size: 1.2rem; padding-top: 8px;">{{ (int) $statement->matched_count }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-wallet"></i>{{ __('Начальный остаток') }}</div>
        <div class="crm-metric__value" style="font-size: 1.2rem; padding-top: 8px;">{{ $money($statement->opening_balance) }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-cash"></i>{{ __('Конечный остаток') }}</div>
        <div class="crm-metric__value" style="font-size: 1.2rem; padding-top: 8px;">{{ $money($statement->closing_balance) }}</div>
    </div>
</div>

<div class="card mb-3">
    <div class="card-body">
        <div class="text-secondary small">{{ __('Загрузил') }}</div>
        <div>{{ $statement->importer?->name ?? '—' }}</div>
        <div class="text-secondary small mt-2">{{ __('Файл') }}</div>
        <div class="small">{{ $statement->source_path ?: '—' }}</div>
        <div class="text-secondary small mt-2">{{ __('Примечание') }}</div>
        <div>{{ __('Импорт не создаёт проводки: сопоставление только связывает строку с платежом.') }}</div>
    </div>
</div>

<div class="card">
    <div class="table-responsive">
        <table data-record-key="0" class="table table-hover table-vcenter card-table">
            <thead>
                <tr>
                    <th scope="col">#</th>
                    <th scope="col">{{ __('Дата') }}</th>
                    <th scope="col">{{ __('Описание') }}</th>
                    <th scope="col">{{ __('Контрагент') }}</th>
                    <th scope="col">{{ __('Ссылка') }}</th>
                    <th scope="col">{{ __('Направление') }}</th>
                    <th scope="col" class="text-end">{{ __('Сумма') }}</th>
                    <th scope="col">{{ __('Статус') }}</th>
                    <th scope="col">{{ __('Правило') }}</th>
                    <th scope="col"></th>
                </tr>
            </thead>
            <tbody>
                @forelse ($lines as $line)
                    <tr>
                        <td class="text-secondary">{{ (int) $line->row_number }}</td>
                        <td class="text-secondary">{{ $line->booked_at ?? '—' }}</td>
                        <td class="crm-table__main">{{ $line->description ?: '—' }}</td>
                        <td>{{ $line->counterparty ?: '—' }}</td>
                        <td class="small">{{ $line->reference ?: '—' }}</td>
                        <td><span class="crm-chip {{ $line->direction === 'income' ? 'crm-chip--green' : 'crm-chip--red' }}">{{ $line->direction === 'income' ? __('Приход') : __('Расход') }}</span></td>
                        <td class="text-end fw-semibold {{ $line->direction === 'income' ? 'text-success' : 'text-danger' }}">{{ $line->direction === 'income' ? '+' : '−' }}{{ $money($line->amount) }}</td>
                        <td><span class="crm-chip {{ $line->status->value === 'matched' ? 'crm-chip--green' : 'crm-chip--grey' }}">{{ $line->status->label() }}@if ($line->notes === 'ambiguous') · {{ __('неоднозначно') }}@endif</span></td>
                        <td class="small">{{ $line->match_rule?->label() ?? '—' }}@if ($line->match_score !== null) ({{ (int) $line->match_score }})@endif</td>
                        <td class="text-end">
                            @can('checkBoxPermission', 'finance.manage')
                                @if ($line->status->value === 'matched')
                                    <form method="post" action="{{ route('finance.bank-statement-lines.unmatch', $line) }}" class="d-inline" data-submit-guard>@csrf
                                        <button class="btn btn-ghost-secondary btn-sm">{{ __('Снять') }}</button>
                                    </form>
                                @endif
                            @endcan
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="10">@include('partials.empty-state', ['icon' => 'file', 'title' => __('Строк нет'), 'text' => __('Выписка загружена без операций.')])</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
