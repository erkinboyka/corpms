{{-- Повторение задачи. Ожидает: $task, $recurrence, $canMutate, $frequencies. --}}
@php
    $canMutate = $canMutate ?? false;
    $frequencies = $frequencies ?? \App\Shared\Enums\TaskRecurrenceFrequency::cases();
    $frequencyOptions = [];
    foreach ($frequencies as $frequencyOption) {
        if ($frequencyOption instanceof \App\Shared\Enums\TaskRecurrenceFrequency) {
            $frequencyOptions[] = ['value' => $frequencyOption->value, 'label' => $frequencyOption->label()];
        } else {
            $frequencyOptions[] = ['value' => (string) $frequencyOption, 'label' => (string) $frequencyOption];
        }
    }
    $currentFrequency = $recurrence?->frequency?->value ?? 'weekly';
@endphp
<div class="card mb-3" id="task-recurrence">
    <div class="card-header">
        <h2 class="card-title bm-section-title"><i class="ti ti-repeat me-1"></i>{{ __('Повторение') }}</h2>
        @if ($recurrence !== null)<span class="crm-chip crm-chip--cyan ms-auto">{{ $recurrence->frequency->label() }}</span>@endif
    </div>
    <div class="card-body py-2">
        @if ($recurrence !== null)
            <div class="crm-form__section mb-3">
                <h3>{{ __('Текущее правило') }}</h3>
                <div class="text-secondary">
                    {{ $recurrence->frequency->label() }} ·
                    {{ __('интервал') }} {{ $recurrence->interval }} ·
                    {{ __('следующий запуск') }} <strong>{{ $recurrence->next_due_at?->format('d.m.Y H:i') ?? '—' }}</strong> ·
                    {{ __('окончание') }} {{ $recurrence->end_at?->format('d.m.Y H:i') ?? '—' }}
                </div>
                @if ($canMutate)
                    <form method="post" action="{{ route('tasks.recurrence.destroy', $task) }}" class="mt-3" data-confirm="{{ __('Отключить повторение') }}?" data-confirm-danger="1">
                        @csrf @method('DELETE')
                        <button class="btn btn-ghost-danger"><i class="ti ti-bell-off me-1"></i>{{ __('Отключить повторение') }}</button>
                    </form>
                @endif
            </div>
        @else
            <div class="text-secondary mb-3">{{ __('Повторение не настроено') }}</div>
        @endif

        @if ($canMutate)
            <div class="crm-form__section mb-0">
                <h3>{{ $recurrence === null ? __('Настроить повторение') : __('Изменить правило') }}</h3>
                <div class="crm-form__desc">{{ __('Новая задача создаётся автоматически в указанное время') }}</div>
                <form method="post" action="{{ route('tasks.recurrence.store', $task) }}" class="crm-form__row mb-0">
                    @csrf
                    <div class="crm-form__field">
                        <label class="form-label" for="rc-frequency">{{ __('Периодичность') }}<span class="req">*</span></label>
                        <select id="rc-frequency" name="frequency" class="form-select" required>
                            @foreach ($frequencyOptions as $option)
                                <option value="{{ $option['value'] }}" @selected(old('frequency', $currentFrequency) === $option['value'])>{{ $option['label'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="crm-form__field">
                        <label class="form-label" for="rc-interval">{{ __('Интервал') }}</label>
                        <input type="number" id="rc-interval" name="interval" class="form-control" min="1" max="12" value="{{ old('interval', $recurrence?->interval ?? 1) }}">
                    </div>
                    <div class="crm-form__field">
                        <label class="form-label" for="rc-next">{{ __('Следующий запуск') }}<span class="req">*</span></label>
                        <input type="datetime-local" id="rc-next" name="next_due_at" class="form-control" value="{{ old('next_due_at', $recurrence?->next_due_at?->format('Y-m-d\TH:i') ?? '') }}" required>
                    </div>
                    <div class="crm-form__field">
                        <label class="form-label" for="rc-end">{{ __('Окончание') }}</label>
                        <input type="datetime-local" id="rc-end" name="end_at" class="form-control" value="{{ old('end_at', $recurrence?->end_at?->format('Y-m-d\TH:i') ?? '') }}">
                    </div>
                    <div class="crm-form__field d-flex align-items-end">
                        <button class="btn btn-outline-primary w-100 justify-content-center"><i class="ti ti-device-floppy me-1"></i>{{ __('Сохранить') }}</button>
                    </div>
                </form>
            </div>
        @endif
    </div>
</div>
