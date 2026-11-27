@extends('layouts.tabler')
@section('workspace_layout', 'record')
@section('title', __('Тикеты поддержки'))

@section('content')
<div class="page-header d-print-none">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Поддержка') }}</div>
            <h1 class="page-title mt-1">{{ __('Тикеты поддержки') }}</h1>
            <div class="text-muted">{{ __('Всего') }}: {{ (int) $report['meta']['total'] }}</div>
        </div>
        <div class="col-auto">
            <a class="btn btn-ghost-secondary me-1" href="{{ route('support.automation.index') }}">{{ __('Автоматизации') }}</a>
            <a class="btn btn-ghost-secondary" href="{{ route('marketing.campaigns.index') }}">{{ __('Кампании') }}</a>
        </div>
    </div>
</div>

@if ($canManage)
<div class="card mb-3">
    <div class="card-header"><div class="card-title">{{ __('Новый тикет') }}</div></div>
    <div class="card-body">
        <form method="post" action="{{ route('support.tickets.store') }}" data-submit-guard>
            @csrf
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label">{{ __('Тема') }}<span class="req">*</span></label>
                    <input name="subject" class="form-control" maxlength="255" value="{{ old('subject') }}" required>
                </div>
                <div class="col-md-2">
                    <label class="form-label">{{ __('Приоритет') }}</label>
                    <select name="priority" class="form-select">
                        @foreach ($priorities as $priority)
                            <option value="{{ $priority->value }}" @selected(old('priority', 'medium') === $priority->value)>{{ __($priority->value) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">{{ __('Канал') }}<span class="req">*</span></label>
                    <select name="channel" class="form-select" required>
                        @foreach ($channels as $channel)
                            <option value="{{ $channel->value }}" @selected(old('channel', 'website') === $channel->value)>{{ $channel->value }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">{{ __('Клиент') }}</label>
                    <select name="client_id" class="form-select">
                        <option value="">{{ __('Без клиента') }}</option>
                        @foreach ($clients as $client)
                            <option value="{{ $client->id }}" @selected(old('client_id') == $client->id)>{{ $client->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-12">
                    <label class="form-label">{{ __('Описание') }}<span class="req">*</span></label>
                    <textarea name="description" class="form-control" rows="3" maxlength="10000" required>{{ old('description') }}</textarea>
                </div>
                <div class="col-md-4">
                    <label class="form-label">{{ __('Имя заявителя') }}</label>
                    <input name="requester_name" class="form-control" maxlength="255" value="{{ old('requester_name') }}">
                </div>
                <div class="col-md-4">
                    <label class="form-label">{{ __('Email заявителя') }}</label>
                    <input name="requester_email" type="email" class="form-control" maxlength="255" value="{{ old('requester_email') }}">
                </div>
                <div class="col-md-4">
                    <label class="form-label">{{ __('Идемпотентный ключ') }}</label>
                    <input name="business_key" class="form-control" maxlength="128" value="{{ old('business_key') }}">
                </div>
            </div>
            <div class="mt-3"><button class="btn btn-primary">{{ __('Создать тикет') }}</button></div>
        </form>
    </div>
</div>
@endif

<div class="card mb-3">
    <div class="card-body">
        <form method="get" class="row g-2 align-items-end">
            <div class="col-md-2">
                <label class="form-label" for="ticket-status">{{ __('Статус') }}</label>
                <select class="form-select" id="ticket-status" name="status">
                    <option value="all">{{ __('Все') }}</option>
                    <option value="open" @selected(request('status') === 'open')>{{ __('Открытые') }}</option>
                    @foreach ($statuses as $status)
                        <option value="{{ $status->value }}" @selected(request('status') === $status->value)>{{ __($status->value) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label" for="ticket-priority">{{ __('Приоритет') }}</label>
                <select class="form-select" id="ticket-priority" name="priority">
                    <option value="all">{{ __('Все') }}</option>
                    @foreach ($priorities as $priority)
                        <option value="{{ $priority->value }}" @selected(request('priority') === $priority->value)>{{ __($priority->value) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="ticket-q">{{ __('Поиск') }}</label>
                <input class="form-control" id="ticket-q" name="q" value="{{ request('q') }}" placeholder="{{ __('Номер или тема') }}">
            </div>
            <div class="col-auto"><button class="btn btn-primary">{{ __('Применить') }}</button></div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header"><div class="card-title">{{ __('Реестр тикетов') }}</div></div>
    <div class="table-responsive">
        <table class="table table-vcenter card-table">
            <thead><tr>
                <th>{{ __('Номер') }}</th><th>{{ __('Тема') }}</th><th>{{ __('Статус') }}</th>
                <th>{{ __('Приоритет') }}</th><th>{{ __('Ответственный') }}</th><th>{{ __('SLA') }}</th>
            </tr></thead>
            <tbody>
            @forelse ($report['items'] as $ticket)
                <tr>
                    <td><a href="{{ route('support.tickets.show', $ticket['id']) }}">{{ $ticket['number'] }}</a></td>
                    <td>{{ $ticket['subject'] }}</td>
                    <td><span class="crm-chip">{{ __($ticket['status']) }}</span></td>
                    <td>{{ __($ticket['priority']) }}</td>
                    <td>{{ $ticket['assignee'] ?? '—' }}</td>
                    <td>
                        @if ($ticket['sla_breached'])
                            <span class="text-danger">{{ __('Нарушен') }}</span>
                        @else
                            {{ $ticket['sla_due_at'] ? \Illuminate\Support\Carbon::parse($ticket['sla_due_at'])->format('d.m.Y H:i') : '—' }}
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-secondary">{{ __('Тикетов нет') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="card-footer">{{ __('Страница') }} {{ (int) $report['meta']['current_page'] }} / {{ (int) $report['meta']['last_page'] }}</div>
</div>
@endsection
