@extends('layouts.tabler')
@section('workspace_layout', 'record')
@section('title', __('Кампания') . ' ' . $campaign->number)

@section('content')
<div class="page-header d-print-none">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Маркетинг') }}</div>
            <h1 class="page-title mt-1">{{ $campaign->name }}</h1>
            <div class="text-muted">{{ $campaign->number }} · <span class="crm-chip">{{ __($campaign->status->value) }}</span></div>
        </div>
        <div class="col-auto"><a class="btn btn-ghost-secondary" href="{{ route('marketing.campaigns.index') }}">{{ __('К списку') }}</a></div>
    </div>
</div>

<div class="alert alert-info">{{ __('Подготовка кампании не отправляет письма. Доставка должна выполняться внешней системой либо отдельно реализованным адаптером.') }}</div>

@if ($canManage)
<div class="mb-3">
    @if ($campaign->status->isEditable())
        <form method="post" action="{{ route('marketing.campaigns.prepare', $campaign) }}" class="d-inline" data-confirm="{{ __('Подготовить кампанию без отправки?') }}">@csrf
            <button class="btn btn-primary">{{ __('Подготовить') }}</button></form>
    @endif
    <form method="post" action="{{ route('marketing.campaigns.cancel', $campaign) }}" class="d-inline">@csrf
        <button class="btn btn-ghost-secondary">{{ __('Отменить') }}</button></form>
</div>
@endif

<div class="card mb-3">
    <div class="card-header"><div class="card-title">{{ __('Содержимое') }}</div></div>
    <div class="card-body">
        <div class="row g-3">
            <div class="col-md-4"><div class="crm-metric__label">{{ __('Тема') }}</div><div>{{ $campaign->subject ?: '—' }}</div></div>
            <div class="col-md-4"><div class="crm-metric__label">{{ __('Плановая дата') }}</div><div>{{ $campaign->scheduled_at?->format('d.m.Y H:i') ?? '—' }}</div></div>
            <div class="col-md-4"><div class="crm-metric__label">{{ __('Статус') }}</div><div>{{ __($campaign->status->value) }}</div></div>
            <div class="col-12"><div class="crm-metric__label">{{ __('Текст') }}</div><div>{{ $campaign->body ?: '—' }}</div></div>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header"><div class="card-title">{{ __('Аудитория') }}</div></div>
    <div class="table-responsive">
        <table class="table table-sm table-vcenter card-table">
            <thead><tr><th>{{ __('Клиент') }}</th><th>{{ __('Email') }}</th><th>{{ __('Статус') }}</th></tr></thead>
            <tbody>
            @forelse ($recipients as $recipient)
                <tr><td>{{ $recipient['client'] ?? '—' }}</td><td>{{ $recipient['email'] }}</td><td>{{ __($recipient['status']) }}</td></tr>
            @empty
                <tr><td colspan="3" class="text-secondary">{{ __('Получателей нет') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
