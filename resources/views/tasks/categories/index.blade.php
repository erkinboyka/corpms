@extends('layouts.tabler')
@section('workspace_layout', 'directory')

@section('title', __('Категории задач'))

@section('content')
<div class="page-header d-print-none mb-3">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Задачи') }}</div>
            <h1 class="page-title mt-1">{{ __('Категории задач') }}</h1>
            <div class="text-secondary mt-1">{{ __('Справочник компании') }} · {{ $categories->count() }}</div>
        </div>
        <div class="col-auto d-print-none">
            <a class="btn btn-ghost-secondary" href="{{ route('tasks.index') }}"><i class="ti ti-arrow-left me-1"></i>{{ __('К задачам') }}</a>
            @if ($canManage)
                <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#newTaskCategory">
                    <i class="ti ti-plus me-1"></i>{{ __('Новая категория') }}
                </button>
            @endif
        </div>
    </div>
</div>

<div class="card">
    <div class="table-responsive">
        <table data-record-key="0" class="table table-hover table-vcenter card-table">
            <thead>
                <tr>
                    <th scope="col">{{ __('Название') }}</th>
                    <th scope="col">{{ __('Цвет') }}</th>
                    <th scope="col">{{ __('Описание') }}</th>
                    <th scope="col" class="text-center">{{ __('Задач') }}</th>
                    @if ($canManage)<th scope="col" class="text-end">{{ __('Действия') }}</th>@endif
                </tr>
            </thead>
            <tbody>
                @forelse ($categories as $category)
                    <tr>
                        <td><div class="crm-table__main">{{ $category->name }}</div></td>
                        <td><span class="crm-chip">{{ $category->color ?? '—' }}</span></td>
                        <td class="text-secondary">{{ filled($category->description) ? $category->description : '—' }}</td>
                        <td class="text-center">{{ $category->tasks()->count() }}</td>
                        @if ($canManage)
                            <td class="text-end">
                                <button class="btn btn-sm btn-ghost-secondary" data-bs-toggle="modal" data-bs-target="#editTaskCategory-{{ $category->id }}" title="{{ __('Изменить') }}">
                                    <i class="ti ti-pencil"></i>
                                </button>
                                <form method="post" action="{{ route('tasks.categories.destroy', $category) }}" class="d-inline" data-confirm="{{ __('Удалить категорию') }} «{{ $category->name }}»?" data-confirm-danger="1">
                                    @csrf @method('DELETE')
                                    <button class="btn btn-sm btn-ghost-danger" title="{{ __('Удалить') }}"><i class="ti ti-trash"></i></button>
                                </form>
                            </td>
                        @endif
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $canManage ? 5 : 4 }}">
                            @include('partials.empty-state', [
                                'icon' => 'category',
                                'title' => __('Категорий нет'),
                                'text' => __('Создайте категории, чтобы группировать задачи.'),
                            ])
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

@if ($canManage)
    <div class="modal fade" id="newTaskCategory" tabindex="-1" role="dialog" aria-hidden="true">
        <div class="modal-dialog" role="document">
            <form class="modal-content" method="post" action="{{ route('tasks.categories.store') }}" data-submit-guard>
                @csrf
                <div class="modal-header"><h5 class="modal-title">{{ __('Новая категория') }}</h5></div>
                <div class="modal-body">
                    <div class="crm-form__field">
                        <label class="form-label" for="tc-name">{{ __('Название') }}<span class="req">*</span></label>
                        <input type="text" id="tc-name" name="name" class="form-control" value="{{ old('name') }}" maxlength="120" required>
                    </div>
                    <div class="crm-form__field">
                        <label class="form-label" for="tc-color">{{ __('Цвет') }} (#RRGGBB)</label>
                        <input type="text" id="tc-color" name="color" class="form-control" value="{{ old('color') }}" maxlength="7" placeholder="#2563eb">
                    </div>
                    <div class="crm-form__field mb-0">
                        <label class="form-label" for="tc-description">{{ __('Описание') }}</label>
                        <input type="text" id="tc-description" name="description" class="form-control" value="{{ old('description') }}" maxlength="255">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Отмена') }}</button>
                    <button type="submit" class="btn btn-primary">{{ __('Создать') }}</button>
                </div>
            </form>
        </div>
    </div>

    @foreach ($categories as $category)
        <div class="modal fade" id="editTaskCategory-{{ $category->id }}" tabindex="-1" role="dialog" aria-hidden="true">
            <div class="modal-dialog" role="document">
                <form class="modal-content" method="post" action="{{ route('tasks.categories.update', $category) }}" data-submit-guard>
                    @csrf @method('PATCH')
                    <div class="modal-header"><h5 class="modal-title">{{ __('Категория') }} «{{ $category->name }}»</h5></div>
                    <div class="modal-body">
                        <div class="crm-form__field">
                            <label class="form-label" for="tce-name-{{ $category->id }}">{{ __('Название') }}<span class="req">*</span></label>
                            <input type="text" id="tce-name-{{ $category->id }}" name="name" class="form-control" value="{{ old('name', $category->name) }}" maxlength="120" required>
                        </div>
                        <div class="crm-form__field">
                            <label class="form-label" for="tce-color-{{ $category->id }}">{{ __('Цвет') }} (#RRGGBB)</label>
                            <input type="text" id="tce-color-{{ $category->id }}" name="color" class="form-control" value="{{ old('color', $category->color) }}" maxlength="7" placeholder="#2563eb">
                        </div>
                        <div class="crm-form__field mb-0">
                            <label class="form-label" for="tce-description-{{ $category->id }}">{{ __('Описание') }}</label>
                            <input type="text" id="tce-description-{{ $category->id }}" name="description" class="form-control" value="{{ old('description', $category->description) }}" maxlength="255">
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
@endif
@endsection
