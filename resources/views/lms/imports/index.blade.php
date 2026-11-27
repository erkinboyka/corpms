@extends('layouts.tabler')
@section('title', __('Импорт учебных пакетов'))
@section('content')
<div class="container-xl py-4 lms-page">
  <x-page-header :eyebrow="__('Обучение')" :title="__('Импорт SCORM / CAPTIVATE')"
                 :subtitle="__('Пакеты попадают только в текущую компанию; Bumi видит новые уроки сразу после импорта')" />

  <div class="card mb-3">
    <div class="card-body">
      <form method="post" action="{{ route('lms.interop.imports.run') }}" enctype="multipart/form-data" class="row g-3" data-lms-import-form>
        @csrf
        <div class="col-md-3">
          <label class="form-label" for="lms-import-type">{{ __('Формат') }}</label>
          <select id="lms-import-type" name="type" class="form-select" data-lms-import-type>
            <option value="scorm" @selected(old('type') === 'scorm')>SCORM (imsmanifest.xml / zip)</option>
            <option value="captivate" @selected(old('type') === 'captivate')>CAPTIVATE (project.xml / imsmanifest.xml / zip)</option>
          </select>
        </div>
        <div class="col-md-3">
          <label class="form-label" for="lms-import-course">{{ __('Курс назначения') }}</label>
          <select id="lms-import-course" name="course_id" class="form-select">
            <option value="">{{ __('Создать новый курс') }}</option>
            @foreach ($courses as $course)
              <option value="{{ $course->id }}" @selected((string) old('course_id') === (string) $course->id)>{{ $course->title }}</option>
            @endforeach
          </select>
        </div>
        <div class="col-md-5">
          <label class="form-label" for="lms-import-file">{{ __('Файл манифеста или архив') }}</label>
          <input type="file" id="lms-import-file" name="file" class="form-control" accept=".xml,.zip" required
                 data-lms-import-file data-max-scorm="{{ $scormMaxMb }}" data-max-captivate="{{ $captivateMaxMb }}">
          <div class="form-text" data-lms-import-hint>
            {{ __('Лимит') }}: SCORM — {{ $scormMaxMb }} {{ __('МБ') }}, CAPTIVATE — {{ $captivateMaxMb }} {{ __('МБ') }}.
          </div>
        </div>
        <div class="col-md-1 d-flex align-items-end">
          <button class="btn btn-primary w-100" type="submit" data-lms-import-submit>{{ __('Импорт') }}</button>
        </div>
      </form>
    </div>
  </div>

  <div class="card">
    <div class="card-header"><h2 class="card-title mb-0"><i class="ti ti-package me-2"></i>{{ __('Импортированные пакеты') }}</h2></div>
    <div class="table-responsive">
      <table class="table table-vcenter">
        <thead><tr><th>ID</th><th>{{ __('Курс') }}</th><th>{{ __('Формат') }}</th><th>{{ __('Версия') }}</th><th>{{ __('Точка входа') }}</th><th></th></tr></thead>
        <tbody>
        @forelse ($packages as $package)
          <tr>
            <td>{{ $package->id }}</td>
            <td>{{ $package->course?->title ?? '—' }}</td>
            <td>{{ str_starts_with((string) $package->manifest_path, 'lms/scorm/captivate-') ? 'CAPTIVATE' : 'SCORM' }}</td>
            <td>{{ $package->version ?: '—' }}</td>
            <td><code>{{ $package->entry_url }}</code></td>
            <td><a class="btn btn-sm btn-outline-secondary" href="{{ route('lms.interop.imports.show', $package) }}">{{ __('Открыть') }}</a></td>
          </tr>
        @empty
          <tr><td colspan="6" class="text-center text-secondary">{{ __('Пакетов пока нет') }}</td></tr>
        @endforelse
        </tbody>
      </table>
    </div>
  </div>
</div>
@push('scripts')
  <script src="/assets/js/lms-import.js?v1" defer></script>
@endpush
@endsection
