@extends('layouts.tabler')
@section('workspace_layout', 'record')
@section('title', __('Тикет') . ' ' . $ticket->number)

@php
    $statusLabels = [
        'new' => __('Новый'),
        'open' => __('Открыт'),
        'pending' => __('Ожидание'),
        'resolved' => __('Решён'),
        'closed' => __('Закрыт'),
    ];
    $priorityLabels = [
        'low' => __('Низкий'),
        'medium' => __('Средний'),
        'high' => __('Высокий'),
        'urgent' => __('Срочный'),
    ];
    $channelLabels = [
        'website' => __('Сайт'),
        'telegram' => __('Telegram'),
        'whatsapp' => __('WhatsApp'),
        'instagram' => __('Instagram'),
        'greenapi' => __('Green API'),
    ];
    $statusChips = [
        'new' => 'crm-chip--grey',
        'open' => 'crm-chip--cyan',
        'pending' => 'crm-chip--orange',
        'resolved' => 'crm-chip--green',
        'closed' => 'crm-chip--grey',
    ];
    $priorityChips = [
        'low' => 'crm-chip--grey',
        'medium' => 'crm-chip--cyan',
        'high' => 'crm-chip--orange',
        'urgent' => 'crm-chip--red',
    ];
@endphp

@section('content')
<div class="page-header d-print-none mb-3">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Поддержка · Тикет') }}</div>
            <h1 class="page-title mt-1">{{ $ticket->number }} · {{ $ticket->subject }}</h1>
            <div class="text-secondary mt-1 d-flex align-items-center gap-2 flex-wrap">
                <span class="crm-chip {{ $statusChips[$ticket->status->value] ?? 'crm-chip--grey' }}">{{ $statusLabels[$ticket->status->value] ?? $ticket->status->value }}</span>
                <span class="crm-chip {{ $priorityChips[$ticket->priority->value] ?? 'crm-chip--grey' }}">{{ $priorityLabels[$ticket->priority->value] ?? $ticket->priority->value }}</span>
                <span class="crm-chip crm-chip--grey">{{ $channelLabels[$ticket->channel->value] ?? $ticket->channel->value }}</span>
                <span><i class="ti ti-calendar-event me-1"></i>{{ $ticket->created_at?->format('d.m.Y H:i') }}</span>
            </div>
        </div>
        <div class="col-auto d-print-none">
            <a class="btn btn-ghost-secondary me-1" href="{{ route('support.automation.index') }}"><i class="ti ti-bolt me-1"></i>{{ __('Автоматизации') }}</a>
            <a class="btn btn-ghost-secondary" href="{{ route('support.tickets.index') }}"><i class="ti ti-arrow-left me-1"></i>{{ __('К списку') }}</a>
        </div>
    </div>
</div>

<div class="crm-metrics mb-3">
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-circle-dot me-1"></i>{{ __('Статус') }}</div>
        <div class="crm-metric__value"><span class="crm-chip {{ $statusChips[$ticket->status->value] ?? 'crm-chip--grey' }}">{{ $statusLabels[$ticket->status->value] ?? $ticket->status->value }}</span></div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-exclamation-mark me-1"></i>{{ __('Приоритет') }}</div>
        <div class="crm-metric__value"><span class="crm-chip {{ $priorityChips[$ticket->priority->value] ?? 'crm-chip--grey' }}">{{ $priorityLabels[$ticket->priority->value] ?? $ticket->priority->value }}</span></div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-alarm me-1"></i>{{ __('SLA') }}</div>
        <div class="crm-metric__value {{ $ticket->sla_breached_at !== null ? 'text-danger' : '' }}">{{ $ticket->sla_due_at?->format('d.m.Y H:i') ?? '—' }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-message-check me-1"></i>{{ __('Первый ответ') }}</div>
        <div class="crm-metric__value">{{ $ticket->first_response_at?->format('d.m.Y H:i') ?? '—' }}</div>
    </div>
</div>

@if ($canManage)
<div class="card mb-3">
    <div class="card-header">
        <div class="card-title">{{ __('Управление тикетом') }}</div>
        <div class="card-actions text-secondary"><i class="ti ti-settings me-1"></i>{{ __('Быстрые действия') }}</div>
    </div>
    <div class="card-body">
        <div class="crm-form__section mb-3">
            <h3>{{ __('Маршрутизация') }}</h3>
            <div class="crm-form__desc">{{ __('Статус, приоритет и ответственный') }}</div>
            <div class="crm-form__row crm-form__row--3">
                <form method="post" action="{{ route('support.tickets.status.store', $ticket) }}" data-submit-guard>
                    @csrf
                    <div class="crm-form__field mb-0">
                        <label class="form-label" for="ticket-status">{{ __('Статус') }}</label>
                        <div class="input-group">
                            <select id="ticket-status" name="status" class="form-select">
                                @foreach ($statuses as $status)
                                    <option value="{{ $status->value }}" @selected($ticket->status === $status)>{{ $statusLabels[$status->value] ?? $status->value }}</option>
                                @endforeach
                            </select>
                            <button class="btn btn-primary" title="{{ __('Изменить статус') }}"><i class="ti ti-check"></i></button>
                        </div>
                    </div>
                </form>
                <form method="post" action="{{ route('support.tickets.priority.store', $ticket) }}" data-submit-guard>
                    @csrf
                    <div class="crm-form__field mb-0">
                        <label class="form-label" for="ticket-priority">{{ __('Приоритет') }}</label>
                        <div class="input-group">
                            <select id="ticket-priority" name="priority" class="form-select">
                                @foreach ($priorities as $priority)
                                    <option value="{{ $priority->value }}" @selected($ticket->priority === $priority)>{{ $priorityLabels[$priority->value] ?? $priority->value }}</option>
                                @endforeach
                            </select>
                            <button class="btn btn-primary" title="{{ __('Изменить приоритет') }}"><i class="ti ti-check"></i></button>
                        </div>
                    </div>
                </form>
                <form method="post" action="{{ route('support.tickets.assign.store', $ticket) }}" data-submit-guard>
                    @csrf
                    <div class="crm-form__field mb-0">
                        <label class="form-label" for="ticket-assignee">{{ __('Ответственный') }}</label>
                        <div class="input-group">
                            <select id="ticket-assignee" name="assignee_id" class="form-select">
                                <option value="">{{ __('Не назначен') }}</option>
                                @foreach ($employees as $employee)
                                    <option value="{{ $employee->id }}" @selected($ticket->assignee_id == $employee->id)>{{ trim($employee->last_name.' '.$employee->first_name) }}</option>
                                @endforeach
                            </select>
                            <button class="btn btn-primary" title="{{ __('Назначить') }}"><i class="ti ti-check"></i></button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
        <form method="post" action="{{ route('support.tickets.messages.store', $ticket) }}" data-submit-guard>
            @csrf
            <div class="crm-form__field mb-0">
                <label class="form-label" for="ticket-message">{{ __('Сообщение') }}</label>
                <textarea id="ticket-message" name="body" class="form-control" rows="3" maxlength="10000" required></textarea>
                <label class="form-check mt-2" for="ticket-internal">
                    <input class="form-check-input" type="checkbox" id="ticket-internal" name="is_internal" value="1">
                    <span class="form-check-label">{{ __('Внутренняя заметка') }}</span>
                </label>
                <button class="btn btn-primary mt-2"><i class="ti ti-plus me-1"></i>{{ __('Добавить') }}</button>
            </div>
        </form>
    </div>
</div>
@endif

<div class="card mb-3">
    <div class="card-header"><div class="card-title">{{ __('Описание') }}</div></div>
    <div class="card-body">@include('partials.rich-text', ['value' => $ticket->description])</div>
</div>

<div class="card mb-3">
    <div class="card-header">
        <div class="card-title">{{ __('История') }}</div>
        <div class="card-actions text-secondary">{{ count($history) }}</div>
    </div>
    <div class="table-responsive">
        <table class="table table-hover table-vcenter card-table">
            <thead>
                <tr>
                    <th scope="col">{{ __('Дата') }}</th>
                    <th scope="col">{{ __('Событие') }}</th>
                    <th scope="col">{{ __('Сотрудник') }}</th>
                    <th scope="col">{{ __('Данные') }}</th>
                </tr>
            </thead>
            <tbody>
            @forelse ($history as $event)
                <tr>
                    <td class="text-secondary crm-table-num">{{ \Illuminate\Support\Carbon::parse($event['created_at'])->format('d.m.Y H:i') }}</td>
                    <td><span class="crm-table__main">{{ __($event['kind']) }}</span></td>
                    <td class="text-secondary">{{ $event['actor'] ?? '—' }}</td>
                    <td><code class="text-secondary">{{ json_encode($event['payload'], JSON_UNESCAPED_UNICODE) }}</code></td>
                </tr>
            @empty
                <tr><td colspan="4">@include('partials.empty-state', ['icon' => 'history', 'title' => __('Событий нет'), 'text' => __('Действия с тикетом появятся здесь.')])</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <div class="card-title">{{ __('Запуски автоматизаций') }}</div>
        <div class="card-actions text-secondary">{{ count($runs) }}</div>
    </div>
    <div class="table-responsive">
        <table class="table table-hover table-vcenter card-table">
            <thead>
                <tr>
                    <th scope="col">{{ __('Правило') }}</th>
                    <th scope="col">{{ __('Событие') }}</th>
                    <th scope="col">{{ __('Результат') }}</th>
                </tr>
            </thead>
            <tbody>
            @forelse ($runs as $run)
                <tr>
                    <td><span class="crm-table__main">{{ $run['rule'] ?? '—' }}</span></td>
                    <td class="text-secondary">{{ $run['event_key'] }}</td>
                    <td><span class="crm-chip crm-chip--grey">{{ __($run['status']) }}</span></td>
                </tr>
            @empty
                <tr><td colspan="3">@include('partials.empty-state', ['icon' => 'bolt', 'title' => __('Автоматизации не запускались'), 'text' => __('Для этого тикета ещё не было запусков правил.')])</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
