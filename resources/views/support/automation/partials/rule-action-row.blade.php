{{-- Один шаг правила автоматизации. Используется и для существующих действий, и как <template>. --}}
@php
    $rfRowType = is_array($row) ? (string) ($row['type'] ?? '') : '';
    $rfRawValue = is_array($row) ? ($row['value'] ?? null) : null;
    $rfSingleValue = is_scalar($rfRawValue) ? (string) $rfRawValue : '';
    $rfListValue = is_array($rfRawValue)
        ? array_values(array_filter($rfRawValue, static fn ($item): bool => is_scalar($item)))
        : [];
    $rfNotifyValue = array_map('intval', $rfListValue);
    $rfTask = is_array($rfRawValue) ? $rfRawValue : [];
    $rfTaskEmployees = is_array($rfTask['employee_ids'] ?? null)
        ? array_map('intval', $rfTask['employee_ids'])
        : [];
    $rfEmployeeLabel = static fn ($employee): string => trim(($employee->last_name ?? '').' '.($employee->first_name ?? ''))
        ?: (string) ($employee->email ?? ('#'.$employee->id));
@endphp

<div class="crm-form__row crm-form__row--2 align-items-end mb-2" data-rule-action-row>
    <label class="crm-form__field mb-0">
        <span class="form-label">{{ __('Действие') }}</span>
        <select class="form-select" data-rule-action-type>
            <option value="">{{ __('— выберите —') }}</option>
            @foreach ($actions as $actionOption)
                <option value="{{ $actionOption->value }}" @selected($rfRowType === $actionOption->value)>{{ $actionLabels[$actionOption->value] ?? $actionOption->value }}</option>
            @endforeach
        </select>
    </label>

    <label class="crm-form__field mb-0" data-rule-value="set_priority" @if ($rfRowType !== 'set_priority') hidden @endif>
        <span class="form-label">{{ __('Новый приоритет') }}</span>
        <select class="form-select" data-rule-single-value>
            @foreach ($priorities as $priority)
                <option value="{{ $priority->value }}" @selected($rfRowType === 'set_priority' && $rfSingleValue === $priority->value)>{{ $priorityLabels[$priority->value] ?? $priority->value }}</option>
            @endforeach
        </select>
    </label>

    <label class="crm-form__field mb-0" data-rule-value="set_status" @if ($rfRowType !== 'set_status') hidden @endif>
        <span class="form-label">{{ __('Новый статус') }}</span>
        <select class="form-select" data-rule-single-value>
            @foreach ($statuses as $status)
                <option value="{{ $status->value }}" @selected($rfRowType === 'set_status' && $rfSingleValue === $status->value)>{{ $statusLabels[$status->value] ?? $status->value }}</option>
            @endforeach
        </select>
    </label>

    <label class="crm-form__field mb-0" data-rule-value="assign_to" @if ($rfRowType !== 'assign_to') hidden @endif>
        <span class="form-label">{{ __('Ответственный') }}</span>
        <select class="form-select" data-rule-single-value>
            <option value="">{{ __('Не назначен') }}</option>
            @foreach ($employees as $employee)
                <option value="{{ $employee->id }}" @selected($rfRowType === 'assign_to' && $rfSingleValue === (string) $employee->id)>{{ $rfEmployeeLabel($employee) }}</option>
            @endforeach
        </select>
    </label>

    <label class="crm-form__field mb-0" data-rule-value="notify" @if ($rfRowType !== 'notify') hidden @endif>
        <span class="form-label">{{ __('Кому уведомить') }}</span>
        <select class="form-select" multiple size="3" data-rule-notify-value>
            @foreach ($employees as $employee)
                <option value="{{ $employee->id }}" @selected($rfRowType === 'notify' && in_array((int) $employee->id, $rfNotifyValue, true))>{{ $rfEmployeeLabel($employee) }}</option>
            @endforeach
        </select>
    </label>

    <label class="crm-form__field mb-0" data-rule-value="create_task" @if ($rfRowType !== 'create_task') hidden @endif>
        <span class="form-label">{{ __('Название задачи') }}<span class="req">*</span></span>
        <input type="text" class="form-control" maxlength="120" data-rule-task-title value="{{ $rfRowType === 'create_task' ? (string) ($rfTask['title'] ?? '') : '' }}">
    </label>

    <label class="crm-form__field mb-0" data-rule-value="create_task" @if ($rfRowType !== 'create_task') hidden @endif>
        <span class="form-label">{{ __('Приоритет задачи') }}</span>
        <select class="form-select" data-rule-task-priority>
            <option value="">{{ __('Обычный') }}</option>
            @foreach ($taskPriorities as $taskPriority)
                <option value="{{ $taskPriority->value }}" @selected($rfRowType === 'create_task' && (string) ($rfTask['priority'] ?? '') === $taskPriority->value)>{{ $taskPriorityLabels[$taskPriority->value] ?? $taskPriority->value }}</option>
            @endforeach
        </select>
    </label>

    <label class="crm-form__field mb-0" data-rule-value="create_task" @if ($rfRowType !== 'create_task') hidden @endif>
        <span class="form-label">{{ __('Исполнители') }}</span>
        <select class="form-select" multiple size="3" data-rule-task-employees>
            @foreach ($employees as $employee)
                <option value="{{ $employee->id }}" @selected($rfRowType === 'create_task' && in_array((int) $employee->id, $rfTaskEmployees, true))>{{ $rfEmployeeLabel($employee) }}</option>
            @endforeach
        </select>
    </label>

    <div class="crm-form__field mb-0">
        <button type="button" class="btn btn-sm btn-ghost-secondary" data-rule-remove-action title="{{ __('Удалить действие') }}"><i class="ti ti-x"></i></button>
    </div>
</div>
