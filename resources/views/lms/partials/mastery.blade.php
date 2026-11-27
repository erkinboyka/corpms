{{-- Блок оценки освоения: данные приходят с lms.interop.mastery.* через lms-mastery.js. --}}
@php
    $masteryCourse = $course ?? null;
    $masteryEnrollment = $enrollment ?? null;
    $masteryUser = auth()->user();
    $masteryCanJoin = $masteryUser !== null
        && app(\App\Support\PermissionService::class)->check($masteryUser, 'lms.join');
@endphp
@if ($masteryCourse && $masteryCanJoin)
  <div class="card lms-side-card mt-3" data-lms-mastery
       data-mastery-url="{{ route('lms.interop.mastery.show', $masteryCourse) }}"
       data-mastery-action="{{ route('lms.interop.mastery.recalculate', $masteryCourse) }}">
    <div class="card-header">
      <h2 class="card-title mb-0"><i class="ti ti-brain me-2"></i>{{ __('Мастерство Bumi') }}</h2>
    </div>
    <div class="card-body">
      @if (! $masteryEnrollment)
        <p class="text-secondary mb-0">{{ __('Запишитесь на курс — Bumi оценит освоение после обязательных уроков.') }}</p>
      @else
        <div class="lms-ring lms-ring--small mx-auto" style="--lms-progress: 0%">
          <span data-mastery-score>—</span>
        </div>
        <div class="text-secondary text-center mt-3" data-mastery-label>{{ __('Оценка ещё не рассчитана') }}</div>
        <div class="text-secondary text-center small mt-1" data-mastery-detail></div>
        <button type="button" class="btn btn-sm btn-outline-primary w-100 mt-3" data-mastery-recalc>
          <i class="ti ti-refresh me-1"></i>{{ __('Оценить с Bumi') }}
        </button>
      @endif
    </div>
  </div>
  @push('scripts')
    <script src="/assets/js/lms-mastery.js?v1" defer></script>
  @endpush
@endif
