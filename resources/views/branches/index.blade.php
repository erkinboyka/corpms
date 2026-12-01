@extends('layouts.tabler')
@section('title', __('Филиалы'))

@section('content')
<div class="page-header d-print-none mb-3">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Компания') }}</div>
            <h1 class="page-title mt-1">{{ __('Филиалы / юрлица') }}</h1>
        </div>
    </div>
</div>

<div class="crm-form__section mb-3">
    <form method="post" action="{{ route('branches.store') }}" class="crm-form__row" data-submit-guard>
        @csrf
        <div class="crm-form__field"><input type="text" name="code" class="form-control" placeholder="{{ __('Код') }}" required></div>
        <div class="crm-form__field"><input type="text" name="name" class="form-control" placeholder="{{ __('Название') }}" required></div>
        <div class="crm-form__field"><input type="text" name="address" class="form-control" placeholder="{{ __('Адрес') }}"></div>
        <div class="crm-form__field d-flex align-items-end"><button class="btn btn-primary w-100 justify-content-center"><i class="ti ti-plus me-1"></i>{{ __('Добавить') }}</button></div>
    </form>
</div>

<div class="crm-form__section">
    <div class="table-responsive">
        <table class="table table-vcenter card-table">
            <thead><tr><th>{{ __('Код') }}</th><th>{{ __('Название') }}</th><th>{{ __('Адрес') }}</th><th>{{ __('Статус') }}</th></tr></thead>
            <tbody>
                @forelse ($branches as $b)
                    <tr>
                        <td><code>{{ $b->code }}</code></td>
                        <td>{{ $b->name }}</td>
                        <td>{{ $b->address ?? '—' }}</td>
                        <td>{{ $b->is_active ? __('активен') : __('неактивен') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="text-secondary">{{ __('Филиалов нет') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection