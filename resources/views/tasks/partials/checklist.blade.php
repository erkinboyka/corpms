{{-- Чек-лист задачи. Ожидает: $task, $items, $canMutate. --}}
@php
    $canMutate = $canMutate ?? false;
    $total = $items->count();
    $done = $items->filter(static fn ($item): bool => (bool) $item->is_done)->count();
@endphp
<div class="card mb-3" id="task-checklist">
    <div class="card-header">
        <h2 class="card-title bm-section-title"><i class="ti ti-list-check me-1"></i>{{ __('Чек-лист') }}</h2>
        <span class="crm-chip crm-chip--cyan ms-auto">{{ $done }} / {{ $total }}</span>
    </div>
    <div class="card-body py-2">
        @if ($total > 0)
            <div class="table-responsive">
                <table data-record-key="0" class="table table-sm table-vcenter mb-3">
                    <thead>
                        <tr>
                            <th scope="col" class="text-center" style="width: 1%;">{{ __('Готово') }}</th>
                            <th scope="col">{{ __('Шаг') }}</th>
                            <th scope="col">{{ __('Выполнено') }}</th>
                            @if ($canMutate)<th scope="col" class="text-end">{{ __('Действия') }}</th>@endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($items as $item)
                            <tr>
                                <td class="text-center">
                                    @if ($canMutate)
                                        <form method="post" action="{{ route('tasks.checklist.toggle', $item) }}" class="d-inline-flex align-items-center gap-1">
                                            @csrf @method('PATCH')
                                            <input type="hidden" name="is_done" value="0">
                                            <input type="checkbox" id="chk-{{ $item->id }}" name="is_done" value="1" @checked($item->is_done)>
                                            <button class="btn btn-sm btn-ghost-secondary" title="{{ __('Сохранить') }}"><i class="ti ti-device-floppy"></i></button>
                                        </form>
                                    @else
                                        <i class="ti ti-{{ $item->is_done ? 'circle-check text-success' : 'circle text-secondary' }}"></i>
                                    @endif
                                </td>
                                <td class="{{ $item->is_done ? 'text-secondary text-decoration-line-through' : '' }}">{{ $item->title }}</td>
                                <td class="text-secondary text-nowrap">
                                    {{ $item->completed_at?->format('d.m.Y H:i') ?? '—' }}
                                    @if ($item->completedBy !== null)<span class="d-none d-sm-inline"> · {{ $item->completedBy->last_name }} {{ $item->completedBy->first_name }}</span>@endif
                                </td>
                                @if ($canMutate)
                                    <td class="text-end">
                                        <form method="post" action="{{ route('tasks.checklist.destroy', $item) }}" data-confirm="{{ __('Удалить шаг') }} «{{ $item->title }}»?" data-confirm-danger="1">
                                            @csrf @method('DELETE')
                                            <button class="btn btn-sm btn-ghost-danger" title="{{ __('Удалить') }}"><i class="ti ti-trash"></i></button>
                                        </form>
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <div class="text-secondary mb-3">{{ __('Шагов пока нет') }}</div>
        @endif

        @if ($canMutate)
            <form method="post" action="{{ route('tasks.checklist.store', $task) }}" class="crm-form__row mb-0">
                @csrf
                <div class="crm-form__field">
                    <label class="form-label" for="chk-title">{{ __('Новый шаг') }}<span class="req">*</span></label>
                    <input type="text" id="chk-title" name="title" class="form-control" value="{{ old('title') }}" maxlength="200" placeholder="{{ __('Что нужно сделать') }}" required>
                </div>
                <div class="crm-form__field">
                    <label class="form-label" for="chk-order">{{ __('Порядок') }}</label>
                    <input type="number" id="chk-order" name="sort_order" class="form-control" min="1" value="{{ old('sort_order') }}" placeholder="{{ __('следующий') }}">
                </div>
                <div class="crm-form__field d-flex align-items-end">
                    <button class="btn btn-outline-primary w-100 justify-content-center"><i class="ti ti-plus me-1"></i>{{ __('Добавить') }}</button>
                </div>
            </form>
        @endif
    </div>
</div>
