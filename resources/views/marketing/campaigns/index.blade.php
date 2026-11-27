@extends('layouts.tabler')
@section('workspace_layout', 'record')
@section('title', __('Кампании рассылок'))

@section('content')
<div class="page-header d-print-none">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Маркетинг') }}</div>
            <h1 class="page-title mt-1">{{ __('Планирование кампаний') }}</h1>
            <div class="text-muted">{{ __('Письма не отправляются: система готовит аудиторию и статус кампании.') }}</div>
        </div>
        <div class="col-auto"><a class="btn btn-ghost-secondary" href="{{ route('support.tickets.index') }}">{{ __('К тикетам') }}</a></div>
    </div>
</div>

@if ($canManage)
<div class="card mb-3">
    <div class="card-header"><div class="card-title">{{ __('Новая кампания') }}</div></div>
    <div class="card-body">
        <form method="post" action="{{ route('marketing.campaigns.store') }}">@csrf
            <div class="row g-3">
                <div class="col-md-3">
                    <label class="form-label">{{ __('Название') }}<span class="req">*</span></label>
                    <input name="name" class="form-control" maxlength="120" value="{{ old('name') }}" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label">{{ __('Тема письма') }}</label>
                    <input name="subject" class="form-control" maxlength="255" value="{{ old('subject') }}">
                </div>
                <div class="col-md-3">
                    <label class="form-label">{{ __('Плановая дата') }}</label>
                    <input name="scheduled_at" type="datetime-local" class="form-control" value="{{ old('scheduled_at') }}">
                </div>
                <div class="col-md-3">
                    <label class="form-label">{{ __('Аудитория') }}</label>
                    <select name="audience[]" class="form-select" multiple size="3">
                        @foreach ($clients as $client)
                            <option value="{{ $client->id }}" @selected(is_array(old('audience')) && in_array($client->id, old('audience')))>{{ $client->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-12">
                    <label class="form-label">{{ __('Текст') }}</label>
                    <textarea name="body" class="form-control" rows="3" maxlength="10000">{{ old('body') }}</textarea>
                </div>
            </div>
            <div class="mt-3"><button class="btn btn-primary">{{ __('Создать кампанию') }}</button></div>
        </form>
    </div>
</div>
@endif

<div class="card">
    <div class="card-header"><div class="card-title">{{ __('Кампании') }}</div></div>
    <div class="table-responsive">
        <table class="table table-vcenter card-table">
            <thead><tr><th>{{ __('Номер') }}</th><th>{{ __('Название') }}</th><th>{{ __('Статус') }}</th><th class="text-end">{{ __('Получатели') }}</th><th class="text-end">{{ __('Некорректные email') }}</th><th></th></tr></thead>
            <tbody>
            @forelse ($report['items'] as $campaign)
                <tr>
                    <td>{{ $campaign['number'] }}</td>
                    <td><a href="{{ route('marketing.campaigns.show', $campaign['id']) }}">{{ $campaign['name'] }}</a></td>
                    <td><span class="crm-chip">{{ __($campaign['status']) }}</span></td>
                    <td class="text-end">{{ (int) $campaign['recipients']['planned'] }}</td>
                    <td class="text-end">{{ (int) $campaign['recipients']['invalid'] }}</td>
                    <td class="text-end"><a class="btn btn-sm btn-ghost-secondary" href="{{ route('marketing.campaigns.show', $campaign['id']) }}">{{ __('Открыть') }}</a></td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-secondary">{{ __('Кампаний нет') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="card-footer">{{ __('Страница') }} {{ (int) $report['meta']['current_page'] }} / {{ (int) $report['meta']['last_page'] }}</div>
</div>
@endsection
