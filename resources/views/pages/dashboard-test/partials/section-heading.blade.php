{{--
    Section heading for the Dashboard Test prototype.

    $id       heading id used by aria-labelledby
    $title    section title
    $summary  one-line explanation
    $scope    "period" (follows the date filter) or "now" (current position)
    $links    optional list of ['route' => name, 'label' => text]
--}}
<div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-20">
    <div class="dbt-heading-text">
        <div class="d-flex align-items-center flex-wrap gap-2 mb-1">
            <h3 class="mb-0" id="{{ $id }}">{{ $title }}</h3>
            <span class="dbt-tag">Demo</span>
            @if ($scope === 'period')
                <span class="dbt-tag dbt-tag-muted" data-dbt="period-label"></span>
            @else
                <span class="dbt-tag dbt-tag-muted">Current position</span>
            @endif
        </div>
        <p class="fs-14 text-body mb-0">{{ $summary }}</p>
    </div>
    @if (! empty($links))
        <div class="d-flex flex-wrap gap-3">
            @foreach ($links as $link)
                <a href="{{ route($link['route']) }}" class="dbt-link">
                    {{ $link['label'] }}
                    <i class="ri-arrow-right-line" aria-hidden="true"></i>
                </a>
            @endforeach
        </div>
    @endif
</div>
