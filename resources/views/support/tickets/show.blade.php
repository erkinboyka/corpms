@extends('layouts.tabler')
@section('workspace_layout', 'record')
@section('title', __('Тикет') . ' ' . $ticket->number)

@section('content')
<div class="page-header d-print-none">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Поддержка') }}</div>
            <h1 class="page-title mt-1">{{ $ticket->number }} · {{ $ticket->subject }}</h1>
            <div class="text-muted">{{ __('Канал') }}: {{ $ticket->channel->value }} · {{ __('Создан') }}: {{ $ticket->created_at?->format('d.m.Y H:i') }}</div>
        </div>
        <div class="col-auto"><a class="btn btn-ghost-secondary" href="{{ route('support.tickets.index') }}">{{ __('К списку') }}</a></div>
    </div>
</div>

<div class="crm-metrics">
    <div class="crm-metric">
        <div class="crm-metric__label">{{ __('Статус') }}</div>
        <div class="crm-metric__value"><span class="crm-chip">{{ __($ticket->status->value) }}</span></div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label">{{ __('Приоритет') }}</div>
        <div class="crm-metric__value">{{ __($ticket->priority->value) }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label">{{ __('SLA') }}</div>
        <div class="crm-metric__value {{ $ticket->sla_breached_at !== null ? 'text-danger' : '' }}">{{ $ticket->sla_due_at?->format('d.m.Y H:i') ?? '—' }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label">{{ __('Первый ответ') }}</div>
        <div class="crm-metric__value">{{ $ticket->first_response_at?->format('d.m.Y H:i') ?? '—' }}</div>
    </div>
</div>

@if ($canManage)
<div class="card mb-3">
    <div class="card-header"><div class="card-title">{{ __('Управление тикетом') }}</div></div>
    <div class="card-body">
        <div class="row g-2">
            <div class="col-md-3">
                <form method="post" action="{{ route('support.tickets.status.store', $ticket) }}">@csrf
                    <label class="form-label">{{ __('Статус') }}</label>
                    <div class="input-group">
                        <select name="status" class="form-select">
                            @foreach ($statuses as $status)
                                <option value="{{ $status->value }}" @selected($ticket->status === $status)>{{ __($status->value) }}</option>
                            @endforeach
                        </select>
                        <button class="btn btn-primary">{{ __('ОК') }}</button>
                    </div>
                </form>
            </div>
            <div class="col-md-3">
                <form method="post" action="{{ route('support.tickets.priority.store', $ticket) }}">@csrf
                    <label class="form-label">{{ __('Приоритет') }}</label>
                    <div class="input-group">
                        <select name="priority" class="form-select">
                            @foreach ($priorities as $priority)
                                <option value="{{ $priority->value }}" @selected($ticket->priority === $priority)>{{ __($priority->value) }}</option>
                            @endforeach
                        </select>
                        <button class="btn btn-primary">{{ __('ОК') }}</button>
                    </div>
                </form>
            </div>
            <div class="col-md-3">
                <form method="post" action="{{ route('support.tickets.assign.store', $ticket) }}">@csrf
                    <label class="form-label">{{ __('Ответственный') }}</label>
                    <div class="input-group">
                        <select name="assignee_id" class="form-select">
                            <option value="">{{ __('Не назначен') }}</option>
                            @foreach ($employees as $employee)
                                <option value="{{ $employee->id }}" @selected($ticket->assignee_id == $employee->id)>{{ trim($employee->last_name.' '.$employee->first_name) }}</option>
                            @endforeach
                        </select>
                        <button class="btn btn-primary">{{ __('ОК') }}</button>
                    </div>
                </form>
            </div>
        </div>
        <form method="post" action="{{ route('support.tickets.messages.store', $ticket) }}" class="mt-3">@csrf
            <label class="form-label">{{ __('Сообщение') }}</label>
            <textarea name="body" class="form-control" rows="3" maxlength="10000" required></textarea>
            <label class="form-check mt-2"><input class="form-check-input" type="checkbox" name="is_internal" value="1"> {{ __('Внутренняя заметка') }}</label>
            <button class="btn btn-primary mt-2">{{ __('Добавить') }}</button>
        </form>
    </div>
</div>
@endif

<div class="card mb-3">
    <div class="card-header"><div class="card-title">{{ __('Описание') }}</div></div>
    <div class="card-body">{{ $ticket->description }}</div>
</div>

<div class="card mb-3">
    <div class="card-header"><div class="card-title">{{ __('История') }}</div></div>
    <div class="table-responsive">
        <table class="table table-sm table-vcenter card-table">
            <thead><tr><th>{{ __('Дата') }}</th><th>{{ __('Событие') }}</th><th>{{ __('Сотрудник') }}</th><th>{{ __('Данные') }}</th></tr></thead>
            <tbody>
            @forelse ($history as $event)
                <tr>
                    <td>{{ \Illuminate\Support\Carbon::parse($event['created_at'])->format('d.m.Y H:i') }}</td>
                    <td>{{ __($event['kind']) }}</td>
                    <td>{{ $event['actor'] ?? '—' }}</td>
                    <td><code>{{ json_encode($event['payload'], JSON_UNESCAPED_UNICODE) }}</code></td>
                </tr>
            @empty
                <tr><td colspan="4" class="text-secondary">{{ __('Событий нет') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="card">
    <div class="card-header"><div class="card-title">{{ __('Запуски автоматизаций') }}</div></div>
    <div class="table-responsive">
        <table class="table table-sm table-vcenter card-table">
            <thead><tr><th>{{ __('Правило') }}</th><th>{{ __('Событие') }}</th><th>{{ __('Результат') }}</th></tr></thead>
            <tbody>
            @forelse ($runs as $run)
                <tr><td>{{ $run['rule'] ?? '—' }}</td><td>{{ $run['event_key'] }}</td><td>{{ __($run['status']) }}</td></tr>
            @empty
                <tr><td colspan="3" class="text-secondary">{{ __('Автоматизации не запускались') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
