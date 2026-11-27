@extends('layouts.tabler')

@section('title', __('CRM — Настройка воронки'))
@section('body_class', 'bm-crm-pipeline')

@section('content')
<div class="page-header d-print-none mb-3">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('CRM') }}</div>
            <h1 class="page-title mt-1">{{ __('Настройка воронки') }}</h1>
            <div class="text-secondary mt-1">
                {{ __('Стадии, переходы, поля, скоринг, назначение и SLA хранятся отдельно для каждой компании и пишутся в журнал аудита') }}
            </div>
        </div>
        <div class="col-auto">
            <span class="crm-chip {{ $canManage ? 'crm-chip--green' : 'crm-chip--grey' }}">
                <i class="ti ti-{{ $canManage ? 'pencil' : 'eye' }} me-1"></i>{{ $canManage ? __('доступна правка') : __('только просмотр') }}
            </span>
        </div>
    </div>
</div>

<div class="row g-3">
    <div class="col-lg-7">
        <div class="card">
            <div class="card-header"><h3 class="card-title">{{ __('Стадии') }}</h3></div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle">
                        <thead>
                            <tr>
                                <th>{{ __('Код / название') }}</th>
                                <th>{{ __('Legacy') }}</th>
                                <th>{{ __('Вер-ть') }}</th>
                                <th>{{ __('SLA, ч') }}</th>
                                <th>{{ __('Флаги') }}</th>
                                <th class="text-end"></th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($stages as $stage)
                                <tr>
                                    <td>
                                        <div class="crm-table__main">{{ $stage->name }}</div>
                                        <div class="crm-table__sub"><code>{{ $stage->code }}</code> · #{{ $stage->sort_order }}</div>
                                    </td>
                                    <td><code>{{ $stage->legacy_stage->value }}</code></td>
                                    <td>{{ $stage->probability }}%</td>
                                    <td>{{ $stage->sla_hours ?: '—' }}</td>
                                    <td>
                                        @if ($stage->is_closed)<span class="crm-chip crm-chip--red">{{ __('закрыта') }}</span>@endif
                                        @if ($stage->is_won)<span class="crm-chip crm-chip--green">{{ __('успех') }}</span>@endif
                                        @if (! $stage->is_active)<span class="crm-chip crm-chip--grey">{{ __('выключена') }}</span>@endif
                                    </td>
                                    <td class="text-end">
                                        @can('checkBoxPermission', 'crm.pipeline.manage@company')
                                        <button class="btn btn-sm btn-ghost-secondary" data-bs-toggle="modal" data-bs-target="#editStage{{ $stage->id }}" title="{{ __('Изменить') }}"><i class="ti ti-pencil"></i></button>
                                        <form method="post" action="{{ route('crm.pipeline.stages.toggle', $stage) }}" class="d-inline" data-submit-guard>
                                            @csrf
                                            <button class="btn btn-sm btn-ghost-secondary" title="{{ __('Включить/выключить') }}"><i class="ti ti-power"></i></button>
                                        </form>
                                        @endcan
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="6">{{ __('Стадии не настроены') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                @can('checkBoxPermission', 'crm.pipeline.manage@company')
                <div class="crm-form__section mt-3">
                    <h3>{{ __('Новая стадия') }}</h3>
                    <form method="post" action="{{ route('crm.pipeline.stages.store') }}" data-submit-guard>
                        @csrf
                        <div class="crm-form__row crm-form__row--3">
                            <div class="crm-form__field">
                                <label class="form-label">{{ __('Код') }}</label>
                                <input name="code" class="form-control" value="{{ old('code') }}" placeholder="discovery" required>
                            </div>
                            <div class="crm-form__field">
                                <label class="form-label">{{ __('Название') }}</label>
                                <input name="name" class="form-control" value="{{ old('name') }}" required>
                            </div>
                            <div class="crm-form__field">
                                <label class="form-label">{{ __('Legacy-стадия') }}</label>
                                <select name="legacy_stage" class="form-select" required>
                                    @foreach ($legacyStages as $legacy)
                                        <option value="{{ $legacy->value }}" @selected(old('legacy_stage', 'new') === $legacy->value)>{{ $legacy->value }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                        <div class="crm-form__row crm-form__row--3">
                            <div class="crm-form__field">
                                <label class="form-label">{{ __('Вероятность, %') }}</label>
                                <input type="number" name="probability" class="form-control" value="{{ old('probability', 10) }}" min="0" max="100" required>
                            </div>
                            <div class="crm-form__field">
                                <label class="form-label">{{ __('SLA, часов') }}</label>
                                <input type="number" name="sla_hours" class="form-control" value="{{ old('sla_hours', 24) }}" min="0" max="8760">
                            </div>
                            <div class="crm-form__field">
                                <label class="form-label">{{ __('Порядок') }}</label>
                                <input type="number" name="sort_order" class="form-control" value="{{ old('sort_order', $stages->count()) }}" min="0" max="9999">
                            </div>
                        </div>
                        <div class="crm-form__row">
                            <div class="crm-form__field">
                                <label class="form-check"><input type="hidden" name="is_closed" value="0"><input type="checkbox" name="is_closed" value="1" class="form-check-input" @checked(old('is_closed'))> {{ __('Закрытая') }}</label>
                                <label class="form-check"><input type="hidden" name="is_won" value="0"><input type="checkbox" name="is_won" value="1" class="form-check-input" @checked(old('is_won'))> {{ __('Успешная') }}</label>
                                <label class="form-check"><input type="hidden" name="is_active" value="0"><input type="checkbox" name="is_active" value="1" class="form-check-input" @checked(old('is_active', true))> {{ __('Активна') }}</label>
                            </div>
                        </div>
                        <button class="btn btn-primary btn-sm">{{ __('Добавить стадию') }}</button>
                    </form>
                </div>
                @endcan
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card h-100">
            <div class="card-header"><h3 class="card-title">{{ __('Правила') }}</h3></div>
            <div class="card-body">
                @can('checkBoxPermission', 'crm.pipeline.manage@company')
                <form method="post" action="{{ route('crm.pipeline.rules.update') }}" data-submit-guard>
                    @csrf
                    @method('put')
                    <div class="crm-form__field">
                        <label class="form-label">{{ __('Назначение') }}</label>
                        <select name="assignment_strategy" class="form-select">
                            @foreach ($assignmentStrategies as $strategy)
                                <option value="{{ $strategy->value }}" @selected($rules->assignment_strategy === $strategy)>{{ $strategy->value }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="crm-form__field">
                        <label class="form-label">{{ __('Ответственный по умолчанию') }}</label>
                        <select name="default_owner_id" class="form-select">
                            <option value="">{{ __('не назначен') }}</option>
                            @foreach ($employees as $employee)
                                <option value="{{ $employee->id }}" @selected((int) $rules->default_owner_id === (int) $employee->id)>{{ $employee->last_name }} {{ $employee->first_name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="crm-form__row crm-form__row--3">
                        <div class="crm-form__field">
                            <label class="form-label">{{ __('Окно дублей, дней') }}</label>
                            <input type="number" name="duplicate_window_days" class="form-control" value="{{ $rules->duplicate_window_days }}" min="1" max="365">
                        </div>
                        <div class="crm-form__field">
                            <label class="form-label">{{ __('Вес стадии') }}</label>
                            <input type="number" step="0.01" name="score_stage_weight" class="form-control" value="{{ $rules->score_stage_weight }}" min="0" max="2">
                        </div>
                        <div class="crm-form__field">
                            <label class="form-check"><input type="hidden" name="match_title" value="0"><input type="checkbox" name="match_title" value="1" class="form-check-input" @checked($rules->match_title)> {{ __('дубли по названию') }}</label>
                            <label class="form-check"><input type="hidden" name="match_amount" value="0"><input type="checkbox" name="match_amount" value="1" class="form-check-input" @checked($rules->match_amount)> {{ __('дубли по сумме') }}</label>
                        </div>
                    </div>
                    <button class="btn btn-primary btn-sm">{{ __('Сохранить правила') }}</button>
                </form>
                @else
                    <div class="text-secondary">{{ __('Назначение') }}: {{ $rules->assignment_strategy->value }} · {{ __('окно дублей') }} {{ $rules->duplicate_window_days }} {{ __('дн.') }}</div>
                @endcan
            </div>
        </div>
    </div>

    <div class="col-lg-7">
        <div class="card">
            <div class="card-header"><h3 class="card-title">{{ __('Поля сделки') }}</h3></div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle">
                        <thead>
                            <tr>
                                <th>{{ __('Код / название') }}</th>
                                <th>{{ __('Тип') }}</th>
                                <th>{{ __('Вес') }}</th>
                                <th>{{ __('Флаги') }}</th>
                                <th class="text-end"></th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($fields as $field)
                                <tr>
                                    <td>
                                        <div class="crm-table__main">{{ $field->label }}</div>
                                        <div class="crm-table__sub"><code>{{ $field->code }}</code> · #{{ $field->sort_order }}</div>
                                    </td>
                                    <td><code>{{ $field->type->value }}</code></td>
                                    <td>{{ $field->score_weight }}</td>
                                    <td>
                                        @if ($field->is_required)<span class="crm-chip crm-chip--cyan">{{ __('обязательное') }}</span>@endif
                                        @if (! $field->is_active)<span class="crm-chip crm-chip--grey">{{ __('выключено') }}</span>@endif
                                    </td>
                                    <td class="text-end">
                                        @can('checkBoxPermission', 'crm.pipeline.manage@company')
                                        <button class="btn btn-sm btn-ghost-secondary" data-bs-toggle="modal" data-bs-target="#editField{{ $field->id }}" title="{{ __('Изменить') }}"><i class="ti ti-pencil"></i></button>
                                        <form method="post" action="{{ route('crm.pipeline.fields.toggle', $field) }}" class="d-inline" data-submit-guard>
                                            @csrf
                                            <button class="btn btn-sm btn-ghost-secondary" title="{{ __('Включить/выключить') }}"><i class="ti ti-power"></i></button>
                                        </form>
                                        @endcan
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="5">{{ __('Поля не настроены') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                @can('checkBoxPermission', 'crm.pipeline.manage@company')
                <div class="crm-form__section mt-3">
                    <h3>{{ __('Новое поле') }}</h3>
                    <form method="post" action="{{ route('crm.pipeline.fields.store') }}" data-submit-guard>
                        @csrf
                        <div class="crm-form__row crm-form__row--3">
                            <div class="crm-form__field">
                                <label class="form-label">{{ __('Код') }}</label>
                                <input name="code" class="form-control" value="{{ old('code') }}" placeholder="budget_confirmed" required>
                            </div>
                            <div class="crm-form__field">
                                <label class="form-label">{{ __('Название') }}</label>
                                <input name="label" class="form-control" value="{{ old('label') }}" required>
                            </div>
                            <div class="crm-form__field">
                                <label class="form-label">{{ __('Тип') }}</label>
                                <select name="type" class="form-select">
                                    @foreach ($fieldTypes as $type)
                                        <option value="{{ $type->value }}" @selected(old('type', 'text') === $type->value)>{{ $type->value }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                        <div class="crm-form__row crm-form__row--3">
                            <div class="crm-form__field">
                                <label class="form-label">{{ __('Варианты (через запятую)') }}</label>
                                <input name="options" class="form-control" value="{{ old('options') }}" placeholder="A, B, C">
                            </div>
                            <div class="crm-form__field">
                                <label class="form-label">{{ __('Вес в скоринге') }}</label>
                                <input type="number" step="0.01" name="score_weight" class="form-control" value="{{ old('score_weight', 0) }}" min="0" max="100">
                            </div>
                            <div class="crm-form__field">
                                <label class="form-label">{{ __('Порядок') }}</label>
                                <input type="number" name="sort_order" class="form-control" value="{{ old('sort_order', $fields->count()) }}" min="0" max="9999">
                            </div>
                        </div>
                        <div class="crm-form__row">
                            <div class="crm-form__field">
                                <label class="form-check"><input type="hidden" name="is_required" value="0"><input type="checkbox" name="is_required" value="1" class="form-check-input" @checked(old('is_required'))> {{ __('обязательное') }}</label>
                                <label class="form-check"><input type="hidden" name="is_active" value="0"><input type="checkbox" name="is_active" value="1" class="form-check-input" @checked(old('is_active', true))> {{ __('активно') }}</label>
                            </div>
                        </div>
                        <button class="btn btn-primary btn-sm">{{ __('Добавить поле') }}</button>
                    </form>
                </div>
                @endcan
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card h-100">
            <div class="card-header"><h3 class="card-title">{{ __('Переходы') }}</h3></div>
            <div class="card-body">
                <div class="text-secondary small mb-2">{{ __('Одна строка на переход: код_от:код_в. Пустой список — переходы не ограничены.') }}</div>
                @if ($transitions !== [])
                    <ul class="list-unstyled small">
                        @foreach ($transitions as $transition)
                            <li><code>{{ $transition['from'] }}</code> → <code>{{ $transition['to'] }}</code></li>
                        @endforeach
                    </ul>
                @endif
                @can('checkBoxPermission', 'crm.pipeline.manage@company')
                <form method="post" action="{{ route('crm.pipeline.transitions.sync') }}" data-submit-guard>
                    @csrf
                    @method('put')
                    <textarea name="transitions_text" class="form-control" rows="6" placeholder="new:qualification&#10;qualification:proposal">{{ old('transitions_text', collect($transitions)->map(fn ($item) => $item['from'].':'.$item['to'])->implode("\n")) }}</textarea>
                    <button class="btn btn-primary btn-sm mt-2">{{ __('Сохранить переходы') }}</button>
                </form>
                @endcan
            </div>
        </div>
    </div>
</div>

@can('checkBoxPermission', 'crm.pipeline.manage@company')
@foreach ($stages as $stage)
<div class="modal modal-blur fade" id="editStage{{ $stage->id }}" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog" role="document">
        <form class="modal-content" method="post" action="{{ route('crm.pipeline.stages.update', $stage) }}" data-submit-guard>
            @csrf
            @method('patch')
            <div class="modal-header"><h5 class="modal-title">{{ __('Стадия') }} «{{ $stage->name }}»</h5></div>
            <div class="modal-body">
                <div class="crm-form__row">
                    <div class="crm-form__field">
                        <label class="form-label">{{ __('Код') }}</label>
                        <input name="code" class="form-control" value="{{ $stage->code }}" required>
                    </div>
                    <div class="crm-form__field">
                        <label class="form-label">{{ __('Название') }}</label>
                        <input name="name" class="form-control" value="{{ $stage->name }}" required>
                    </div>
                </div>
                <div class="crm-form__row crm-form__row--3">
                    <div class="crm-form__field">
                        <label class="form-label">{{ __('Legacy') }}</label>
                        <select name="legacy_stage" class="form-select">
                            @foreach ($legacyStages as $legacy)
                                <option value="{{ $legacy->value }}" @selected($stage->legacy_stage === $legacy)>{{ $legacy->value }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="crm-form__field">
                        <label class="form-label">{{ __('Вероятность, %') }}</label>
                        <input type="number" name="probability" class="form-control" value="{{ $stage->probability }}" min="0" max="100" required>
                    </div>
                    <div class="crm-form__field">
                        <label class="form-label">{{ __('SLA, часов') }}</label>
                        <input type="number" name="sla_hours" class="form-control" value="{{ $stage->sla_hours }}" min="0" max="8760">
                    </div>
                </div>
                <div class="crm-form__row">
                    <div class="crm-form__field">
                        <label class="form-label">{{ __('Порядок') }}</label>
                        <input type="number" name="sort_order" class="form-control" value="{{ $stage->sort_order }}" min="0" max="9999">
                        <label class="form-check mt-2"><input type="hidden" name="is_closed" value="0"><input type="checkbox" name="is_closed" value="1" class="form-check-input" @checked($stage->is_closed)> {{ __('закрытая') }}</label>
                        <label class="form-check"><input type="hidden" name="is_won" value="0"><input type="checkbox" name="is_won" value="1" class="form-check-input" @checked($stage->is_won)> {{ __('успешная') }}</label>
                        <label class="form-check"><input type="hidden" name="is_active" value="0"><input type="checkbox" name="is_active" value="1" class="form-check-input" @checked($stage->is_active)> {{ __('активна') }}</label>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Отмена') }}</button>
                <button type="submit" class="btn btn-primary">{{ __('Сохранить') }}</button>
            </div>
        </form>
    </div>
</div>
@endforeach

@foreach ($fields as $field)
<div class="modal modal-blur fade" id="editField{{ $field->id }}" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog" role="document">
        <form class="modal-content" method="post" action="{{ route('crm.pipeline.fields.update', $field) }}" data-submit-guard>
            @csrf
            @method('patch')
            <div class="modal-header"><h5 class="modal-title">{{ __('Поле') }} «{{ $field->label }}»</h5></div>
            <div class="modal-body">
                <div class="crm-form__row">
                    <div class="crm-form__field">
                        <label class="form-label">{{ __('Код') }}</label>
                        <input name="code" class="form-control" value="{{ $field->code }}" required>
                    </div>
                    <div class="crm-form__field">
                        <label class="form-label">{{ __('Название') }}</label>
                        <input name="label" class="form-control" value="{{ $field->label }}" required>
                    </div>
                </div>
                <div class="crm-form__row crm-form__row--3">
                    <div class="crm-form__field">
                        <label class="form-label">{{ __('Тип') }}</label>
                        <select name="type" class="form-select">
                            @foreach ($fieldTypes as $type)
                                <option value="{{ $type->value }}" @selected($field->type === $type)>{{ $type->value }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="crm-form__field">
                        <label class="form-label">{{ __('Варианты') }}</label>
                        <input name="options" class="form-control" value="{{ implode(', ', $field->options ?? []) }}">
                    </div>
                    <div class="crm-form__field">
                        <label class="form-label">{{ __('Вес') }}</label>
                        <input type="number" step="0.01" name="score_weight" class="form-control" value="{{ $field->score_weight }}" min="0" max="100">
                    </div>
                </div>
                <div class="crm-form__row">
                    <div class="crm-form__field">
                        <label class="form-label">{{ __('Порядок') }}</label>
                        <input type="number" name="sort_order" class="form-control" value="{{ $field->sort_order }}" min="0" max="9999">
                        <label class="form-check mt-2"><input type="hidden" name="is_required" value="0"><input type="checkbox" name="is_required" value="1" class="form-check-input" @checked($field->is_required)> {{ __('обязательное') }}</label>
                        <label class="form-check"><input type="hidden" name="is_active" value="0"><input type="checkbox" name="is_active" value="1" class="form-check-input" @checked($field->is_active)> {{ __('активно') }}</label>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Отмена') }}</button>
                <button type="submit" class="btn btn-primary">{{ __('Сохранить') }}</button>
            </div>
        </form>
    </div>
</div>
@endforeach
@endcan
@endsection
