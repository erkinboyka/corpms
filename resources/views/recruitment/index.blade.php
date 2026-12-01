@extends('layouts.tabler')
@section('title', __('Рекрутинг'))

@section('content')
<div class="page-header d-print-none mb-3">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('HR') }}</div>
            <h1 class="page-title mt-1">{{ __('Рекрутинг (ATS)') }}</h1>
        </div>
    </div>
</div>

<div class="row g-3">
    <div class="col-lg-6">
        <div class="crm-form__section">
            <h3>{{ __('Вакансии') }} ({{ $vacancies->count() }})</h3>
            @if (auth()->user()->employee && app(\App\Support\PermissionService::class)->check(auth()->user(), 'employees.manage'))
                <form method="post" action="{{ route('recruitment.vacancies.store') }}" class="crm-form__row mb-3" data-submit-guard>
                    @csrf
                    <div class="crm-form__field"><input type="text" name="title" class="form-control" placeholder="{{ __('Название вакансии') }}" required></div>
                    <div class="crm-form__field d-flex align-items-end"><button class="btn btn-primary w-100 justify-content-center"><i class="ti ti-plus me-1"></i></button></div>
                </form>
            @endif
            <div class="crm-queue">
                @forelse ($vacancies as $v)
                    <div class="crm-queue__item" style="--c: var(--crm-info);">
                        <div class="crm-queue__body">
                            <div class="crm-queue__title">{{ $v->title }}</div>
                            <div class="crm-queue__sub">{{ $v->status }} · {{ $v->candidates_count }} {{ __('канд.') }}</div>
                        </div>
                    </div>
                @empty
                    <div class="crm-queue__sub">{{ __('Вакансий нет') }}</div>
                @endforelse
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="crm-form__section">
            <h3>{{ __('Кандидаты') }} ({{ $candidates->count() }})</h3>
            @if (auth()->user()->employee && app(\App\Support\PermissionService::class)->check(auth()->user(), 'employees.manage'))
                <form method="post" action="{{ route('recruitment.candidates.store') }}" class="crm-form__row mb-3" data-submit-guard>
                    @csrf
                    <div class="crm-form__field"><input type="text" name="first_name" class="form-control" placeholder="{{ __('Имя') }}" required></div>
                    <div class="crm-form__field"><input type="text" name="last_name" class="form-control" placeholder="{{ __('Фамилия') }}" required></div>
                    <div class="crm-form__field d-flex align-items-end"><button class="btn btn-primary w-100 justify-content-center"><i class="ti ti-plus me-1"></i></button></div>
                </form>
            @endif
            <div class="crm-queue">
                @forelse ($candidates as $c)
                    <div class="crm-queue__item" style="--c: var(--crm-success);">
                        <div class="crm-queue__body">
                            <div class="crm-queue__title">{{ $c->last_name }} {{ $c->first_name }}</div>
                            <div class="crm-queue__sub">{{ $c->status }}@if($c->vacancy) · {{ $c->vacancy->title }}@endif</div>
                        </div>
                        @if ($c->status !== 'hired' && auth()->user()->employee && app(\App\Support\PermissionService::class)->check(auth()->user(), 'employees.manage'))
                            <form method="post" action="{{ route('recruitment.candidates.hire', $c) }}" data-submit-guard>
                                @csrf
                                <button class="btn btn-sm btn-success">{{ __('Нанять') }}</button>
                            </form>
                        @endif
                    </div>
                @empty
                    <div class="crm-queue__sub">{{ __('Кандидатов нет') }}</div>
                @endforelse
            </div>
        </div>
    </div>
</div>
@endsection