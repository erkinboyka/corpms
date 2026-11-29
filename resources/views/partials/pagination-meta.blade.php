{{-- Постраничная навигация для отчётов, где пагинатор уже развёрнут в массив $meta. --}}
@php
    $pgCurrent = max(1, (int) ($meta['current_page'] ?? 1));
    $pgLast = max(1, (int) ($meta['last_page'] ?? 1));
    $pgUrl = static fn (int $page): string => request()->fullUrlWithQuery(['page' => $page]);

    $pgPages = [];
    foreach ([$pgCurrent - 1, $pgCurrent, $pgCurrent + 1] as $pg) {
        if ($pg >= 1 && $pg <= $pgLast) {
            $pgPages[$pg] = $pg;
        }
    }
    if (! isset($pgPages[1])) {
        $pgPages = [1 => 1] + $pgPages;
    }
    if (! isset($pgPages[$pgLast])) {
        $pgPages[$pgLast] = $pgLast;
    }
    ksort($pgPages);
@endphp

@if ($pgLast > 1)
    <nav aria-label="{{ __('Постраничная навигация') }}" class="mt-2">
        <ul class="pagination m-0">
            @if ($pgCurrent <= 1)
                <li class="page-item disabled" aria-disabled="true"><span class="page-link"><i class="ti ti-chevron-left"></i></span></li>
            @else
                <li class="page-item"><a class="page-link" href="{{ $pgUrl($pgCurrent - 1) }}" rel="prev" aria-label="{{ __('Предыдущая') }}"><i class="ti ti-chevron-left"></i></a></li>
            @endif

            @php($pgPrev = 0)
            @foreach ($pgPages as $pg)
                @if ($pgPrev > 0 && $pg - $pgPrev > 1)
                    <li class="page-item disabled"><span class="page-link">…</span></li>
                @endif
                @if ($pg === $pgCurrent)
                    <li class="page-item active" aria-current="page"><span class="page-link">{{ $pg }}</span></li>
                @else
                    <li class="page-item"><a class="page-link" href="{{ $pgUrl($pg) }}">{{ $pg }}</a></li>
                @endif
                @php($pgPrev = $pg)
            @endforeach

            @if ($pgCurrent >= $pgLast)
                <li class="page-item disabled" aria-disabled="true"><span class="page-link"><i class="ti ti-chevron-right"></i></span></li>
            @else
                <li class="page-item"><a class="page-link" href="{{ $pgUrl($pgCurrent + 1) }}" rel="next" aria-label="{{ __('Следующая') }}"><i class="ti ti-chevron-right"></i></a></li>
            @endif
        </ul>
    </nav>
@endif
