{{-- Форма правила автоматизации: используется в модалках создания и редактирования.
     Пользователь видит обычные списки и поля, а в hidden-поля перед отправкой
     сериализуются компактные JSON-структуры, ожидаемые AutomationRuleService. --}}
@php
    $rfId = $rule['id'] ?? 'new';
    $rfName = old('name', $rule['name'] ?? '');
    $rfTrigger = old('trigger', $rule['trigger'] ?? ($triggers[0]?->value ?? ''));
    $rfSortOrder = old('sort_order', $rule['sort_order'] ?? 0);
    $rfActive = $rule === null ? old('is_active') !== null : (bool) old('is_active', $rule['is_active']);

    $rfDecode = static function (mixed $value): array {
        if (is_array($value)) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    };

    $rfConditions = $rfDecode(old('conditions', $rule['conditions'] ?? []));
    $rfActions = array_values($rfDecode(old('actions', $rule['actions'] ?? [])));
    $rfActionRows = max(count($rfActions) + 1, 3);

    $rfStatusLabels = [
        'new' => __('Новый'),
        'open' => __('Открыт'),
        'pending' => __('Ожидание'),
        'resolved' => __('Решён'),
        'closed' => __('Закрыт'),
    ];
    $rfPriorityLabels = [
        'low' => __('Низкий'),
        'medium' => __('Средний'),
        'high' => __('Высокий'),
        'urgent' => __('Срочный'),
    ];
    $rfChannelLabels = [
        'website' => __('Сайт'),
        'telegram' => __('Telegram'),
        'whatsapp' => __('WhatsApp'),
        'instagram' => __('Instagram'),
        'greenapi' => __('Green API'),
    ];
    $rfTaskPriorityLabels = [
        'low' => __('Низкий'),
        'medium' => __('Обычный'),
        'high' => __('Высокий'),
        'critical' => __('Критичный'),
    ];
@endphp

<div class="crm-form__section">
    <h3>{{ __('Правило') }}</h3>
    <div class="crm-form__desc">{{ __('Название, событие-триггер и порядок применения') }}</div>
    <div class="crm-form__row crm-form__row--3">
        <label class="crm-form__field" for="rule-name-{{ $rfId }}">
            <span class="form-label">{{ __('Название') }}<span class="req">*</span></span>
            <input type="text" id="rule-name-{{ $rfId }}" name="name" class="form-control" maxlength="120" value="{{ old('name', $rule['name'] ?? '') }}" required>
        </label>
        <label class="crm-form__field" for="rule-trigger-{{ $rfId }}">
            <span class="form-label">{{ __('Триггер') }}<span class="req">*</span></span>
            <select id="rule-trigger-{{ $rfId }}" name="trigger" class="form-select" required>
                @foreach ($triggers as $trigger)
                    <option value="{{ $trigger->value }}" @selected($rfTrigger === $trigger->value)>{{ $triggerLabels[$trigger->value] ?? $trigger->value }}</option>
                @endforeach
            </select>
        </label>
        <label class="crm-form__field" for="rule-sort-{{ $rfId }}">
            <span class="form-label">{{ __('Порядок') }}</span>
            <input type="number" id="rule-sort-{{ $rfId }}" name="sort_order" class="form-control" min="0" max="10000" value="{{ $rfSortOrder }}">
        </label>
    </div>
    <label class="form-check mb-0" for="rule-active-{{ $rfId }}">
        <input class="form-check-input" type="checkbox" id="rule-active-{{ $rfId }}" name="is_active" value="1" @checked($rfActive)>
        <span class="form-check-label">{{ __('Правило активно') }}</span>
    </label>
</div>

<div class="crm-form__section" data-rule-form>
    <input type="hidden" name="conditions" data-rule-json-conditions value="{{ json_encode($rfConditions, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) }}">
    <input type="hidden" name="actions" data-rule-json-actions value="{{ json_encode($rfActions, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) }}">

    <h3>{{ __('Условия') }}</h3>
    <div class="crm-form__desc">{{ __('Выберите значения, при которых сработает правило. Пустые поля не учитываются.') }}</div>
    <div class="crm-form__row">
        <label class="crm-form__field mb-0">
            <span class="form-label">{{ __('Приоритет тикета') }}</span>
            <select class="form-select" data-rule-condition="priority">
                <option value="">{{ __('Любой') }}</option>
                @foreach ($priorities as $priority)
                    <option value="{{ $priority->value }}" @selected((string) ($rfConditions['priority'] ?? '') === $priority->value)>{{ $rfPriorityLabels[$priority->value] ?? $priority->value }}</option>
                @endforeach
            </select>
        </label>
        <label class="crm-form__field mb-0">
            <span class="form-label">{{ __('Статус тикета') }}</span>
            <select class="form-select" data-rule-condition="status">
                <option value="">{{ __('Любой') }}</option>
                @foreach ($statuses as $status)
                    <option value="{{ $status->value }}" @selected((string) ($rfConditions['status'] ?? '') === $status->value)>{{ $rfStatusLabels[$status->value] ?? $status->value }}</option>
                @endforeach
            </select>
        </label>
        <label class="crm-form__field mb-0">
            <span class="form-label">{{ __('Канал') }}</span>
            <select class="form-select" data-rule-condition="channel">
                <option value="">{{ __('Любой') }}</option>
                @foreach ($channels as $channel)
                    <option value="{{ $channel->value }}" @selected((string) ($rfConditions['channel'] ?? '') === $channel->value)>{{ $rfChannelLabels[$channel->value] ?? $channel->value }}</option>
                @endforeach
            </select>
        </label>
        <label class="crm-form__field mb-0">
            <span class="form-label">{{ __('Клиент') }}</span>
            <select class="form-select" data-rule-condition="client_id">
                <option value="">{{ __('Любой') }}</option>
                @foreach ($clients as $client)
                    <option value="{{ $client->id }}" @selected((string) ($rfConditions['client_id'] ?? '') === (string) $client->id)>{{ $client->name }}</option>
                @endforeach
            </select>
        </label>
    </div>
</div>

<div class="crm-form__section mb-0" data-rule-form>
    <h3>{{ __('Действия') }}<span class="req">*</span></h3>
    <div class="crm-form__desc">{{ __('Добавьте один или несколько шагов. Пустые строки игнорируются.') }}</div>
    <div data-rule-actions>
        @for ($rfRow = 0; $rfRow < $rfActionRows; $rfRow++)
            @include('support.automation.partials.rule-action-row', [
                'row' => $rfActions[$rfRow] ?? [],
                'actionLabels' => $actionLabels,
                'statusLabels' => $rfStatusLabels,
                'priorityLabels' => $rfPriorityLabels,
                'taskPriorityLabels' => $rfTaskPriorityLabels,
            ])
        @endfor
    </div>
    <button type="button" class="btn btn-sm btn-ghost-secondary mt-2" data-rule-add-action>
        <i class="ti ti-plus me-1"></i>{{ __('Добавить действие') }}
    </button>
    <template data-rule-action-template>
        @include('support.automation.partials.rule-action-row', [
            'row' => [],
            'actionLabels' => $actionLabels,
            'statusLabels' => $rfStatusLabels,
            'priorityLabels' => $rfPriorityLabels,
            'taskPriorityLabels' => $rfTaskPriorityLabels,
        ])
    </template>
</div>
