@extends('layouts.tabler')
@section('title', $document->title.' — печать')

@section('content')
<div class="container py-4">
    <div class="d-print-none mb-3 d-flex gap-2">
        <button class="btn btn-primary" data-print><i class="ti ti-printer me-1"></i>{{ __('Печать / PDF') }}</button>
        <a class="btn btn-ghost-secondary" href="{{ route('documents.show', $document) }}">{{ __('Назад') }}</a>
    </div>

    <article class="print-document">
        <h1>{{ $document->title }}</h1>
        <p class="text-secondary">{{ $document->document_number }} · {{ $document->category?->name }}</p>

        <table class="table table-sm">
            <tbody>
                <tr><th>{{ __('Номер') }}</th><td>{{ $document->document_number }}</td></tr>
                <tr><th>{{ __('Рег. номер') }}</th><td>{{ $document->reg_number ?? '—' }}</td></tr>
                <tr><th>{{ __('Папка') }}</th><td>{{ $document->folder?->name ?? '—' }}</td></tr>
                <tr><th>{{ __('Теги') }}</th><td>{{ $document->tags->pluck('name')->implode(', ') ?: '—' }}</td></tr>
                <tr><th>{{ __('Автор') }}</th><td>{{ trim(($document->author?->last_name ?? '').' '.($document->author?->first_name ?? '')) ?: '—' }}</td></tr>
                <tr><th>{{ __('Статус') }}</th><td>{{ $document->status?->value }}</td></tr>
                <tr><th>{{ __('Клиент CRM') }}</th><td>{{ $document->crmClient?->name ?? '—' }}</td></tr>
                <tr><th>{{ __('Сделка CRM') }}</th><td>{{ $document->crmDeal?->title ?? '—' }}</td></tr>
                <tr><th>{{ __('Проект') }}</th><td>{{ $document->project?->name ?? '—' }}</td></tr>
            </tbody>
        </table>

        @if ($document->body)
            <div style="white-space: pre-wrap;">{{ strip_tags($document->body) }}</div>
        @endif
    </article>
</div>

<style nonce="{{ $cspNonce ?? '' }}">
@media print {
    .d-print-none { display: none !important; }
    .print-document { font-size: 11pt; }
}
</style>
@endsection