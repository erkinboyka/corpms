@extends('layouts.tabler')
@section('title', __('Performance Management'))

@section('content')
<div class="page-header d-print-none mb-3">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('HR') }}</div>
            <h1 class="page-title mt-1">{{ __('Performance Management') }}</h1>
        </div>
    </div>
</div>

<div class="row g-3">
    <div class="col-lg-6">
        <div class="crm-form__section">
            <h3>{{ __('Цели') }} ({{ $goals->count() }})</h3>
            @if (app(\App\Support\PermissionService::class)->check(auth()->user(), 'employees.manage'))
                <form method="post" action="{{ route('performance.goals.store') }}" class="crm-form__row mb-3" data-submit-guard>
                    @csrf
                    <div class="crm-form__field">
                        <select name="employee_id" class="form-select" required>
                            <option value="">{{ __('Сотрудник') }}</option>
                            @foreach ($employees as $e)
                                <option value="{{ $e->id }}">{{ $e->last_name }} {{ $e->first_name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="crm-form__field"><input type="text" name="title" class="form-control" placeholder="{{ __('Цель') }}" required></div>
                    <div class="crm-form__field d-flex align-items-end"><button class="btn btn-primary w-100 justify-content-center"><i class="ti ti-plus me-1"></i></button></div>
                </form>
            @endif
            <div class="crm-queue">
                @forelse ($goals as $g)
                    <div class="crm-queue__item" style="--c: var(--crm-info);">
                        <div class="crm-queue__body">
                            <div class="crm-queue__title">{{ $g->title }}</div>
                            <div class="crm-queue__sub">{{ $g->employee?->last_name }} · {{ $g->status }}@if($g->due_date) · {{ $g->due_date->format('d.m.Y') }}@endif</div>
                        </div>
                    </div>
                @empty
                    <div class="crm-queue__sub">{{ __('Целей нет') }}</div>
                @endforelse
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="crm-form__section">
            <h3>{{ __('Reviews') }} ({{ $reviews->count() }})</h3>
            @if (app(\App\Support\PermissionService::class)->check(auth()->user(), 'employees.manage'))
                <form method="post" action="{{ route('performance.reviews.store') }}" class="crm-form__row mb-3" data-submit-guard>
                    @csrf
                    <div class="crm-form__field">
                        <select name="employee_id" class="form-select" required>
                            <option value="">{{ __('Сотрудник') }}</option>
                            @foreach ($employees as $e)
                                <option value="{{ $e->id }}">{{ $e->last_name }} {{ $e->first_name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="crm-form__field"><input type="text" name="period" class="form-control" placeholder="{{ __('Период (2026-Q4)') }}" required></div>
                    <div class="crm-form__field"><input type="number" name="rating" class="form-control" min="1" max="5" placeholder="{{ __('Оценка 1-5') }}"></div>
                    <div class="crm-form__field d-flex align-items-end"><button class="btn btn-primary w-100 justify-content-center"><i class="ti ti-plus me-1"></i></button></div>
                </form>
            @endif
            <div class="crm-queue">
                @forelse ($reviews as $r)
                    <div class="crm-queue__item" style="--c: var(--crm-success);">
                        <div class="crm-queue__body">
                            <div class="crm-queue__title">{{ $r->employee?->last_name }} {{ $r->employee?->first_name }}</div>
                            <div class="crm-queue__sub">{{ $r->period }} · {{ $r->rating ?? '—' }} · {{ $r->status }}</div>
                        </div>
                    </div>
                @empty
                    <div class="crm-queue__sub">{{ __('Reviews нет') }}</div>
                @endforelse
            </div>
        </div>
    </div>
</div>
@endsection