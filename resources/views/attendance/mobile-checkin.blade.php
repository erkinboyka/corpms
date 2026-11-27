@extends('layouts.tabler')
@section('workspace_layout', 'stream')

@section('title', __('Мобильная отметка'))

@php
    $config = [
        'endpoint' => $endpoint,
        'syncTag' => $syncTag,
        'geofenceEnabled' => $geofenceEnabled,
        'maxOfflineAgeHours' => $maxOfflineAgeHours,
    ];
@endphp

@section('content')
<div class="page-header d-print-none mb-3">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Посещаемость') }}</div>
            <h1 class="page-title mt-1">{{ __('Мобильная отметка') }}</h1>
            <div class="text-secondary mt-1">{{ __('Отметка сохраняется локально и отправляется при появлении сети. Bumi напоминает: проверьте направление и время.') }}</div>
        </div>
        <div class="col-auto">
            <span class="crm-chip" data-connection>{{ __('Подключение проверяется…') }}</span>
        </div>
    </div>
</div>

<div class="card" data-mobile-checkin data-config="{{ json_encode($config, JSON_UNESCAPED_SLASHES | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG) }}">
    <div class="card-header">
        <h2 class="card-title bm-section-title">{{ __('Новая отметка') }}</h2>
        <span class="crm-chip ms-auto">{{ __('только для себя') }}</span>
    </div>
    <div class="card-body">
        <form data-checkin-form novalidate>
            <div class="mb-3">
                <label class="form-label">{{ __('Направление') }}</label>
                <div class="btn-group w-100" role="group" aria-label="{{ __('Направление') }}">
                    <input type="radio" class="btn-check" name="direction" id="directionIn" value="in" checked>
                    <label class="btn btn-outline-primary" for="directionIn">{{ __('Приход') }}</label>
                    <input type="radio" class="btn-check" name="direction" id="directionOut" value="out">
                    <label class="btn btn-outline-primary" for="directionOut">{{ __('Выход') }}</label>
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label" for="checkinTime">{{ __('Время события') }}</label>
                <input class="form-control" id="checkinTime" type="datetime-local" data-event-time>
                <div class="form-text">{{ __('Можно отметить офлайн: допустимое окно — :hours ч.', ['hours' => $maxOfflineAgeHours]) }}</div>
            </div>
            @if ($geofenceEnabled)
                <div class="alert alert-info" data-geo-hint>{{ __('Геолокация запрашивается только для проверки зоны и только на этой странице.') }}</div>
            @endif
            <button type="submit" class="btn btn-primary">{{ __('Сохранить отметку') }}</button>
            <span class="text-secondary ms-2" data-status role="status" aria-live="polite"></span>
        </form>
    </div>
</div>

<div class="card mt-3">
    <div class="card-header">
        <h2 class="card-title bm-section-title">{{ __('Локальная очередь') }}</h2>
        <span class="crm-chip ms-auto" data-queue-count>0</span>
    </div>
    <div class="card-body">
        <div class="text-secondary" data-queue-empty>{{ __('Очередь пуста') }}</div>
        <ul class="list-group" data-queue-list hidden></ul>
        <button type="button" class="btn btn-outline-primary mt-3" data-flush hidden>{{ __('Отправить сейчас') }}</button>
    </div>
</div>
@endsection

@push('scripts')
<script src="{{ asset('assets/js/mobile-checkin.js?v1') }}" defer></script>
@endpush
