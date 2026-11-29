@extends('layouts.tabler')
@section('workspace_layout', 'ledger')

@section('title', __('Финансы — банковские выписки'))

@section('content')
<div class="page-header d-print-none">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Финансы') }}</div>
            <h1 class="page-title mt-1">{{ __('Банковские выписки') }}</h1>
            <div class="text-secondary mt-1">{{ __('Импорт CSV и сверка с платежами') }}</div>
        </div>
    </div>
</div>

@can('checkBoxPermission', 'finance.manage')
<div class="card mb-3">
    <div class="card-header"><div class="card-title">{{ __('Загрузить выписку') }}</div></div>
    <div class="card-body">
        <form method="post" action="{{ route('finance.bank-statements.store') }}" enctype="multipart/form-data" class="row g-2 align-items-end" data-submit-guard>
            @csrf
            <div class="col-md-4">
                <label class="form-label" for="bs-account">{{ __('Счёт') }}<span class="req">*</span></label>
                <select id="bs-account" name="account_id" class="form-select" required>
                    <option value="">{{ __('выберите') }}</option>
                    @foreach ($accounts as $account)
                        <option value="{{ $account->id }}" @selected((string) old('account_id') === (string) $account->id)>{{ $account->name }} ({{ $account->currency }})</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-5">
                <label class="form-label" for="bs-file">{{ __('Файл CSV') }}<span class="req">*</span></label>
                <input type="file" id="bs-file" name="file" class="form-control" accept=".csv,.txt,text/csv,text/plain" required>
                <div class="text-secondary small mt-1">{{ __('Колонки: date, amount, description; необязательно reference, counterparty. До 5 МБ и 5000 строк.') }}</div>
            </div>
            <div class="col-md-3">
                <button type="submit" class="btn btn-primary w-100"><i class="ti ti-upload me-1"></i>{{ __('Импортировать') }}</button>
            </div>
        </form>
    </div>
</div>
@endcan

<div class="card">
    <div class="table-responsive">
        <table data-record-key="1" class="table table-hover table-vcenter card-table">
            <thead>
                <tr>
                    <th scope="col">{{ __('Период') }}</th>
                    <th scope="col">{{ __('Счёт') }}</th>
                    <th scope="col">{{ __('Валюта') }}</th>
                    <th scope="col">{{ __('Статус') }}</th>
                    <th scope="col" class="text-end">{{ __('Строк') }}</th>
                    <th scope="col" class="text-end">{{ __('Сопоставлено') }}</th>
                    <th scope="col"></th>
                </tr>
            </thead>
            <tbody>
                @forelse ($statements as $statement)
                    <tr>
                        <td class="text-secondary">{{ $statement->period_start ?? '—' }} — {{ $statement->period_end ?? '—' }}</td>
                        <td class="crm-table__main">{{ $statement->account?->name ?? '—' }}</td>
                        <td>{{ $statement->currency }}</td>
                        <td><span class="crm-chip {{ $statement->status->value === 'reconciled' ? 'crm-chip--green' : 'crm-chip--grey' }}">{{ $statement->status->label() }}</span></td>
                        <td class="text-end">{{ (int) $statement->row_count }}</td>
                        <td class="text-end">{{ (int) $statement->matched_count }}</td>
                        <td class="text-end"><a class="btn btn-ghost-secondary btn-sm" href="{{ route('finance.bank-statements.show', $statement) }}">{{ __('Открыть') }}</a></td>
                    </tr>
                @empty
                    <tr><td colspan="7">@include('partials.empty-state', ['icon' => 'file', 'title' => __('Выписок пока нет'), 'text' => __('Загрузите CSV-файл банка — строки выписки можно будет сверить с платежами.')])</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($statements->hasPages())
        <div class="card-footer">{{ $statements->links('pagination::tabler') }}</div>
    @endif
</div>
@endsection
