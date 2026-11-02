@php
    $currencies = is_array($currencies ?? null) ? $currencies : [];
    $visible = [];

    foreach ($currencies as $code => $bucket) {
        if (is_array($bucket) && ($bucket['recorded'] ?? false)) {
            $visible[$code] = $bucket;
        }
    }
@endphp

@if (! ($available ?? false))
    <span class="text-body">Not available</span>
@elseif ($visible === [])
    <span class="text-body">No records</span>
@else
    <div class="d-flex flex-column gap-3">
        @foreach ($visible as $code => $bucket)
            @php
                $amount = $bucket['amount'] ?? null;
                $omitted = (int) ($bucket['omitted_count'] ?? 0);
            @endphp
            <div data-report-date="{{ $date }}" data-currency="{{ $code }}" data-field="{{ $field }}" data-amount="{{ $amount ?? '' }}">
                @if ($bucket['unreadable'] ?? false)
                    <div class="fs-12 text-uppercase text-secondary">{{ $code }}</div>
                    <div class="fs-14 text-body">A stored amount could not be read.</div>
                @elseif ($amount === null)
                    <div class="fs-12 text-uppercase text-secondary">{{ $code }}</div>
                    <div class="fs-14 text-body">Amount not stored</div>
                @else
                    @include('pages.finance.partials.amount', [
                        'label' => $code,
                        'currency' => $code,
                        'amount' => $amount,
                    ])
                @endif
                @if ($omitted > 0 && $amount !== null)
                    <div class="fs-12 text-body mt-1">{{ $omitted }} record(s) have no stored amount and are not treated as zero.</div>
                @endif
            </div>
        @endforeach
    </div>
@endif
