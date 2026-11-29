{{-- Напоминания о задаче. Ожидает: $task, $reminders, $canMutate. --}}
@php
    $canMutate = $canMutate ?? false;
    $employees = \App\Models\Employee::query()
        ->where('company_id', (int) $task->company_id)
        ->where('status', 'active')
        ->orderBy('last_name')
        ->get();
@endphp
<div class="card mb-3" id="task-reminders">
    <div class="card-header">
        <h2 class="card-title bm-section-title"><i class="ti ti-bell me-1"></i>{{ __('Напоминания') }}</h2>
        <span class="crm-chip ms-auto">{{ $reminders->count() }}</span>
    </div>
    <div class="card-body py-2">
        @if ($reminders->isNotEmpty())
            <div class="table-responsive">
                <table data-record-key="0" class="table table-sm table-vcenter mb-3">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('Кому') }}</th>
                            <th scope="col">{{ __('Когда') }}</th>
                            <th scope="col">{{ __('Правило') }}</th>
                            <th scope="col">{{ __('Статус') }}</th>
                            @if ($canMutate)<th scope="col" class="text-end">{{ __('Действия') }}</th>@endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($reminders as $reminder)
                            @php
                                $rule = __('фиксированное время');
                                if ($task->deadline !== null && $reminder->remind_at->lessThanOrEqualTo($task->deadline)) {
                                    $minutes = (int) $task->deadline->diffInMinutes($reminder->remind_at);
                                    if ($minutes > 0) {
                                        $rule = __('за :n мин до срока', ['n' => $minutes]);
                                    }
                                }
                            @endphp
                            <tr>
                                <td class="text-nowrap">{{ $reminder->employee?->last_name ?? '—' }} {{ $reminder->employee?->first_name ?? '' }}</td>
                                <td class="text-nowrap">{{ $reminder->remind_at?->format('d.m.Y H:i') ?? '—' }}</td>
                                <td class="text-secondary">{{ $rule }}</td>
                                <td>
                                    <span class="crm-chip {{ $reminder->status->value === 'sent' ? 'crm-chip--green' : ($reminder->status->value === 'cancelled' ? 'crm-chip--grey' : 'crm-chip--cyan') }}">
                                        {{ $reminder->status->label() }}
                                    </span>
                                    @if ($reminder->sent_at !== null)<span class="text-secondary small d-none d-sm-inline"> · {{ $reminder->sent_at->format('d.m.Y H:i') }}</span>@endif
                                </td>
                                @if ($canMutate)
                                    <td class="text-end">
                                        @if ($reminder->status->value === 'pending')
                                            <form method="post" action="{{ route('tasks.reminders.destroy', $reminder) }}" data-confirm="{{ __('Отменить напоминание') }}?" data-confirm-danger="1">
                                                @csrf @method('DELETE')
                                                <button class="btn btn-sm btn-ghost-danger" title="{{ __('Отменить') }}"><i class="ti ti-bell-off"></i></button>
                                            </form>
                                        @else
                                            <span class="text-secondary">—</span>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <div class="text-secondary mb-3">{{ __('Напоминаний пока нет') }}</div>
        @endif

        @if ($canMutate)
            <div class="crm-form__section mb-2">
                <h3>{{ __('За сколько напомнить') }}</h3>
                <form method="post" action="{{ route('tasks.reminders.store', $task) }}" class="crm-form__row mb-0">
                    @csrf
                    <div class="crm-form__field">
                        <label class="form-label" for="rm-emp-offset">{{ __('Кому') }}<span class="req">*</span></label>
                        <select id="rm-emp-offset" name="employee_id" class="form-select" required>
                            @foreach ($employees as $employee)
                                <option value="{{ $employee->id }}">{{ $employee->last_name }} {{ $employee->first_name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="crm-form__field">
                        <label class="form-label" for="rm-offset">{{ __('Смещение') }}</label>
                        <select id="rm-offset" name="offset_minutes" class="form-select">
                            <option value="60">{{ __('за 1 час') }}</option>
                            <option value="180">{{ __('за 3 часа') }}</option>
                            <option value="1440">{{ __('за 1 день') }}</option>
                        </select>
                    </div>
                    <div class="crm-form__field d-flex align-items-end">
                        <button class="btn btn-outline-primary w-100 justify-content-center"><i class="ti ti-plus me-1"></i>{{ __('Добавить') }}</button>
                    </div>
                </form>
            </div>
            <div class="crm-form__section mb-0">
                <h3>{{ __('Напомнить в точное время') }}</h3>
                <form method="post" action="{{ route('tasks.reminders.store', $task) }}" class="crm-form__row mb-0">
                    @csrf
                    <div class="crm-form__field">
                        <label class="form-label" for="rm-emp-exact">{{ __('Кому') }}<span class="req">*</span></label>
                        <select id="rm-emp-exact" name="employee_id" class="form-select" required>
                            @foreach ($employees as $employee)
                                <option value="{{ $employee->id }}">{{ $employee->last_name }} {{ $employee->first_name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="crm-form__field">
                        <label class="form-label" for="rm-at">{{ __('Время') }}<span class="req">*</span></label>
                        <input type="datetime-local" id="rm-at" name="remind_at" class="form-control" value="{{ old('remind_at') }}" required>
                    </div>
                    <div class="crm-form__field d-flex align-items-end">
                        <button class="btn btn-outline-primary w-100 justify-content-center"><i class="ti ti-plus me-1"></i>{{ __('Добавить') }}</button>
                    </div>
                </form>
            </div>
        @endif
    </div>
</div>
