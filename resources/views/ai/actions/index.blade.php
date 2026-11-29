@extends('layouts.tabler', ['title' => __('Планы действий ИИ')])

@section('content')
    <div class="page-header d-print-none">
        <div class="container-xl">
            <div class="row g-2 align-items-center">
                <div class="col">
                    <h2 class="page-title">{{ __('Планы действий ИИ') }}</h2>
                    <div class="text-muted mt-1">{{ __('Только согласованные безопасные действия исполняются в фоне') }}</div>
                </div>
            </div>
        </div>
    </div>
    <div class="page-body">
        <div class="container-xl">
            @if (session('status'))
                <div class="alert alert-info">{{ session('status') }}</div>
            @endif
            <div class="card">
                <div class="table-responsive">
                    <table class="table table-vcenter card-table">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>{{ __('Создатель') }}</th>
                                <th>{{ __('Шаги') }}</th>
                                <th>{{ __('Статус') }}</th>
                                <th>{{ __('Создан') }}</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($plans as $plan)
                                <tr>
                                    <td><a href="{{ route('ai.actions.show', $plan) }}">#{{ $plan->id }}</a></td>
                                    <td>{{ $plan->author?->name ?? '—' }}</td>
                                    <td>{{ $plan->steps->count() }}</td>
                                    <td><span class="badge bg-azure">{{ $plan->status->value }}</span></td>
                                    <td>{{ $plan->created_at?->format('d.m.Y H:i') }}</td>
                                    <td><a href="{{ route('ai.actions.show', $plan) }}">{{ __('Открыть') }}</a></td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="text-muted">{{ __('Планов пока нет') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
@endsection
