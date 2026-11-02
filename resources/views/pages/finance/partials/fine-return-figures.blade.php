@php
    use Feeder\Core\Support\DecimalAmount;

    $currencies = is_array($currencies ?? null) ? $currencies : [];
    $show = function ($bucket) {
        if (! is_array($bucket) || ($bucket['unavailable'] ?? false) || ($bucket['unreadable'] ?? false)) {
            return 'Not available';
        }

        return ($bucket['amount'] ?? null) === null ? 'No records' : DecimalAmount::formatSigned($bucket['amount']);
    };
@endphp

@if (($blocked ?? false) || $currencies === [])
    <h2 class="fs-20 fw-medium mb-0 lh-sm text-body">Not shown</h2>
@else
    @foreach ($currencies as $code => $row)
        @php
            $combined = $row['combined'] ?? null;
            $partial = ($row['fine']['amount'] ?? null) === null || ($row['return']['amount'] ?? null) === null;
        @endphp
        <div class="fs-12 text-uppercase text-secondary {{ $loop->first ? '' : 'mt-2' }}">{{ $code }}@if (! empty($row['date'])) · {{ $row['date'] }}@endif</div>
        <div class="finance-split-row">
            <span>Fine charges</span>
            <span>{{ $show($row['fine'] ?? null) }}</span>
        </div>
        <div class="finance-split-row">
            <span>Return charges</span>
            <span>{{ $show($row['return'] ?? null) }}</span>
        </div>
        <div class="finance-split-row finance-split-total">
            <span>Combined</span>
            <span>{{ $combined === null ? 'Not available' : DecimalAmount::formatSigned($combined) }}</span>
        </div>
        @if ($combined !== null && $partial)
            <p class="fs-12 text-body mb-0">One component has no records; the combined figure covers the other only.</p>
        @endif
    @endforeach
@endif
