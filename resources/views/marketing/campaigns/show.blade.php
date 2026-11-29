@extends('layouts.tabler')
@section('workspace_layout', 'record')
@section('title', __('Кампания') . ' ' . $campaign->number)

@php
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
    $recipientLabels = [
        'planned' => __('В аудитории'),
        'excluded' => __('Исключён'),
        'invalid' => __('Некорректный email'),
    ];
    $recipientChips = [
        'planned' => 'crm-chip--cyan',
        'excluded' => 'crm-chip--grey',
        'invalid' => 'crm-chip--red',
    ];
    $plannedCount = collect($recipients)->filter(static fn (array $recipient): bool => $recipient['status'] === 'planned')->count();
    $invalidCount = collect($recipients)->filter(static fn (array $recipient): bool => $recipient['status'] === 'invalid')->count();
@endphp

@section('content')
<div class="page-header d-print-none mb-3">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Маркетинг · Кампания') }}</div>
            <h1 class="page-title mt-1">{{ $campaign->name }}</h1>
            <div class="text-secondary mt-1 d-flex align-items-center gap-2 flex-wrap">
                <span class="crm-chip crm-chip--grey">{{ $campaign->number }}</span>
                <span class="crm-chip {{ $statusChips[$campaign->status->value] ?? 'crm-chip--grey' }}">{{ $statusLabels[$campaign->status->value] ?? $campaign->status->value }}</span>
                @if ($campaign->scheduled_at)<span><i class="ti ti-calendar-event me-1"></i>{{ $campaign->scheduled_at->format('d.m.Y H:i') }}</span>@endif
            </div>
        </div>
        <div class="col-auto d-print-none">
            <a class="btn btn-ghost-secondary me-1" href="{{ route('marketing.campaigns.index') }}"><i class="ti ti-arrow-left me-1"></i>{{ __('К списку') }}</a>
            @if ($canManage)
                @if ($campaign->status->isEditable())
                    <form method="post" action="{{ route('marketing.campaigns.prepare', $campaign) }}" class="d-inline" data-submit-guard data-confirm="{{ __('Подготовить кампанию без отправки?') }}">
                        @csrf
                        <button class="btn btn-primary"><i class="ti ti-send me-1"></i>{{ __('Подготовить') }}</button>
                    </form>
                @endif
                <form method="post" action="{{ route('marketing.campaigns.cancel', $campaign) }}" class="d-inline ms-1" data-submit-guard data-confirm="{{ __('Отменить кампанию?') }}" data-confirm-danger="1">
                    @csrf
                    <button class="btn btn-ghost-secondary"><i class="ti ti-x me-1"></i>{{ __('Отменить') }}</button>
                </form>
            @endif
        </div>
    </div>
</div>

<div class="alert alert-info d-flex align-items-center gap-2">
    <i class="ti ti-info-circle"></i>
    <span>{{ __('Подготовка кампании не отправляет письма. Доставка должна выполняться внешней системой либо отдельно реализованным адаптером.') }}</span>
</div>

<div class="crm-metrics mb-3">
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-circle-dot me-1"></i>{{ __('Статус') }}</div>
        <div class="crm-metric__value"><span class="crm-chip {{ $statusChips[$campaign->status->value] ?? 'crm-chip--grey' }}">{{ $statusLabels[$campaign->status->value] ?? $campaign->status->value }}</span></div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-users me-1"></i>{{ __('Получатели') }}</div>
        <div class="crm-metric__value">{{ $plannedCount }}</div>
        <div class="crm-metric__hint">{{ __('в аудитории') }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-alert-circle me-1"></i>{{ __('Некорректные email') }}</div>
        <div class="crm-metric__value {{ $invalidCount > 0 ? 'text-danger' : '' }}">{{ $invalidCount }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-calendar-event me-1"></i>{{ __('Плановая дата') }}</div>
        <div class="crm-metric__value">{{ $campaign->scheduled_at?->format('d.m.Y H:i') ?? '—' }}</div>
    </div>
</div>

<div class="card mb-3">
    <div class="card-header">
        <div class="card-title">{{ __('Содержимое') }}</div>
        <div class="card-actions text-secondary"><i class="ti ti-file-text me-1"></i>{{ $campaign->number }}</div>
    </div>
    <div class="card-body">
        <div class="crm-form__section mb-0">
            <h3>{{ __('Письмо') }}</h3>
            <div class="crm-form__desc">{{ __('Тема и текст сохраняются в карточке и не отправляются') }}</div>
            <div class="crm-form__row">
                <div class="crm-form__field">
                    <div class="crm-metric__label">{{ __('Тема') }}</div>
                    <div>{{ $campaign->subject ?: '—' }}</div>
                </div>
                <div class="crm-form__field">
                    <div class="crm-metric__label">{{ __('Статус') }}</div>
                    <div>{{ $statusLabels[$campaign->status->value] ?? $campaign->status->value }}</div>
                </div>
            </div>
            <div class="crm-form__field mb-0">
                <div class="crm-metric__label">{{ __('Текст') }}</div>
                <div>@if (filled($campaign->body))@include('partials.rich-text', ['value' => $campaign->body])@else—@endif</div>
            </div>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <div class="card-title">{{ __('Аудитория') }}</div>
        <div class="card-actions text-secondary">{{ count($recipients) }}</div>
    </div>
    <div class="table-responsive">
        <table class="table table-hover table-vcenter card-table">
            <thead>
                <tr>
                    <th scope="col">{{ __('Клиент') }}</th>
                    <th scope="col">{{ __('Email') }}</th>
                    <th scope="col">{{ __('Статус') }}</th>
                </tr>
            </thead>
            <tbody>
            @forelse ($recipients as $recipient)
                <tr>
                    <td><span class="crm-table__main">{{ $recipient['client'] ?? '—' }}</span></td>
                    <td class="text-secondary">{{ $recipient['email'] }}</td>
                    <td><span class="crm-chip {{ $recipientChips[$recipient['status']] ?? 'crm-chip--grey' }}">{{ $recipientLabels[$recipient['status']] ?? $recipient['status'] }}</span></td>
                </tr>
            @empty
                <tr><td colspan="3">@include('partials.empty-state', ['icon' => 'users', 'title' => __('Получателей нет'), 'text' => __('Добавьте аудиторию при создании кампании.')])</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
