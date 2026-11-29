@extends('layouts.tabler')
@section('title', __('План действий Bumi'))
@section('content')
<div class="container-xl py-4">
  <div class="row justify-content-center">
    <div class="col-lg-10">
      <div class="card">
        <div class="card-header d-flex align-items-center justify-content-between gap-2">
          <div>
            <h3 class="card-title mb-0">{{ __('План действий Bumi') }} #{{ $plan->id }}</h3>
            <div class="text-secondary small">{{ $plan->summary ?: __('Черновик без названия') }}</div>
          </div>
          <span class="badge bg-secondary">{{ $plan->status->label() }}</span>
        </div>
        <div class="card-body">
          @if($plan->question)
            <p class="text-secondary">{{ $plan->question }}</p>
          @endif
          @if($plan->expires_at)
            <p class="small text-secondary">{{ __('Срок согласования') }}: {{ $plan->expires_at->format('d.m.Y H:i') }}</p>
          @endif

          <div class="table-responsive">
            <table class="table table-sm align-middle">
              <thead><tr>
                <th>{{ __('Шаг') }}</th><th>{{ __('Действие') }}</th><th>{{ __('Параметры') }}</th>
                <th>{{ __('Статус') }}</th><th>{{ __('Попытки') }}</th>
              </tr></thead>
              <tbody>
              @foreach($steps as $step)
                <tr>
                  <td>#{{ $step['id'] }}</td>
                  <td><code>{{ $step['tool'] }}</code></td>
                  <td><pre class="mb-0 small">{{ json_encode($step['args'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) }}</pre></td>
                  <td>{{ $step['status_label'] }}@if($step['error'] !== '')<div class="small text-danger">{{ $step['error'] }}</div>@endif</td>
                  <td>{{ $step['attempts'] }}/{{ $step['max_attempts'] }}
                    @if($step['status'] === $failedStatus && ! $isAuthor && $canApprove)
                      <form method="post" action="{{ route('ai.actions.steps.retry', $step['id']) }}" class="mt-1">
                        @csrf<button class="btn btn-sm btn-outline-primary" type="submit">{{ __('Повторить') }}</button>
                      </form>
                    @endif
                  </td>
                </tr>
              @endforeach
              </tbody>
            </table>
          </div>

          <p class="small text-secondary">{{ __('Черновик не меняет данные компании. Задача создаётся только после согласования другим сотрудником и повторной проверки прав.') }}</p>

          <div class="d-flex flex-wrap gap-2">
            @if($isAuthor && $planStatus === $draftStatus)
              <form method="post" action="{{ route('ai.actions.submit', $plan) }}">
                @csrf<button class="btn btn-primary" type="submit"><i class="ti ti-send" aria-hidden="true"></i> {{ __('Отправить на согласование') }}</button>
              </form>
            @endif
            @if($canApprove && $planStatus === $pendingStatus)
              <form method="post" action="{{ route('ai.actions.approve', $plan) }}" class="d-flex align-items-center gap-2">
                @csrf
                <label class="visually-hidden" for="ai-approve-reason">{{ __('Комментарий') }}</label>
                <input id="ai-approve-reason" name="reason" class="form-control" maxlength="500" placeholder="{{ __('Комментарий (необязательно)') }}">
                <button class="btn btn-success" type="submit"><i class="ti ti-check" aria-hidden="true"></i> {{ __('Согласовать') }}</button>
              </form>
            @endif
            @if($canApprove && in_array($plan->status->value, ['draft', 'pending', 'failed'], true))
              <form method="post" action="{{ route('ai.actions.reject', $plan) }}" class="d-flex align-items-center gap-2">
                @csrf
                <label class="visually-hidden" for="ai-reject-reason">{{ __('Причина отказа') }}</label>
                <input id="ai-reject-reason" name="reason" class="form-control" maxlength="500" placeholder="{{ __('Причина отказа') }}">
                <button class="btn btn-outline-danger" type="submit">{{ __('Отклонить') }}</button>
              </form>
            @endif
            @if($isAuthor && ! in_array($plan->status->value, ['completed', 'rejected', 'cancelled', 'expired'], true))
              <form method="post" action="{{ route('ai.actions.cancel', $plan) }}">
                @csrf<button class="btn btn-outline-secondary" type="submit">{{ __('Отменить') }}</button>
              </form>
            @endif
          </div>
        </div>
      </div>
    </div>
  </div>
</div>
@endsection
