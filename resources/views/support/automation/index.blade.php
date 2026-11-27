@extends('layouts.tabler')
@section('workspace_layout', 'record')
@section('title', __('Автоматизации поддержки'))

@section('content')
<div class="page-header d-print-none">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Поддержка') }}</div>
            <h1 class="page-title mt-1">{{ __('Правила автоматизации') }}</h1>
            <div class="text-muted">{{ __('Только внутренние действия: статус, приоритет, назначение, уведомление и задача. Внешняя доставка не выполняется.') }}</div>
        </div>
        <div class="col-auto"><a class="btn btn-ghost-secondary" href="{{ route('support.tickets.index') }}">{{ __('К тикетам') }}</a></div>
    </div>
</div>

@if ($canManage)
<div class="card mb-3">
    <div class="card-header"><div class="card-title">{{ __('Новое правило') }}</div></div>
    <div class="card-body">
        <form method="post" action="{{ route('support.automation.store') }}">@csrf
            <div class="row g-3">
                <div class="col-md-4">
                    <label class="form-label">{{ __('Название') }}<span class="req">*</span></label>
                    <input name="name" class="form-control" maxlength="120" value="{{ old('name') }}" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label">{{ __('Триггер') }}<span class="req">*</span></label>
                    <select name="trigger" class="form-select" required>
                        @foreach ($triggers as $trigger)
                            <option value="{{ $trigger->value }}" @selected(old('trigger') === $trigger->value)>{{ $trigger->value }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">{{ __('Порядок') }}</label>
                    <input name="sort_order" type="number" min="0" max="10000" class="form-control" value="{{ old('sort_order', 0) }}">
                </div>
                <div class="col-md-3">
                    <label class="form-check mt-4"><input class="form-check-input" type="checkbox" name="is_active" value="1" checked> {{ __('Активно') }}</label>
                </div>
                <div class="col-md-6">
                    <label class="form-label">{{ __('Условия (JSON)') }}</label>
                    <textarea name="conditions" class="form-control" rows="3" placeholder='{"priority":"high"}'>{{ old('conditions', '{}') }}</textarea>
                    <div class="form-text">{{ __('Ключи: priority, status, channel, client_id') }}</div>
                </div>
                <div class="col-md-6">
                    <label class="form-label">{{ __('Действия (JSON)') }}<span class="req">*</span></label>
                    <textarea name="actions" class="form-control" rows="3" placeholder='[{"type":"notify","value":[]}]' required>{{ old('actions', '[]') }}</textarea>
                    <div class="form-text">{{ __('Типы:') }} @foreach ($actions as $action){{ $action->value }}@if (! $loop->last), @endif@endforeach</div>
                </div>
            </div>
            <div class="mt-3"><button class="btn btn-primary">{{ __('Создать правило') }}</button></div>
        </form>
    </div>
</div>
@endif

<div class="card">
    <div class="card-header"><div class="card-title">{{ __('Правила') }}</div></div>
    <div class="table-responsive">
        <table class="table table-vcenter card-table">
            <thead><tr><th>{{ __('Название') }}</th><th>{{ __('Триггер') }}</th><th>{{ __('Условия') }}</th><th>{{ __('Действия') }}</th><th>{{ __('Статус') }}</th><th></th></tr></thead>
            <tbody>
            @forelse ($report['items'] as $rule)
                <tr>
                    <td>{{ $rule['name'] }}</td>
                    <td>{{ $rule['trigger'] }}</td>
                    <td><code>{{ json_encode($rule['conditions'], JSON_UNESCAPED_UNICODE) }}</code></td>
                    <td><code>{{ json_encode($rule['actions'], JSON_UNESCAPED_UNICODE) }}</code></td>
                    <td>{{ $rule['is_active'] ? __('Активно') : __('Выключено') }}</td>
                    <td>
                        @if ($canManage)
                            <form method="post" action="{{ route('support.automation.toggle', $rule['id']) }}" class="d-inline">@csrf
                                <button class="btn btn-sm btn-ghost-secondary">{{ $rule['is_active'] ? __('Выключить') : __('Включить') }}</button>
                            </form>
                            <form method="post" action="{{ route('support.automation.update', $rule['id']) }}" class="mt-2">@csrf @method('PATCH')
                                <input type="hidden" name="trigger" value="{{ $rule['trigger'] }}">
                                <input type="hidden" name="conditions" value="{{ json_encode($rule['conditions'], JSON_UNESCAPED_UNICODE) }}">
                                <input type="hidden" name="actions" value="{{ json_encode($rule['actions'], JSON_UNESCAPED_UNICODE) }}">
                                <input type="hidden" name="sort_order" value="{{ (int) $rule['sort_order'] }}">
                                <div class="input-group input-group-sm">
                                    <input name="name" class="form-control" maxlength="120" value="{{ $rule['name'] }}">
                                    <button class="btn btn-sm btn-primary">{{ __('Сохранить') }}</button>
                                </div>
                            </form>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-secondary">{{ __('Правил нет') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="card-footer">{{ __('Страница') }} {{ (int) $report['meta']['current_page'] }} / {{ (int) $report['meta']['last_page'] }}</div>
</div>
@endsection
