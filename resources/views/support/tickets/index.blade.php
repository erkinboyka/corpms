@extends('layouts.tabler')
@section('workspace_layout', 'stream')
@section('title', __('Тикеты поддержки'))

@php
    $ticketItems = $report['items'];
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
    $pageOpen = collect($ticketItems)->filter(static fn (array $ticket): bool => in_array($ticket['status'], ['new', 'open', 'pending'], true))->count();
    $pageBreached = collect($ticketItems)->filter(static fn (array $ticket): bool => (bool) $ticket['sla_breached'])->count();
@endphp

@section('content')
<div class="page-header d-print-none mb-3">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Поддержка') }}</div>
            <h1 class="page-title mt-1">{{ __('Тикеты поддержки') }}</h1>
            <div class="text-secondary mt-1">{{ __('Реестр обращений · всего') }} {{ (int) $report['meta']['total'] }}</div>
        </div>
        <div class="col-auto d-print-none">
            <a class="btn btn-ghost-secondary me-1" href="{{ route('support.automation.index') }}"><i class="ti ti-bolt me-1"></i>{{ __('Автоматизации') }}</a>
            <a class="btn btn-ghost-secondary me-1" href="{{ route('marketing.campaigns.index') }}"><i class="ti ti-campaign me-1"></i>{{ __('Кампании') }}</a>
            @if ($canManage)
                <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#newTicket"><i class="ti ti-plus me-1"></i>{{ __('Новый тикет') }}</button>
            @endif
        </div>
    </div>
</div>

<div class="crm-metrics mb-3">
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-inbox me-1"></i>{{ __('Всего тикетов') }}</div>
        <div class="crm-metric__value">{{ (int) $report['meta']['total'] }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-list me-1"></i>{{ __('В выборке') }}</div>
        <div class="crm-metric__value">{{ count($ticketItems) }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-player-play me-1"></i>{{ __('Открытых в выборке') }}</div>
        <div class="crm-metric__value">{{ $pageOpen }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-alarm me-1"></i>{{ __('SLA нарушено в выборке') }}</div>
        <div class="crm-metric__value {{ $pageBreached > 0 ? 'text-danger' : '' }}">{{ $pageBreached }}</div>
    </div>
</div>

<form method="get" class="crm-toolbar d-print-none">
    <div class="input-icon">
        <input type="search" name="q" class="form-control crm-search-input" value="{{ request('q') }}" placeholder="{{ __('Номер или тема…') }}" aria-label="{{ __('Поиск тикетов') }}">
        <span class="input-icon-addon"><i class="ti ti-search"></i></span>
    </div>
    <select name="status" class="form-select" aria-label="{{ __('Статус') }}" onchange="this.form.submit()">
        <option value="">{{ __('Все статусы') }}</option>
        <option value="open" @selected(request('status') === 'open')>{{ __('Открытые') }}</option>
        @foreach ($statuses as $status)
            @continue($status->value === 'open')
            <option value="{{ $status->value }}" @selected(request('status') === $status->value)>{{ $statusLabels[$status->value] ?? $status->value }}</option>
        @endforeach
    </select>
    <select name="priority" class="form-select" aria-label="{{ __('Приоритет') }}" onchange="this.form.submit()">
        <option value="">{{ __('Любой приоритет') }}</option>
        @foreach ($priorities as $priority)
            <option value="{{ $priority->value }}" @selected(request('priority') === $priority->value)>{{ $priorityLabels[$priority->value] ?? $priority->value }}</option>
        @endforeach
    </select>
    <div class="crm-toolbar__spacer"></div>
    <span class="crm-toolbar__count">{{ __('Показано') }} {{ count($ticketItems) }} {{ __('из') }} {{ (int) $report['meta']['total'] }}</span>
    <button class="btn btn-ghost-secondary"><i class="ti ti-search me-1"></i>{{ __('Найти') }}</button>
</form>

<div class="card">
    <div class="table-responsive">
        <table class="table table-hover table-vcenter card-table crm-thead-sticky">
            <thead>
                <tr>
                    <th scope="col">{{ __('Номер') }}</th>
                    <th scope="col">{{ __('Тема') }}</th>
                    <th scope="col">{{ __('Статус') }}</th>
                    <th scope="col">{{ __('Приоритет') }}</th>
                    <th scope="col">{{ __('Ответственный') }}</th>
                    <th scope="col">{{ __('Канал') }}</th>
                    <th scope="col">{{ __('SLA') }}</th>
                    <th scope="col" class="text-end">{{ __('Действия') }}</th>
                </tr>
            </thead>
            <tbody>
            @forelse ($ticketItems as $ticket)
                <tr>
                    <td class="text-secondary crm-table-num">{{ $ticket['number'] }}</td>
                    <td>
                        <a class="text-reset text-decoration-none" href="{{ route('support.tickets.show', $ticket['id']) }}"><span class="crm-table__main">{{ $ticket['subject'] }}</span></a>
                        <div class="crm-table__sub">{{ $ticket['client'] ?? __('Без клиента') }}</div>
                    </td>
                    <td><span class="crm-chip {{ $statusChips[$ticket['status']] ?? 'crm-chip--grey' }}">{{ $statusLabels[$ticket['status']] ?? $ticket['status'] }}</span></td>
                    <td><span class="crm-chip {{ $priorityChips[$ticket['priority']] ?? 'crm-chip--grey' }}">{{ $priorityLabels[$ticket['priority']] ?? $ticket['priority'] }}</span></td>
                    <td class="text-secondary">{{ $ticket['assignee'] ?? '—' }}</td>
                    <td class="text-secondary">{{ $channelLabels[$ticket['channel']] ?? $ticket['channel'] }}</td>
                    <td class="crm-table-num">
                        @if ($ticket['sla_breached'])
                            <span class="crm-chip crm-chip--red"><i class="ti ti-alert-circle me-1"></i>{{ __('Нарушен') }}</span>
                        @else
                            <span class="text-secondary">{{ $ticket['sla_due_at'] ? \Illuminate\Support\Carbon::parse($ticket['sla_due_at'])->format('d.m.Y H:i') : '—' }}</span>
                        @endif
                    </td>
                    <td class="text-end">
                        <a class="btn btn-sm btn-ghost-secondary crm-row-actions" href="{{ route('support.tickets.show', $ticket['id']) }}" title="{{ __('Открыть') }}"><i class="ti ti-chevron-right"></i></a>
                    </td>
                </tr>
            @empty
                <tr><td colspan="8">@include('partials.empty-state', ['icon' => 'inbox', 'title' => __('Тикетов нет'), 'text' => __('По выбранным фильтрам тикетов не найдено. Снимите фильтр или создайте тикет.')])</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="card-footer d-flex align-items-center">
        <div class="text-secondary me-auto">{{ __('Страница') }} {{ (int) $report['meta']['current_page'] }} {{ __('из') }} {{ (int) $report['meta']['last_page'] }}</div>
        @include('partials.pagination-meta', ['meta' => $report['meta']])
    </div>
</div>

@if ($canManage)
<div class="modal modal-blur fade" id="newTicket" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable" role="document">
        <form class="modal-content" method="post" action="{{ route('support.tickets.store') }}" data-submit-guard>
            @csrf
            <div class="modal-header"><h5 class="modal-title">{{ __('Новый тикет') }}</h5></div>
            <div class="modal-body">
                <div class="crm-form__section">
                    <h3>{{ __('Обращение') }}</h3>
                    <div class="crm-form__desc">{{ __('Тема и описание проблемы — основа обращения') }}</div>
                    <div class="crm-form__field">
                        <label class="form-label" for="ticket-subject">{{ __('Тема') }}<span class="req">*</span></label>
                        <input type="text" id="ticket-subject" name="subject" class="form-control" maxlength="255" value="{{ old('subject') }}" required>
                    </div>
                    <div class="crm-form__field mb-0">
                        <label class="form-label" for="ticket-description">{{ __('Описание') }}<span class="req">*</span></label>
                        <textarea data-crm-rich id="ticket-description" name="description" class="form-control" rows="4" maxlength="10000" required placeholder="{{ __('Опишите проблему подробно…') }}">{{ old('description') }}</textarea>
                    </div>
                </div>
                <div class="crm-form__section">
                    <h3>{{ __('Маршрутизация') }}</h3>
                    <div class="crm-form__desc">{{ __('Приоритет, канал поступления и клиент') }}</div>
                    <div class="crm-form__row crm-form__row--3">
                        <div class="crm-form__field">
                            <label class="form-label" for="ticket-priority-new">{{ __('Приоритет') }}</label>
                            <select id="ticket-priority-new" name="priority" class="form-select">
                                @foreach ($priorities as $priority)
                                    <option value="{{ $priority->value }}" @selected(old('priority', 'medium') === $priority->value)>{{ $priorityLabels[$priority->value] ?? $priority->value }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="crm-form__field">
                            <label class="form-label" for="ticket-channel-new">{{ __('Канал') }}<span class="req">*</span></label>
                            <select id="ticket-channel-new" name="channel" class="form-select" required>
                                @foreach ($channels as $channel)
                                    <option value="{{ $channel->value }}" @selected(old('channel', 'website') === $channel->value)>{{ $channelLabels[$channel->value] ?? $channel->value }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="crm-form__field">
                            <label class="form-label" for="ticket-client-new">{{ __('Клиент') }}</label>
                            <select id="ticket-client-new" name="client_id" class="form-select">
                                <option value="">{{ __('Без клиента') }}</option>
                                @foreach ($clients as $client)
                                    <option value="{{ $client->id }}" @selected(old('client_id') == $client->id)>{{ $client->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                </div>
                <div class="crm-form__section mb-0">
                    <h3>{{ __('Заявитель') }}</h3>
                    <div class="crm-form__desc">{{ __('Контакты и ключ идемпотентности для повторных обращений') }}</div>
                    <div class="crm-form__row crm-form__row--3">
                        <div class="crm-form__field">
                            <label class="form-label" for="ticket-requester-name">{{ __('Имя заявителя') }}</label>
                            <input type="text" id="ticket-requester-name" name="requester_name" class="form-control" maxlength="255" value="{{ old('requester_name') }}">
                        </div>
                        <div class="crm-form__field">
                            <label class="form-label" for="ticket-requester-email">{{ __('Email заявителя') }}</label>
                            <input type="email" id="ticket-requester-email" name="requester_email" class="form-control" maxlength="255" value="{{ old('requester_email') }}">
                        </div>
                        <div class="crm-form__field">
                            <label class="form-label" for="ticket-business-key">{{ __('Идемпотентный ключ') }}</label>
                            <input type="text" id="ticket-business-key" name="business_key" class="form-control" maxlength="128" value="{{ old('business_key') }}">
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Отмена') }}</button>
                <button type="submit" class="btn btn-primary">{{ __('Создать тикет') }}</button>
            </div>
        </form>
    </div>
</div>
@endif
@endsection
