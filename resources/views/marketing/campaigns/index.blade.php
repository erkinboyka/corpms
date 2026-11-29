@extends('layouts.tabler')
@section('workspace_layout', 'planning')
@section('title', __('Кампании рассылок'))

@php
    $campaignItems = $report['items'];
    $statusLabels = [
        'draft' => __('Черновик'),
        'prepared' => __('Подготовлена'),
        'cancelled' => __('Отменена'),
    ];
    $statusChips = [
        'draft' => 'crm-chip--grey',
        'prepared' => 'crm-chip--green',
        'cancelled' => 'crm-chip--red',
    ];
    $pagePlanned = collect($campaignItems)->sum(static fn (array $campaign): int => (int) $campaign['recipients']['planned']);
    $pageInvalid = collect($campaignItems)->sum(static fn (array $campaign): int => (int) $campaign['recipients']['invalid']);
    $pageDrafts = collect($campaignItems)->filter(static fn (array $campaign): bool => $campaign['status'] === 'draft')->count();
@endphp

@section('content')
<div class="page-header d-print-none mb-3">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Маркетинг') }}</div>
            <h1 class="page-title mt-1">{{ __('Кампании рассылок') }}</h1>
            <div class="text-secondary mt-1">{{ __('Письма не отправляются: система готовит аудиторию и статус кампании.') }}</div>
        </div>
        <div class="col-auto d-print-none">
            <a class="btn btn-ghost-secondary me-1" href="{{ route('support.tickets.index') }}"><i class="ti ti-inbox me-1"></i>{{ __('К тикетам') }}</a>
            @if ($canManage)
                <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#newCampaign"><i class="ti ti-plus me-1"></i>{{ __('Новая кампания') }}</button>
            @endif
        </div>
    </div>
</div>

<div class="crm-metrics mb-3">
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-send me-1"></i>{{ __('Всего кампаний') }}</div>
        <div class="crm-metric__value">{{ (int) $report['meta']['total'] }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-file-description me-1"></i>{{ __('Черновиков в выборке') }}</div>
        <div class="crm-metric__value">{{ $pageDrafts }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-users me-1"></i>{{ __('Получателей в выборке') }}</div>
        <div class="crm-metric__value">{{ $pagePlanned }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-alert-circle me-1"></i>{{ __('Некорректных email') }}</div>
        <div class="crm-metric__value {{ $pageInvalid > 0 ? 'text-danger' : '' }}">{{ $pageInvalid }}</div>
    </div>
</div>

<form method="get" class="crm-toolbar d-print-none">
    <div class="input-icon">
        <input type="search" name="q" class="form-control crm-search-input" value="{{ request('q') }}" placeholder="{{ __('Название кампании…') }}" aria-label="{{ __('Поиск кампаний') }}">
        <span class="input-icon-addon"><i class="ti ti-search"></i></span>
    </div>
    <select name="status" class="form-select" aria-label="{{ __('Статус') }}" onchange="this.form.submit()">
        <option value="">{{ __('Все статусы') }}</option>
        @foreach ($statuses as $status)
            <option value="{{ $status->value }}" @selected(request('status') === $status->value)>{{ $statusLabels[$status->value] ?? $status->value }}</option>
        @endforeach
    </select>
    <div class="crm-toolbar__spacer"></div>
    <span class="crm-toolbar__count">{{ __('Показано') }} {{ count($campaignItems) }} {{ __('из') }} {{ (int) $report['meta']['total'] }}</span>
    <button class="btn btn-ghost-secondary"><i class="ti ti-search me-1"></i>{{ __('Найти') }}</button>
</form>

<div class="card">
    <div class="table-responsive">
        <table class="table table-hover table-vcenter card-table crm-thead-sticky">
            <thead>
                <tr>
                    <th scope="col">{{ __('Номер') }}</th>
                    <th scope="col">{{ __('Название') }}</th>
                    <th scope="col">{{ __('Статус') }}</th>
                    <th scope="col" class="text-end">{{ __('Получатели') }}</th>
                    <th scope="col" class="text-end">{{ __('Некорректные email') }}</th>
                    <th scope="col">{{ __('Плановая дата') }}</th>
                    <th scope="col" class="text-end">{{ __('Действия') }}</th>
                </tr>
            </thead>
            <tbody>
            @forelse ($campaignItems as $campaign)
                <tr>
                    <td class="text-secondary crm-table-num">{{ $campaign['number'] }}</td>
                    <td>
                        <a class="text-reset text-decoration-none" href="{{ route('marketing.campaigns.show', $campaign['id']) }}"><span class="crm-table__main">{{ $campaign['name'] }}</span></a>
                        <div class="crm-table__sub">{{ $campaign['subject'] ?: __('Без темы') }}</div>
                    </td>
                    <td><span class="crm-chip {{ $statusChips[$campaign['status']] ?? 'crm-chip--grey' }}">{{ $statusLabels[$campaign['status']] ?? $campaign['status'] }}</span></td>
                    <td class="text-end crm-table-num">{{ (int) $campaign['recipients']['planned'] }}</td>
                    <td class="text-end crm-table-num {{ (int) $campaign['recipients']['invalid'] > 0 ? 'text-danger' : '' }}">{{ (int) $campaign['recipients']['invalid'] }}</td>
                    <td class="text-secondary crm-table-num">{{ $campaign['scheduled_at'] ? \Illuminate\Support\Carbon::parse($campaign['scheduled_at'])->format('d.m.Y H:i') : '—' }}</td>
                    <td class="text-end">
                        <a class="btn btn-sm btn-ghost-secondary crm-row-actions" href="{{ route('marketing.campaigns.show', $campaign['id']) }}" title="{{ __('Открыть') }}"><i class="ti ti-chevron-right"></i></a>
                    </td>
                </tr>
            @empty
                <tr><td colspan="7">@include('partials.empty-state', ['icon' => 'send', 'title' => __('Кампаний нет'), 'text' => __('По выбранным фильтрам кампаний нет. Создайте кампанию или сбросьте фильтр.')])</td></tr>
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
<div class="modal modal-blur fade" id="newCampaign" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable" role="document">
        <form class="modal-content" method="post" action="{{ route('marketing.campaigns.store') }}" data-submit-guard>
            @csrf
            <div class="modal-header"><h5 class="modal-title">{{ __('Новая кампания') }}</h5></div>
            <div class="modal-body">
                <div class="crm-form__section">
                    <h3>{{ __('Кампания') }}</h3>
                    <div class="crm-form__desc">{{ __('Название и тема письма видны в реестре и карточке кампании') }}</div>
                    <div class="crm-form__row">
                        <div class="crm-form__field">
                            <label class="form-label" for="campaign-name">{{ __('Название') }}<span class="req">*</span></label>
                            <input type="text" id="campaign-name" name="name" class="form-control" maxlength="120" value="{{ old('name') }}" required>
                        </div>
                        <div class="crm-form__field">
                            <label class="form-label" for="campaign-subject">{{ __('Тема письма') }}</label>
                            <input type="text" id="campaign-subject" name="subject" class="form-control" maxlength="255" value="{{ old('subject') }}">
                        </div>
                    </div>
                </div>
                <div class="crm-form__section">
                    <h3>{{ __('Планирование') }}</h3>
                    <div class="crm-form__desc">{{ __('Дата и аудитория: получатели подготавливаются без отправки писем') }}</div>
                    <div class="crm-form__row">
                        <div class="crm-form__field">
                            <label class="form-label" for="campaign-date">{{ __('Плановая дата') }}</label>
                            <input type="datetime-local" id="campaign-date" name="scheduled_at" class="form-control" value="{{ old('scheduled_at') }}">
                        </div>
                        <div class="crm-form__field">
                            <label class="form-label" for="campaign-audience">{{ __('Аудитория') }}</label>
                            <select id="campaign-audience" name="audience[]" class="form-select" multiple size="3">
                                @php($rfAudience = array_map('intval', (array) old('audience', [])))
                                @foreach ($clients as $client)
                                    <option value="{{ $client->id }}" @selected(in_array((int) $client->id, $rfAudience, true))>{{ $client->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                </div>
                <div class="crm-form__section mb-0">
                    <label class="h3" for="campaign-body">{{ __('Текст') }}</label>
                    <div class="crm-form__desc">{{ __('Содержимое кампании: сохраняется в карточке, но не отправляется') }}</div>
                    <div class="crm-form__field mb-0">
                        <textarea data-crm-rich id="campaign-body" name="body" class="form-control" rows="4" maxlength="10000" placeholder="{{ __('Текст письма…') }}">{{ old('body') }}</textarea>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-ghost-secondary" data-bs-dismiss="modal">{{ __('Отмена') }}</button>
                <button type="submit" class="btn btn-primary">{{ __('Создать кампанию') }}</button>
            </div>
        </form>
    </div>
</div>
@endif
@endsection
