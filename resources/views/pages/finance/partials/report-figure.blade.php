@php
    $mode = $mode ?? 'single';
    $currencies = is_array($currencies ?? null) ? $currencies : [];
    $visible = [];

    foreach ($currencies as $code => $bucket) {
        if (! is_array($bucket)) {
            continue;
        }

        if ($mode === 'paid') {
            $hasFigure = $bucket['paid_amount'] !== null || ($bucket['unreadable'] ?? false);
        } else {
            $hasFigure = ($bucket[$amountKey] ?? null) !== null
                || ($bucket['unreadable'] ?? false)
                || (int) ($bucket[$omittedKey] ?? 0) > 0;
        }

        if ($hasFigure) {
            $visible[$code] = $bucket;
        }
    }
@endphp

@if (! ($available ?? false))
    <span class="text-body">Not shown</span>
@elseif ($visible === [])
    <span class="text-body">No records</span>
@else
    <div class="d-flex flex-column gap-3">
        @foreach ($visible as $code => $bucket)
            @if ($mode === 'paid')
                <div data-report-date="{{ $date }}" data-currency="{{ $code }}" data-field="{{ $field }}" data-paid="{{ $bucket['paid_amount'] ?? '' }}">
                    @include('pages.finance.partials.amount', [
                        'label' => $code,
                        'currency' => $code,
                        'amount' => $bucket['paid_amount'],
                        'unavailable' => ($bucket['unreadable'] ?? false) && $bucket['paid_amount'] === null,
                    ])
                </div>
            @else
                <div data-report-date="{{ $date }}" data-currency="{{ $code }}" data-field="{{ $field }}" data-amount="{{ $bucket[$amountKey] ?? '' }}">
                    @include('pages.finance.partials.amount', [
                        'label' => $code,
                        'currency' => $code,
                        'amount' => $bucket[$amountKey] ?? null,
                        'unavailable' => (bool) ($bucket['unreadable'] ?? false),
                        'detail' => (int) ($bucket[$omittedKey] ?? 0) > 0
                            ? ((int) $bucket[$omittedKey]).' applied remittances have no stored amount and are not treated as zero.'
                            : null,
                    ])
                </div>
            @endif
        @endforeach
    </div>
@endif
