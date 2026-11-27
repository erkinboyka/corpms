@extends('layouts.tabler')
@section('workspace_layout', 'stream')

@section('title', __('Архив аудита'))

@section('content')
<div class="page-header d-print-none mb-3">
    <div class="row align-items-center g-2">
        <div class="col">
            <div class="crm-eyebrow">{{ __('Система') }}</div>
            <h1 class="page-title mt-1">{{ __('Архив аудита') }}</h1>
            <div class="text-secondary mt-1">{{ __('Неизменяемые снимки с хэш-цепочкой — только записи вашей компании') }}</div>
        </div>
        <div class="col-auto d-print-none">
            <a href="{{ route('audit.index') }}" class="btn btn-outline-secondary"><i class="ti ti-arrow-left me-1"></i>{{ __('Журнал действий') }}</a>
        </div>
    </div>
</div>

<div class="crm-metrics">
    <div class="crm-metric">
        <div class="crm-metric__label" style="color: var(--crm-success);"><i class="ti ti-packages"></i>{{ __('Батчей') }}</div>
        <div class="crm-metric__value">{{ $data['batches'] }}</div>
        <div class="crm-metric__hint">{{ __('с подписанным манифестом') }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label" style="color: var(--crm-info);"><i class="ti ti-history"></i>{{ __('Записей') }}</div>
        <div class="crm-metric__value">{{ $data['entries'] }}</div>
        <div class="crm-metric__hint">{{ __('в архиве компании') }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label" style="color: var(--crm-purple);"><i class="ti ti-hash"></i>{{ __('Голова цепочки') }}</div>
        <div class="crm-metric__value" style="font-size: .9rem; padding-top: 10px;">
            <code>{{ \Illuminate\Support\Str::limit($data['head_entry_hash'] ?: '—', 24) }}</code>
        </div>
        <div class="crm-metric__hint">{{ __('первая сохранившаяся запись') }}</div>
    </div>
    <div class="crm-metric">
        <div class="crm-metric__label" style="color: var(--crm-warning);"><i class="ti ti-shield-check"></i>{{ __('Манифест') }}</div>
        <div class="crm-metric__value" style="font-size: .9rem; padding-top: 10px;">
            <code>{{ \Illuminate\Support\Str::limit($data['latest_manifest_hash'] ?: '—', 24) }}</code>
        </div>
        <div class="crm-metric__hint">{{ __('последний батч') }}</div>
    </div>
</div>

<div class="card mb-3">
    <div class="card-header"><h3 class="card-title">{{ __('Батчи архива') }}</h3></div>
    <div class="table-responsive">
        <table class="table table-hover table-vcenter card-table mb-0 crm-thead-sticky">
            <thead>
                <tr>
                    <th scope="col">{{ __('Батч') }}</th>
                    <th scope="col">{{ __('Записей') }}</th>
                    <th scope="col">{{ __('До') }}</th>
                    <th scope="col">{{ __('Манифест') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($data['batches_preview'] as $batch)
                    <tr>
                        <td><code>{{ $batch['batch_key'] }}</code></td>
                        <td>{{ $batch['entry_count'] }}</td>
                        <td class="text-secondary crm-table-num">{{ $batch['to_created_at'] }}</td>
                        <td><code class="small">{{ $batch['manifest_hash'] }}</code></td>
                    </tr>
                @empty
                    <tr><td colspan="4">@include('partials.empty-state', ['icon' => 'archive', 'title' => __('Архив пуст'), 'text' => __('Записи появятся после переноса старых событий журнала.')])</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <h3 class="card-title">{{ __('Контрольный снимок для восстановления') }}</h3>
        <span class="text-secondary small ms-auto">{{ __('Сырые значения не отображаются') }}</span>
    </div>
    <div class="table-responsive">
        <table class="table table-hover table-vcenter card-table mb-0 crm-thead-sticky">
            <thead>
                <tr>
                    <th scope="col">ID</th>
                    <th scope="col">{{ __('Действие') }}</th>
                    <th scope="col">{{ __('Дата события') }}</th>
                    <th scope="col">{{ __('Батч') }}</th>
                    <th scope="col">{{ __('Хэш записи') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($data['preview'] as $entry)
                    <tr>
                        <td class="crm-table-num">#{{ $entry['audit_log_id'] }}</td>
                        <td><span class="crm-chip crm-chip--cyan" title="{{ $entry['action'] }}">{{ $entry['action'] }}</span></td>
                        <td class="text-secondary crm-table-num">{{ $entry['source_created_at'] }}</td>
                        <td><code class="small">{{ \Illuminate\Support\Str::limit($entry['batch_key'], 12) }}</code></td>
                        <td><code class="small">{{ \Illuminate\Support\Str::limit($entry['entry_hash'], 20) }}</code></td>
                    </tr>
                @empty
                    <tr><td colspan="5">@include('partials.empty-state', ['icon' => 'search', 'title' => __('Записей нет'), 'text' => __('В архиве вашей компании пока нет записей.')])</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
