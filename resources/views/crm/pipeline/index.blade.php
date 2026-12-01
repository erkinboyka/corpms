@extends('layouts.tabler')
@section('workspace_layout', 'configuration')
@section('title', __('CRM — Настройка воронки'))
@section('body_class', 'bm-crm-pipeline')

@section('content')
@php
    $activeStages = $stages->filter(static fn ($stage): bool => (bool) $stage->is_active)->count();
    $activeFields = $fields->filter(static fn ($field): bool => (bool) $field->is_active)->count();
    $closedStages = $stages->filter(static fn ($stage): bool => (bool) $stage->is_closed)->count();

    // Переходы хранятся парами «от:до». Показываем их человеческими названиями,
    // а в форму отдаём одну строку на пару — формат не меняется.
    $transitionText = old('transitions_text', collect($transitions)
        ->map(static fn (array $pair): string => $pair['from'].':'.$pair['to'])
        ->implode("\n"));
    $transitionPairs = collect(preg_split('/\R/u', trim((string) $transitionText)) ?: [])
        ->map(static fn (string $line): array => array_pad(explode(':', trim($line), 2), 2, ''))
        ->map(static fn (array $pair): array => ['from' => trim($pair[0]), 'to' => trim($pair[1])])
        ->filter(static fn (array $pair): bool => $pair['from'] !== '' && $pair['to'] !== '')
        ->values()
        ->all();
    $stageNames = $stages->mapWithKeys(static fn ($stage): array => [$stage->code => $stage->name])->all();
    $stageName = static fn (string $code): string => $stageNames[$code] ?? $code;
@endphp

<div class="page-header d-print-none mb-3">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('CRM · Настройки') }}</div>
            <h1 class="page-title mt-1">{{ __('Настройка воронки') }}</h1>
            <div class="text-secondary mt-1">
                {{ __('Сначала стадии, затем поля и переходы; правила назначения применяются ко всем сделкам компании') }}
            </div>
        </div>
        <div class="col-auto">
            @can('checkBoxPermission', 'crm.pipeline.manage@company')
                <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#newStage">
                    <i class="ti ti-plus me-1"></i>{{ __('Добавить стадию') }}
                </button>
            @else
                <span class="crm-chip crm-chip--grey"><i class="ti ti-eye me-1"></i>{{ __('только просмотр') }}</span>
            @endcan
        </div>
    </div>
</div>

<div class="crm-metrics mb-3">
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-list me-1"></i>{{ __('Стадий') }}</div>
        <div class="crm-metric__value">{{ $stages->count() }}</div>
        <div class="crm-metric__hint">{{ $activeStages }} {{ __('активных') }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-adjustments me-1"></i>{{ __('Полей сделки') }}</div>
        <div class="crm-metric__value">{{ $fields->count() }}</div>
        <div class="crm-metric__hint">{{ $activeFields }} {{ __('активных') }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-arrow-right me-1"></i>{{ __('Переходов') }}</div>
        <div class="crm-metric__value">{{ count($transitionPairs) }}</div>
        <div class="crm-metric__hint">{{ $transitionPairs === [] ? __('любые') : __('только по списку') }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label"><i class="ti ti-target me-1"></i>{{ __('Назначение') }}</div>
        <div class="crm-metric__value" style="font-size:1.05rem">{{ $crm_label('crm_assignment_strategy', $rules->assignment_strategy->value) }}</div>
        <div class="crm-metric__hint">{{ __('окно дублей') }} {{ (int) $rules->duplicate_window_days }} {{ __('дн.') }}</div>
    </div>
</div>

{{-- 1. Стадии --}}
<div class="card mb-3">
    <div class="card-header">
        <div class="card-title">{{ __('1. Стадии воронки') }}</div>
        @can('checkBoxPermission', 'crm.pipeline.manage@company')
            <button class="btn btn-sm btn-ghost-secondary ms-auto" data-bs-toggle="modal" data-bs-target="#newStage">
                <i class="ti ti-plus me-1"></i>{{ __('Стадия') }}
            </button>
        @else
            <span class="crm-toolbar__count ms-auto">{{ $stages->count() }}</span>
        @endcan
    </div>
    <div class="table-responsive">
        <table class="table table-hover table-vcenter card-table">
            <thead>
                <tr>
                    <th scope="col" class="text-end" style="width:1%">#</th>
                    <th scope="col">{{ __('Стадия') }}</th>
                    <th scope="col">{{ __('Статус сделки') }}</th>
                    <th scope="col" class="text-end">{{ __('Вер-ть') }}</th>
                    <th scope="col" class="text-end">{{ __('SLA') }}</th>
                    <th scope="col" class="text-end">{{ __('Действия') }}</th>
                </tr>
            </thead>
            <tbody>
            @forelse ($stages as $stage)
                <tr>
                    <td class="text-end crm-table-num text-secondary">{{ $stage->sort_order }}</td>
                    <td>
                        <div class="crm-table__main">{{ $stage->name }}</div>
                        <div class="crm-table__sub"><code>{{ $stage->code }}</code></div>
                    </td>
                    <td><span class="crm-chip crm-chip--grey">{{ $crm_label('crm_deal_stage', $stage->legacy_stage->value) }}</span></td>
                    <td class="text-end crm-table-num">{{ $stage->probability }}%</td>
                    <td class="text-end crm-table-num">{{ $stage->sla_hours ? $stage->sla_hours.' ч' : '—' }}</td>
                    <td class="text-end">
                        @if ($stage->is_closed)<span class="crm-chip crm-chip--red">{{ __('закрыта') }}</span>@endif
                        @if ($stage->is_won)<span class="crm-chip crm-chip--green">{{ __('успех') }}</span>@endif
                        @if (! $stage->is_active)<span class="crm-chip crm-chip--grey">{{ __('выкл.') }}</span>@endif
                        @can('checkBoxPermission', 'crm.pipeline.manage@company')
                            <form method="post" action="{{ route('crm.pipeline.stages.toggle', $stage) }}" class="d-inline ms-1" data-submit-guard>
                                @csrf
                                <button class="btn btn-sm btn-ghost-secondary" title="{{ __('Включить/выключить') }}"><i class="ti ti-power"></i></button>
                            </form>
                            <button class="btn btn-sm btn-ghost-secondary crm-row-actions" data-bs-toggle="modal" data-bs-target="#editStage{{ $stage->id }}" title="{{ __('Изменить') }}"><i class="ti ti-pencil"></i></button>
                        @endcan
                    </td>
                </tr>
            @empty
                <tr><td colspan="6">@include('partials.empty-state', ['icon' => 'list', 'title' => __('Стадий нет'), 'text' => __('Добавьте первую стадию — без неё воронка работает на стандартных статусах.')])</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>

{{-- 2. Поля --}}
<div class="card mb-3">
    <div class="card-header">
        <div class="card-title">{{ __('2. Поля сделки') }}</div>
        @can('checkBoxPermission', 'crm.pipeline.manage@company')
            <button class="btn btn-sm btn-ghost-secondary ms-auto" data-bs-toggle="modal" data-bs-target="#newField">
                <i class="ti ti-plus me-1"></i>{{ __('Поле') }}
            </button>
        @else
            <span class="crm-toolbar__count ms-auto">{{ $fields->count() }}</span>
        @endcan
    </div>
    <div class="table-responsive">
        <table class="table table-hover table-vcenter card-table">
            <thead>
                <tr>
                    <th scope="col">{{ __('Поле') }}</th>
                    <th scope="col">{{ __('Тип') }}</th>
                    <th scope="col" class="text-end">{{ __('Вес') }}</th>
                    <th scope="col" class="text-end">{{ __('Действия') }}</th>
                </tr>
            </thead>
            <tbody>
            @forelse ($fields as $field)
                <tr>
                    <td>
                        <div class="crm-table__main">{{ $field->label }}</div>
                        <div class="crm-table__sub"><code>{{ $field->code }}</code></div>
                    </td>
                    <td><span class="crm-chip crm-chip--cyan">{{ $crm_label('crm_pipeline_field_type', $field->type->value) }}</span></td>
                    <td class="text-end crm-table-num">{{ $field->score_weight }}</td>
                    <td class="text-end">
                        @if ($field->is_required)<span class="crm-chip crm-chip--green">{{ __('обяз.') }}</span>@endif
                        @if (! $field->is_active)<span class="crm-chip crm-chip--grey">{{ __('выкл.') }}</span>@endif
                        @can('checkBoxPermission', 'crm.pipeline.manage@company')
                            <form method="post" action="{{ route('crm.pipeline.fields.toggle', $field) }}" class="d-inline ms-1" data-submit-guard>
                                @csrf
                                <button class="btn btn-sm btn-ghost-secondary" title="{{ __('Включить/выключить') }}"><i class="ti ti-power"></i></button>
                            </form>
                            <button class="btn btn-sm btn-ghost-secondary crm-row-actions" data-bs-toggle="modal" data-bs-target="#editField{{ $field->id }}" title="{{ __('Изменить') }}"><i class="ti ti-pencil"></i></button>
                        @endcan
                    </td>
                </tr>
            @empty
                <tr><td colspan="4">@include('partials.empty-state', ['icon' => 'adjustments', 'title' => __('Полей нет'), 'text' => __('Добавьте поля, которые влияют на скоринг и назначение сделок.')])</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>

{{-- 3. Переходы: пара «откуда → куда» вместо текстового списка --}}
<div class="card mb-3">
    <div class="card-header">
        <div class="card-title">{{ __('3. Переходы между стадиями') }}</div>
        <span class="crm-toolbar__count ms-auto">{{ count($transitionPairs) }} {{ __('пар') }}</span>
    </div>
    <div class="card-body">
        <div class="crm-form__section mb-0">
            <div class="crm-form__desc">{{ __('Выберите пары стадий, между которыми разрешён переход. Пустой список — переходы не ограничены.') }}</div>

            @if ($stages->count() < 2)
                @include('partials.empty-state', ['icon' => 'arrow-right', 'title' => __('Мало стадий'), 'text' => __('Добавьте хотя бы две стадии, чтобы настроить переходы.')])
            @elseif (! $canManage)
                @if ($transitionPairs !== [])
                    <div class="d-flex flex-wrap align-items-center gap-2 mt-3">
                        @foreach ($transitionPairs as $pair)
                            <span class="crm-chip crm-chip--cyan">{{ $stageName($pair['from']) }} → {{ $stageName($pair['to']) }}</span>
                        @endforeach
                    </div>
                @else
                    @include('partials.empty-state', ['icon' => 'arrow-right', 'title' => __('Ограничений нет'), 'text' => __('Сделку можно переводить между любыми стадиями.')])
                @endif
            @else
                <form method="post" action="{{ route('crm.pipeline.transitions.sync') }}" data-submit-guard data-transition-form>
                    @csrf
                    @method('put')
                    {{-- сервер по-прежнему получает transitions_text; JS лишь заполняет его из наглядного списка --}}
                    <input type="hidden" name="transitions_text" value="{{ $transitionText }}" data-transition-value>

                    <div class="crm-form__row crm-form__row--3">
                        <div class="crm-form__field">
                            <label class="form-label" for="pt-from">{{ __('Откуда') }}</label>
                            <select id="pt-from" class="form-select" data-transition-from>
                                @foreach ($stages as $stage)
                                    <option value="{{ $stage->code }}">{{ $stage->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="crm-form__field">
                            <label class="form-label" for="pt-to">{{ __('Куда') }}</label>
                            <select id="pt-to" class="form-select" data-transition-to>
                                @foreach ($stages as $stage)
                                    <option value="{{ $stage->code }}">{{ $stage->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="crm-form__field">
                            <label class="form-label d-none d-md-block">&nbsp;</label>
                            <button type="button" class="btn btn-ghost-secondary w-100" data-transition-add>
                                <i class="ti ti-plus me-1"></i>{{ __('Добавить пару') }}
                            </button>
                        </div>
                    </div>

                    <div class="form-text mt-2">{{ __('Выберите две разные стадии; повтор той же пары не добавится.') }}</div>

                    <div class="d-flex flex-wrap align-items-center gap-2 mt-3" data-transition-list>
                        @foreach ($transitionPairs as $pair)
                            <span class="crm-chip crm-chip--cyan" data-pair data-from="{{ $pair['from'] }}" data-to="{{ $pair['to'] }}">
                                {{ $stageName($pair['from']) }} → {{ $stageName($pair['to']) }}
                                <button type="button" class="btn btn-sm btn-ghost-danger p-0 ms-1" data-transition-remove aria-label="{{ __('Убрать пару') }}"><i class="ti ti-x"></i></button>
                            </span>
                        @endforeach
                    </div>
                    <div class="crm-table__sub mt-2" data-transition-empty @if ($transitionPairs !== []) hidden @endif>
                        {{ __('Пар нет — сделку можно переводить между любыми стадиями.') }}
                    </div>

                    <button class="btn btn-primary mt-3"><i class="ti ti-device-floppy me-1"></i>{{ __('Сохранить переходы') }}</button>
                </form>
            @endif
        </div>
    </div>
</div>

{{-- 4. Правила --}}
<div class="card">
    <div class="card-header">
        <div class="card-title">{{ __('4. Назначение и дубли') }}</div>
    </div>
    <div class="card-body">
        @can('checkBoxPermission', 'crm.pipeline.manage@company')
            <form method="post" action="{{ route('crm.pipeline.rules.update') }}" data-submit-guard>
                @csrf
                @method('put')
                <div class="crm-form__section mb-0">
                    <div class="crm-form__row crm-form__row--3">
                        <div class="crm-form__field">
                            <label class="form-label" for="pr-strategy">{{ __('Назначение новых сделок') }}</label>
                            <select id="pr-strategy" name="assignment_strategy" class="form-select">
                                @foreach ($assignmentStrategies as $strategy)
                                    <option value="{{ $strategy->value }}" @selected($rules->assignment_strategy === $strategy)>{{ $crm_label('crm_assignment_strategy', $strategy->value) }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="crm-form__field">
                            <label class="form-label" for="pr-owner">{{ __('Ответственный по умолчанию') }}</label>
                            <select id="pr-owner" name="default_owner_id" class="form-select">
                                <option value="">{{ __('не назначен') }}</option>
                                @foreach ($employees as $employee)
                                    <option value="{{ $employee->id }}" @selected((int) $rules->default_owner_id === (int) $employee->id)>{{ $employee->last_name }} {{ $employee->first_name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="crm-form__field">
                            <label class="form-label" for="pr-duplicates">{{ __('Окно дублей, дней') }}</label>
                            <input id="pr-duplicates" type="number" name="duplicate_window_days" class="form-control" value="{{ $rules->duplicate_window_days }}" min="1" max="365">
                        </div>
                    </div>
                    <div class="crm-form__row crm-form__row--3">
                        <div class="crm-form__field">
                            <label class="form-label" for="pr-weight">{{ __('Вес стадии в скоринге') }}</label>
                            <input id="pr-weight" type="number" step="0.01" name="score_stage_weight" class="form-control" value="{{ $rules->score_stage_weight }}" min="0" max="2">
                        </div>
                        <div class="crm-form__field">
                            <label class="form-check mt-4"><input type="hidden" name="match_title" value="0"><input type="checkbox" name="match_title" value="1" class="form-check-input" @checked($rules->match_title)> {{ __('дубли по названию') }}</label>
                        </div>
                        <div class="crm-form__field">
                            <label class="form-check mt-4"><input type="hidden" name="match_amount" value="0"><input type="checkbox" name="match_amount" value="1" class="form-check-input" @checked($rules->match_amount)> {{ __('дубли по сумме') }}</label>
                        </div>
                    </div>
                    <button class="btn btn-primary"><i class="ti ti-device-floppy me-1"></i>{{ __('Сохранить правила') }}</button>
                </div>
            </form>
        @else
            <div class="crm-form__section mb-0">
                <div class="crm-table__main">{{ $crm_label('crm_assignment_strategy', $rules->assignment_strategy->value) }}</div>
                <div class="crm-table__sub">{{ __('Окно дублей') }} {{ $rules->duplicate_window_days }} {{ __('дн.') }} · {{ __('вес стадии') }} {{ $rules->score_stage_weight }}</div>
                <div class="mt-3">
                    @if ($rules->match_title)<span class="crm-chip crm-chip--grey">{{ __('по названию') }}</span>@endif
                    @if ($rules->match_amount)<span class="crm-chip crm-chip--grey">{{ __('по сумме') }}</span>@endif
                </div>
            </div>
        @endcan
    </div>
</div>

@can('checkBoxPermission', 'crm.pipeline.manage@company')
    {{-- Стадия: создание --}}
    <div class="modal modal-blur fade" id="newStage" tabindex="-1" role="dialog" aria-hidden="true">
        <div class="modal-dialog modal-dialog-scrollable" role="document">
            <form class="modal-content" method="post" action="{{ route('crm.pipeline.stages.store') }}" data-submit-guard>
                @csrf
                <div class="modal-header"><h5 class="modal-title">{{ __('Новая стадия') }}</h5></div>
                <div class="modal-body">
                    <div class="crm-form__section mb-0">
                        <div class="crm-form__row crm-form__row--3">
                            <div class="crm-form__field">
                                <label class="form-label" for="ps-code">{{ __('Код') }}<span class="req">*</span></label>
                                <input id="ps-code" name="code" class="form-control" value="{{ old('code') }}" placeholder="discovery" required>
                            </div>
                            <div class="crm-form__field">
                                <label class="form-label" for="ps-name">{{ __('Название') }}<span class="req">*</span></label>
                                <input id="ps-name" name="name" class="form-control" value="{{ old('name') }}" required>
                            </div>
                            <div class="crm-form__field">
                                <label class="form-label" for="ps-legacy">{{ __('Статус сделки') }}</label>
                                <select id="ps-legacy" name="legacy_stage" class="form-select" required>
                                    @foreach ($legacyStages as $legacy)
                                        <option value="{{ $legacy->value }}" @selected(old('legacy_stage', 'new') === $legacy->value)>{{ $crm_label('crm_deal_stage', $legacy->value) }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                        <div class="crm-form__row crm-form__row--3">
                            <div class="crm-form__field">
                                <label class="form-label" for="ps-probability">{{ __('Вероятность, %') }}</label>
                                <input id="ps-probability" type="number" name="probability" class="form-control" value="{{ old('probability', 10) }}" min="0" max="100" required>
                            </div>
                            <div class="crm-form__field">
                                <label class="form-label" for="ps-sla">{{ __('SLA, часов') }}</label>
                                <input id="ps-sla" type="number" name="sla_hours" class="form-control" value="{{ old('sla_hours', 24) }}" min="0" max="8760">
                            </div>
                            <div class="crm-form__field">
                                <label class="form-label" for="ps-order">{{ __('Порядок') }}</label>
                                <input id="ps-order" type="number" name="sort_order" class="form-control" value="{{ old('sort_order', $stages->count()) }}" min="0" max="9999">
                            </div>
                        </div>
                        <div class="crm-form__row">
                            <div class="crm-form__field">
                                <label class="form-check"><input type="hidden" name="is_closed" value="0"><input type="checkbox" name="is_closed" value="1" class="form-check-input" @checked(old('is_closed'))> {{ __('Закрытая') }}</label>
                                <label class="form-check"><input type="hidden" name="is_won" value="0"><input type="checkbox" name="is_won" value="1" class="form-check-input" @checked(old('is_won'))> {{ __('Успешная') }}</label>
                                <label class="form-check"><input type="hidden" name="is_active" value="0"><input type="checkbox" name="is_active" value="1" class="form-check-input" @checked(old('is_active', true))> {{ __('Активна') }}</label>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Отмена') }}</button>
                    <button type="submit" class="btn btn-primary">{{ __('Добавить стадию') }}</button>
                </div>
            </form>
        </div>
    </div>

    @foreach ($stages as $stage)
        <div class="modal modal-blur fade" id="editStage{{ $stage->id }}" tabindex="-1" role="dialog" aria-hidden="true">
            <div class="modal-dialog modal-dialog-scrollable" role="document">
                <form class="modal-content" method="post" action="{{ route('crm.pipeline.stages.update', $stage) }}" data-submit-guard>
                    @csrf
                    @method('patch')
                    <div class="modal-header"><h5 class="modal-title">{{ __('Стадия') }} «{{ $stage->name }}»</h5></div>
                    <div class="modal-body">
                        <div class="crm-form__section mb-0">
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
                                    <label class="form-label">{{ __('Статус сделки') }}</label>
                                    <select name="legacy_stage" class="form-select">
                                        @foreach ($legacyStages as $legacy)
                                            <option value="{{ $legacy->value }}" @selected($stage->legacy_stage === $legacy)>{{ $crm_label('crm_deal_stage', $legacy->value) }}</option>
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
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Отмена') }}</button>
                        <button type="submit" class="btn btn-primary">{{ __('Сохранить') }}</button>
                    </div>
                </form>
            </div>
        </div>
    @endforeach

    {{-- Поле: создание --}}
    <div class="modal modal-blur fade" id="newField" tabindex="-1" role="dialog" aria-hidden="true">
        <div class="modal-dialog modal-dialog-scrollable" role="document">
            <form class="modal-content" method="post" action="{{ route('crm.pipeline.fields.store') }}" data-submit-guard>
                @csrf
                <div class="modal-header"><h5 class="modal-title">{{ __('Новое поле') }}</h5></div>
                <div class="modal-body">
                    <div class="crm-form__section mb-0">
                        <div class="crm-form__row crm-form__row--3">
                            <div class="crm-form__field">
                                <label class="form-label" for="pf-code">{{ __('Код') }}<span class="req">*</span></label>
                                <input id="pf-code" name="code" class="form-control" value="{{ old('code') }}" placeholder="budget_confirmed" required>
                            </div>
                            <div class="crm-form__field">
                                <label class="form-label" for="pf-label">{{ __('Название') }}<span class="req">*</span></label>
                                <input id="pf-label" name="label" class="form-control" value="{{ old('label') }}" required>
                            </div>
                            <div class="crm-form__field">
                                <label class="form-label" for="pf-type">{{ __('Тип') }}</label>
                                <select id="pf-type" name="type" class="form-select">
                                    @foreach ($fieldTypes as $type)
                                        <option value="{{ $type->value }}" @selected(old('type', 'text') === $type->value)>{{ $crm_label('crm_pipeline_field_type', $type->value) }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                        <div class="crm-form__row crm-form__row--3">
                            <div class="crm-form__field">
                                <label class="form-label" for="pf-options">{{ __('Варианты (через запятую)') }}</label>
                                <input id="pf-options" name="options" class="form-control" value="{{ old('options') }}" placeholder="A, B, C">
                            </div>
                            <div class="crm-form__field">
                                <label class="form-label" for="pf-weight">{{ __('Вес в скоринге') }}</label>
                                <input id="pf-weight" type="number" step="0.01" name="score_weight" class="form-control" value="{{ old('score_weight', 0) }}" min="0" max="100">
                            </div>
                            <div class="crm-form__field">
                                <label class="form-label" for="pf-order">{{ __('Порядок') }}</label>
                                <input id="pf-order" type="number" name="sort_order" class="form-control" value="{{ old('sort_order', $fields->count()) }}" min="0" max="9999">
                            </div>
                        </div>
                        <div class="crm-form__row">
                            <div class="crm-form__field">
                                <label class="form-check"><input type="hidden" name="is_required" value="0"><input type="checkbox" name="is_required" value="1" class="form-check-input" @checked(old('is_required'))> {{ __('обязательное') }}</label>
                                <label class="form-check"><input type="hidden" name="is_active" value="0"><input type="checkbox" name="is_active" value="1" class="form-check-input" @checked(old('is_active', true))> {{ __('активно') }}</label>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Отмена') }}</button>
                    <button type="submit" class="btn btn-primary">{{ __('Добавить поле') }}</button>
                </div>
            </form>
        </div>
    </div>

    @foreach ($fields as $field)
        <div class="modal modal-blur fade" id="editField{{ $field->id }}" tabindex="-1" role="dialog" aria-hidden="true">
            <div class="modal-dialog modal-dialog-scrollable" role="document">
                <form class="modal-content" method="post" action="{{ route('crm.pipeline.fields.update', $field) }}" data-submit-guard>
                    @csrf
                    @method('patch')
                    <div class="modal-header"><h5 class="modal-title">{{ __('Поле') }} «{{ $field->label }}»</h5></div>
                    <div class="modal-body">
                        <div class="crm-form__section mb-0">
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
                                            <option value="{{ $type->value }}" @selected($field->type === $type)>{{ $crm_label('crm_pipeline_field_type', $type->value) }}</option>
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

<script nonce="{{ $cspNonce ?? '' }}">
(function () {
    const form = document.querySelector('[data-transition-form]');
    if (!form) return;

    const hidden = form.querySelector('[data-transition-value]');
    const list = form.querySelector('[data-transition-list]');
    const from = form.querySelector('[data-transition-from]');
    const to = form.querySelector('[data-transition-to]');
    const add = form.querySelector('[data-transition-add]');
    const emptyHint = form.querySelector('[data-transition-empty]');

    let pairs = Array.from(list.querySelectorAll('[data-pair]')).map((chip) => ({
        from: chip.dataset.from,
        to: chip.dataset.to,
    }));

    const label = (code) => {
        const option = Array.from(from.options).find((item) => item.value === code);
        return option ? option.textContent.trim() : code;
    };

    const sync = () => {
        hidden.value = pairs.map((pair) => pair.from + ':' + pair.to).join('\n');
        emptyHint.hidden = pairs.length > 0;
    };

    const render = () => {
        list.querySelectorAll('[data-pair]').forEach((chip) => chip.remove());
        pairs.forEach((pair, index) => {
            const chip = document.createElement('span');
            chip.className = 'crm-chip crm-chip--cyan';
            chip.dataset.pair = '';
            chip.dataset.from = pair.from;
            chip.dataset.to = pair.to;

            const text = document.createElement('span');
            text.textContent = label(pair.from) + ' → ' + label(pair.to);
            chip.appendChild(text);

            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'btn btn-sm btn-ghost-danger p-0 ms-1';
            remove.dataset.transitionRemove = '';
            remove.setAttribute('aria-label', 'Убрать пару');
            remove.innerHTML = '<i class="ti ti-x"></i>';
            remove.addEventListener('click', () => {
                pairs.splice(index, 1);
                render();
            });
            chip.appendChild(remove);
            list.appendChild(chip);
        });
        sync();
    };

    // Обычный путь — перевод в следующую стадию: второй выбор делаем автоматически.
    from.addEventListener('change', () => {
        const next = from.options[from.selectedIndex + 1];
        if (next) to.value = next.value;
    });

    add.addEventListener('click', () => {
        const source = from.value;
        const target = to.value;
        if (!source || !target || source === target) {
            from.focus();
            return;
        }
        if (pairs.some((pair) => pair.from === source && pair.to === target)) return;
        pairs.push({ from: source, to: target });
        render();
    });

    render();
})();
</script>
@endsection
