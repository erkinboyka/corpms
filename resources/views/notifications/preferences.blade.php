@extends('layouts.tabler')
@section('workspace_layout', 'stream')

@section('title', __('Настройки уведомлений'))

@section('content')
<div class="page-header d-print-none mb-3">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Уведомления · доставка') }}</div>
            <h1 class="page-title mt-1">{{ __('Настройки уведомлений') }}</h1>
            <div class="text-secondary mt-1">
                {{ __('Выберите, какие события и каналы вам нужны. Критические сообщения (коды подписи и блокировка 2FA) доставляются всегда.') }}
            </div>
        </div>
        <div class="col-auto d-print-none">
            <a class="btn btn-outline-secondary" href="{{ route('notifications.index') }}">
                <i class="ti ti-arrow-left me-1"></i>{{ __('К уведомлениям') }}
            </a>
        </div>
    </div>
</div>

@if (session('status'))
    <div class="alert alert-success" role="status">{{ session('status') }}</div>
@endif
@if ($errors->any())
    <div class="alert alert-danger" role="alert">
        <ul class="mb-0">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif

<form method="post" action="{{ route('notifications.preferences.update') }}" class="card crm-panel">
    @csrf
    @method('PUT')

    <div class="card-header">
        <h2 class="card-title">{{ __('Типы событий') }}</h2>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle">
            <thead>
                <tr>
                    <th>{{ __('Событие') }}</th>
                    @foreach ($channels as $channel => $channelLabel)
                        <th class="text-center">{{ $channelLabel }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($types as $type => $meta)
                    <tr>
                        <td>
                            <div>{{ $meta['label'] }}</div>
                            @if ($meta['critical'])
                                <span class="crm-chip crm-chip--red">{{ __('всегда') }}</span>
                            @endif
                        </td>
                        @foreach ($channels as $channel => $channelLabel)
                            @php $row = $rows[$channel][$type]; @endphp
                            <td class="text-center">
                                @if ($meta['critical'])
                                    <span class="text-secondary">{{ __('без настройки') }}</span>
                                @else
                                    <label class="crm-check d-inline-flex align-items-center gap-1">
                                        <input type="hidden" name="preferences[{{ $channel }}][{{ $type }}][enabled]" value="0">
                                        <input type="checkbox" name="preferences[{{ $channel }}][{{ $type }}][enabled]" value="1"
                                               @checked(old('preferences.'.$channel.'.'.$type.'.enabled', $row['enabled']))>
                                        <span class="visually-hidden">{{ $channelLabel }}</span>
                                    </label>
                                @endif
                            </td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <div class="card-header border-top">
        <h2 class="card-title">{{ __('Режим доставки по умолчанию') }}</h2>
    </div>
    <div class="card-body">
        <p class="text-secondary">
            {{ __('Эти правила применяются ко всем событиям, для которых не задано своё исключение.') }}
        </p>
        <div class="row g-3">
            @foreach ($channels as $channel => $channelLabel)
                @php
                    $default = $defaults[$channel];
                    $prefix = 'preferences.'.$channel.'.*';
                    $digestMode = old($prefix.'.digest_mode', $default?->digest_mode ?? 'instant');
                    $quietFrom = old($prefix.'.quiet_from', $default?->quiet_from ?? '');
                    $quietTo = old($prefix.'.quiet_to', $default?->quiet_to ?? '');
                    $mutedUntil = old($prefix.'.muted_until', $default?->muted_until?->format('Y-m-d\TH:i') ?? '');
                    $timezone = old($prefix.'.timezone_override', $default?->timezone_override ?? '');
                @endphp
                <div class="col-md-6">
                    <fieldset class="crm-fieldset">
                        <legend>{{ $channelLabel }}</legend>

                        <label class="form-label">{{ __('Включить канал') }}</label>
                        <label class="crm-check d-inline-flex align-items-center gap-1 mb-3">
                            <input type="hidden" name="preferences[{{ $channel }}][*][enabled]" value="0">
                            <input type="checkbox" name="preferences[{{ $channel }}][*][enabled]" value="1"
                                   @checked(old($prefix.'.enabled', $default?->enabled ?? true))>
                            <span>{{ __('да') }}</span>
                        </label>

                        <label class="form-label" for="digest-{{ $channel }}">{{ __('Доставка') }}</label>
                        <select class="form-select mb-3" id="digest-{{ $channel }}" name="preferences[{{ $channel }}][*][digest_mode]">
                            <option value="instant" @selected($digestMode === 'instant')>{{ __('Сразу') }}</option>
                            <option value="daily" @selected($digestMode === 'daily')>{{ __('Ежедневная сводка') }}</option>
                        </select>

                        <div class="row g-2">
                            <div class="col">
                                <label class="form-label" for="quiet-from-{{ $channel }}">{{ __('Тихие часы с') }}</label>
                                <input class="form-control" type="time" id="quiet-from-{{ $channel }}"
                                       name="preferences[{{ $channel }}][*][quiet_from]" value="{{ $quietFrom }}">
                            </div>
                            <div class="col">
                                <label class="form-label" for="quiet-to-{{ $channel }}">{{ __('Тихие часы до') }}</label>
                                <input class="form-control" type="time" id="quiet-to-{{ $channel }}"
                                       name="preferences[{{ $channel }}][*][quiet_to]" value="{{ $quietTo }}">
                            </div>
                        </div>
                        <div class="form-text mb-3">{{ __('Сообщения из тихого периода придут сводкой после его окончания.') }}</div>

                        <label class="form-label" for="muted-{{ $channel }}">{{ __('Заглушить до') }}</label>
                        <input class="form-control mb-3" type="datetime-local" id="muted-{{ $channel }}"
                               name="preferences[{{ $channel }}][*][muted_until]" value="{{ $mutedUntil }}">

                        <label class="form-label" for="tz-{{ $channel }}">{{ __('Часовой пояс') }}</label>
                        <select class="form-select" id="tz-{{ $channel }}" name="preferences[{{ $channel }}][*][timezone_override]">
                            <option value="">{{ __('По компании') }}</option>
                            @foreach ($timezoneOptions as $option)
                                <option value="{{ $option }}" @selected($timezone === $option)>{{ $option }}</option>
                            @endforeach
                        </select>
                    </fieldset>
                </div>
            @endforeach
        </div>
    </div>

    <div class="card-footer d-flex justify-content-end gap-2">
        <a class="btn btn-outline-secondary" href="{{ route('notifications.index') }}">{{ __('Отмена') }}</a>
        <button type="submit" class="btn btn-primary"><i class="ti ti-device-floppy me-1"></i>{{ __('Сохранить') }}</button>
    </div>
</form>
@endsection
