@extends('layouts.tabler')
@section('title', __('Пакет импорта'))
@section('content')
<div class="container-xl py-4 lms-page">
  <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <a href="{{ route('lms.interop.imports.index') }}" class="btn btn-sm btn-ghost-secondary">
      <i class="ti ti-arrow-left me-1"></i>{{ __('К списку пакетов') }}
    </a>
    <span class="text-secondary">#{{ $package->id }}</span>
  </div>

  <x-page-header :eyebrow="__('Обучение')" :title="$package->course?->title ?? __('Курс удалён')"
                 :subtitle="__('Метаданные импорта и связанные xAPI-события')" />

  <div class="row g-3">
    <div class="col-lg-6">
      <section class="card">
        <div class="card-header"><h2 class="card-title mb-0"><i class="ti ti-file-description me-2"></i>{{ __('Манифест') }}</h2></div>
        <div class="card-body">
          <dl class="row mb-0">
            <dt class="col-sm-4">{{ __('Точка входа') }}</dt><dd class="col-sm-8"><code>{{ $package->entry_url }}</code></dd>
            <dt class="col-sm-4">{{ __('Версия') }}</dt><dd class="col-sm-8">{{ $package->version ?: '—' }}</dd>
            <dt class="col-sm-4">{{ __('Путь манифеста') }}</dt><dd class="col-sm-8"><code>{{ $package->manifest_path }}</code></dd>
            <dt class="col-sm-4">{{ __('Курс') }}</dt>
            <dd class="col-sm-8">
              @if ($package->course)
                <a href="{{ route('lms.courses.show', $package->course) }}">{{ $package->course->title }}</a>
              @else
                —
              @endif
            </dd>
          </dl>
        </div>
      </section>
    </div>
    <div class="col-lg-6">
      <section class="card">
        <div class="card-header"><h2 class="card-title mb-0"><i class="ti ti-list me-2"></i>{{ __('Уроки пакета') }}</h2></div>
        <div class="list-group list-group-flush">
          @forelse ($lessons as $lesson)
            <div class="list-group-item d-flex align-items-center gap-2">
              <span class="lms-lesson-row__num">{{ $lesson->sort_order }}</span>
              <a href="{{ route('lms.lessons.show', $lesson) }}">{{ $lesson->title }}</a>
            </div>
          @empty
            <div class="list-group-item text-secondary">{{ __('Уроков нет') }}</div>
          @endforelse
        </div>
      </section>
    </div>
  </div>

  <section class="card mt-3">
    <div class="card-header"><h2 class="card-title mb-0"><i class="ti ti-activity me-2"></i>{{ __('xAPI-высказывания') }}</h2></div>
    <div class="table-responsive">
      <table class="table table-sm table-vcenter">
        <thead><tr><th>ID</th><th>{{ __('Сотрудник') }}</th><th>{{ __('Глагол') }}</th><th>{{ __('Отправлено') }}</th></tr></thead>
        <tbody>
        @forelse ($statements as $statement)
          <tr>
            <td><code>{{ $statement->statement_uuid }}</code></td>
            <td>{{ $statement->employee?->employee_no ?? '—' }}</td>
            <td>{{ $statement->verb }}</td>
            <td>{{ $statement->sent_at?->format('d.m.Y H:i') ?? __('не отправлено') }}</td>
          </tr>
        @empty
          <tr><td colspan="4" class="text-center text-secondary">{{ __('Событий пока нет') }}</td></tr>
        @endforelse
        </tbody>
      </table>
    </div>
  </section>
</div>
@endsection
