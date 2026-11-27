@if ($bumiBriefing instanceof \App\Domains\Ai\DTO\BumiBriefing)
    <section class="bm-home__panel bm-briefing {{ $bumiBriefing->urgent() ? 'bm-briefing--busy' : 'bm-briefing--calm' }}"
             aria-labelledby="bumi-briefing-title">
        <div class="bm-briefing__head">
            @include('partials.bumi-face', [
                'mood' => $bumiBriefing->mood->value,
                'reason' => $bumiBriefing->reason,
                'class' => 'bm-briefing__face',
            ])
            <div class="bm-briefing__copy">
                <p class="bm-briefing__eyebrow">{{ __('Bumi · брифинг') }}</p>
                <h2 id="bumi-briefing-title">{{ $bumiBriefing->line }}</h2>
                <p class="bm-briefing__summary">{{ $bumiBriefing->summary }}</p>
                @if ($bumiBriefing->topContributor !== null && $allowed('audit.view@company'))
                    <p class="bm-briefing__contributor">
                        <i class="ti ti-award" aria-hidden="true"></i>
                        {{ __('Самый активный:') }}
                        <a href="{{ $bumiBriefing->topContributor['url'] }}">{{ $bumiBriefing->topContributor['name'] }}</a>
                        · {{ $bumiBriefing->topContributor['count'] }} {{ __('действий') }}
                    </p>
                @endif
            </div>
            @if ($allowed('analytics.ai.use'))
                <a class="bm-home__link bm-briefing__ask" href="{{ route('ai.index') }}">
                    {{ __('Спросить Bumi') }} <i class="ti ti-arrow-up-right" aria-hidden="true"></i>
                </a>
            @endif
        </div>

        @if ($bumiBriefing->urgent())
            <ol class="bm-briefing__list">
                @foreach ($bumiBriefing->items as $index => $item)
                    <li class="bm-briefing__item bm-briefing__item--{{ $item['tone'] }}">
                        <a href="{{ $item['url'] }}">
                            <span class="bm-briefing__step" aria-hidden="true">{{ str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT) }}</span>
                            <span class="bm-briefing__icon"><i class="ti ti-{{ $item['icon'] }}" aria-hidden="true"></i></span>
                            <span class="bm-briefing__body">
                                <strong>{{ $item['label'] }}</strong>
                                <small>{{ $item['hint'] }}</small>
                            </span>
                            <span class="bm-briefing__value">{{ $item['value'] }}</span>
                            <i class="ti ti-arrow-up-right" aria-hidden="true"></i>
                        </a>
                        @if ($item['reason'] !== '')
                            <p class="bm-briefing__reason">
                                <i class="ti ti-info-circle" aria-hidden="true"></i>{{ $item['reason'] }}
                            </p>
                        @endif
                        @if (is_array($item['action']))
                            <div class="bm-briefing__action-row">
                                <span class="bm-briefing__confidence">
                                    {{ $bumiBriefing->confidenceLabel() }} · {{ (int) round($item['confidence'] * 100) }}%
                                </span>
                                {{-- Bumi не меняет данные: действие ведёт в существующий approval-контур раздела. --}}
                                <a class="bm-briefing__action" href="{{ $item['action']['url'] }}">
                                    {{ $item['action']['label'] }} <i class="ti ti-arrow-right" aria-hidden="true"></i>
                                </a>
                            </div>
                        @endif
                    </li>
                @endforeach
            </ol>
        @else
            <p class="bm-briefing__calm-line">
                <i class="ti ti-shield-check" aria-hidden="true"></i>
                {{ __('Ничего срочного не нашёл. При желании разберём метрики или задачи.') }}
            </p>
        @endif

        @if ($bumiBriefing->explanation !== '')
            <p class="bm-briefing__explanation">
                <i class="ti ti-shield-check" aria-hidden="true"></i>{{ $bumiBriefing->explanation }}
            </p>
        @endif
    </section>
@endif
