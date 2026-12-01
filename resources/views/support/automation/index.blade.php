@extends('layouts.tabler')
@section('workspace_layout', 'configuration')
@section('title', __('Автоматизации поддержки'))

@php
    $ruleItems = $report['items'];
    $triggerLabels = [
        'ticket_created' => __('Создание тикета'),
        'ticket_status_changed' => __('Смена статуса тикета'),
    ];
    $actionLabels = [
        'set_priority' => __('Сменить приоритет'),
        'set_status' => __('Сменить статус'),
        'assign_to' => __('Назначить ответственного'),
        'notify' => __('Уведомить'),
        'create_task' => __('Создать задачу'),
    ];
    $pageActive = collect($ruleItems)->filter(static fn (array $rule): bool => (bool) $rule['is_active'])->count();
@endphp

@section('content')
<div class="page-header d-print-none mb-3">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Поддержка') }}</div>
            <h1 class="page-title mt-1">{{ __('Правила автоматизации') }}</h1>
            <div class="text-secondary mt-1">{{ __('Только внутренние действия: статус, приоритет, назначение, уведомление и задача. Внешняя доставка не выполняется.') }}</div>
        </div>
        <div class="col-auto d-print-none">
            <a class="btn btn-ghost-secondary me-1" href="{{ route('support.tickets.index') }}"><i class="ti ti-inbox me-1"></i>{{ __('К тикетам') }}</a>
            @if ($canManage)
                <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#newRule"><i class="ti ti-plus me-1"></i>{{ __('Новое правило') }}</button>
            @endif
        </div>
    </div>
</div>

<div class="crm-metrics mb-3">
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-bolt me-1"></i>{{ __('Всего правил') }}</div>
        <div class="crm-metric__value">{{ (int) $report['meta']['total'] }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-toggle-right me-1"></i>{{ __('Активных в выборке') }}</div>
        <div class="crm-metric__value">{{ $pageActive }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-plug me-1"></i>{{ __('Триггеров') }}</div>
        <div class="crm-metric__value">{{ count($triggers) }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-list-check me-1"></i>{{ __('Типов действий') }}</div>
        <div class="crm-metric__value">{{ count($actions) }}</div>
    </div>
</div>

<form method="get" class="crm-toolbar d-print-none">
    <select name="trigger" class="form-select" aria-label="{{ __('Триггер') }}" data-auto-submit>
        <option value="">{{ __('Все триггеры') }}</option>
        @foreach ($triggers as $trigger)
            <option value="{{ $trigger->value }}" @selected(request('trigger') === $trigger->value)>{{ $triggerLabels[$trigger->value] ?? $trigger->value }}</option>
        @endforeach
    </select>
    <select name="per_page" class="form-select" aria-label="{{ __('Записей на странице') }}" data-auto-submit>
        @foreach ([10, 25, 50, 100] as $perPage)
            <option value="{{ $perPage }}" @selected((int) request('per_page', 25) === $perPage)>{{ $perPage }} {{ __('записей') }}</option>
        @endforeach
    </select>
    <div class="crm-toolbar__spacer"></div>
    <span class="crm-toolbar__count">{{ __('Показано') }} {{ count($ruleItems) }} {{ __('из') }} {{ (int) $report['meta']['total'] }}</span>
    <button class="btn btn-ghost-secondary"><i class="ti ti-search me-1"></i>{{ __('Применить') }}</button>
</form>

<div class="card">
    <div class="table-responsive">
        <table class="table table-hover table-vcenter card-table crm-thead-sticky">
            <thead>
                <tr>
                    <th scope="col">#</th>
                    <th scope="col">{{ __('Название') }}</th>
                    <th scope="col">{{ __('Триггер') }}</th>
                    <th scope="col">{{ __('Условия') }}</th>
                    <th scope="col">{{ __('Действия') }}</th>
                    <th scope="col">{{ __('Статус') }}</th>
                    <th scope="col" class="text-end">{{ __('Действия') }}</th>
                </tr>
            </thead>
            <tbody>
            @forelse ($ruleItems as $rule)
                <tr>
                    <td class="text-secondary crm-table-num">{{ (int) $rule['sort_order'] }}</td>
                    <td><span class="crm-table__main">{{ $rule['name'] }}</span></td>
                    <td><span class="crm-chip crm-chip--cyan">{{ $triggerLabels[$rule['trigger']] ?? $rule['trigger'] }}</span></td>
                    <td><code class="text-secondary">{{ json_encode($rule['conditions'], JSON_UNESCAPED_UNICODE) }}</code></td>
                    <td>
                        @foreach ($rule['actions'] as $action)
                            @php($actionValue = is_array($action) ? (string) ($action['type'] ?? '') : (string) $action)
                            <span class="crm-chip crm-chip--grey">{{ $actionLabels[$actionValue] ?? $actionValue }}</span>
                        @endforeach
                    </td>
                    <td>
                        <span class="crm-chip {{ $rule['is_active'] ? 'crm-chip--green' : 'crm-chip--grey' }}">{{ $rule['is_active'] ? __('Активно') : __('Выключено') }}</span>
                    </td>
                    <td class="text-end">
                        @if ($canManage)
                            <form method="post" action="{{ route('support.automation.toggle', $rule['id']) }}" class="d-inline">
                                @csrf
                                <button class="btn btn-sm btn-ghost-secondary" title="{{ $rule['is_active'] ? __('Выключить') : __('Включить') }}"><i class="ti ti-{{ $rule['is_active'] ? 'toggle-right' : 'toggle-left' }}"></i></button>
                            </form>
                            <button type="button" class="btn btn-sm btn-ghost-secondary crm-row-actions" data-bs-toggle="modal" data-bs-target="#editRule-{{ $rule['id'] }}" title="{{ __('Изменить') }}"><i class="ti ti-pencil"></i></button>
                        @else
                            <span class="text-secondary">—</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="7">@include('partials.empty-state', ['icon' => 'bolt', 'title' => __('Правил нет'), 'text' => __('По выбранному фильтру правил нет. Создайте правило или сбросьте фильтр.')])</td></tr>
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
<div class="modal modal-blur fade" id="newRule" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable" role="document">
        <form class="modal-content" method="post" action="{{ route('support.automation.store') }}" data-submit-guard>
            @csrf
            <div class="modal-header"><h5 class="modal-title">{{ __('Новое правило') }}</h5></div>
            <div class="modal-body">
                @include('support.automation.partials.rule-form', [
                    'rule' => null,
                    'triggers' => $triggers,
                    'actions' => $actions,
                    'triggerLabels' => $triggerLabels,
                    'actionLabels' => $actionLabels,
                ])
            </div>
            <div class="modal-footer">
                <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Отмена') }}</button>
                <button type="submit" class="btn btn-primary">{{ __('Создать правило') }}</button>
            </div>
        </form>
    </div>
</div>

@foreach ($ruleItems as $rule)
<div class="modal modal-blur fade" id="editRule-{{ $rule['id'] }}" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable" role="document">
        <form class="modal-content" method="post" action="{{ route('support.automation.update', $rule['id']) }}" data-submit-guard>
            @csrf
            @method('PATCH')
            <div class="modal-header"><h5 class="modal-title">{{ __('Правило') }} · {{ $rule['name'] }}</h5></div>
            <div class="modal-body">
                @include('support.automation.partials.rule-form', [
                    'rule' => $rule,
                    'triggers' => $triggers,
                    'actions' => $actions,
                    'triggerLabels' => $triggerLabels,
                    'actionLabels' => $actionLabels,
                ])
            </div>
            <div class="modal-footer">
                <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Отмена') }}</button>
                <button type="submit" class="btn btn-primary">{{ __('Сохранить') }}</button>
            </div>
        </form>
    </div>
</div>
@endforeach
@endif
@endsection

@push('scripts')
<script nonce="{{ $cspNonce ?? '' }}">
    /* Простая форма правил: пользователь выбирает условия и шаги, а перед
       отправкой собираются компактные JSON-поля, ожидаемые сервисом. */
    (function () {
        function checkedIds(select) {
            if (!select) { return []; }
            return Array.prototype.slice.call(select.options)
                .filter(function (option) { return option.selected; })
                .map(function (option) { return Number(option.value); })
                .filter(function (id) { return Number.isInteger(id) && id > 0; });
        }

        function refreshRow(row) {
            var typeSelect = row.querySelector('[data-rule-action-type]');
            if (!typeSelect) { return; }
            var type = typeSelect.value;
            row.querySelectorAll('[data-rule-value]').forEach(function (node) {
                node.hidden = node.getAttribute('data-rule-value') !== type;
            });
        }

        function setupForm(form) {
            var conditionsField = form.querySelector('[data-rule-json-conditions]');
            var actionsField = form.querySelector('[data-rule-json-actions]');
            var actionsHost = form.querySelector('[data-rule-actions]');
            var template = form.querySelector('[data-rule-action-template]');
            if (!conditionsField || !actionsField || !actionsHost || !template) { return; }

            function sync() {
                /* Сохраняем значения, для которых в выборке нет например
                   удалённого клиента: пустой select не должен их стирать. */
                var conditions = {};
                try { conditions = JSON.parse(conditionsField.value) || {}; } catch (e) { conditions = {}; }
                form.querySelectorAll('[data-rule-condition]').forEach(function (select) {
                    var key = select.getAttribute('data-rule-condition');
                    if (select.value === '') { delete conditions[key]; return; }
                    conditions[key] = key === 'client_id' ? Number(select.value) : select.value;
                });
                conditionsField.value = JSON.stringify(conditions);

                var actions = [];
                actionsHost.querySelectorAll('[data-rule-action-row]').forEach(function (row) {
                    var typeSelect = row.querySelector('[data-rule-action-type]');
                    var type = typeSelect ? typeSelect.value : '';
                    if (type === '') { return; }

                    var value = null;
                    if (type === 'set_priority' || type === 'set_status' || type === 'assign_to') {
                        var single = row.querySelector('[data-rule-value="' + type + '"] [data-rule-single-value]');
                        if (!single || single.value === '') { return; }
                        value = type === 'assign_to' ? Number(single.value) : single.value;
                    } else if (type === 'notify') {
                        value = checkedIds(row.querySelector('[data-rule-value="notify"] [data-rule-notify-value]'));
                        if (value.length === 0) { return; }
                    } else if (type === 'create_task') {
                        var title = row.querySelector('[data-rule-task-title]');
                        if (!title || title.value.trim() === '') { return; }
                        value = { title: title.value.trim() };
                        var priority = row.querySelector('[data-rule-task-priority]');
                        if (priority && priority.value !== '') { value.priority = priority.value; }
                        value.employee_ids = checkedIds(row.querySelector('[data-rule-task-employees]'));
                    }

                    actions.push({ type: type, value: value });
                });
                actionsField.value = JSON.stringify(actions);
            }

            actionsHost.querySelectorAll('[data-rule-action-row]').forEach(refreshRow);

            form.addEventListener('submit', sync, true);
            form.addEventListener('change', function (event) {
                if (event.target && event.target.matches('[data-rule-action-type]')) {
                    var row = event.target.closest('[data-rule-action-row]');
                    if (row) { refreshRow(row); }
                }
                sync();
            });
            form.addEventListener('input', sync);

            var addButton = form.querySelector('[data-rule-add-action]');
            if (addButton) {
                addButton.addEventListener('click', function () {
                    var row = template.content.firstElementChild.cloneNode(true);
                    actionsHost.appendChild(row);
                    refreshRow(row);
                    sync();
                });
            }

            actionsHost.addEventListener('click', function (event) {
                if (!event.target || !event.target.closest('[data-rule-remove-action]')) { return; }
                var row = event.target.closest('[data-rule-action-row]');
                if (row) { row.remove(); }
                sync();
            });
        }

        var forms = [];
        document.querySelectorAll('[data-rule-form]').forEach(function (section) {
            var form = section.closest('form');
            if (form && forms.indexOf(form) === -1) { forms.push(form); }
        });
        forms.forEach(setupForm);
    })();
</script>
@endpush
