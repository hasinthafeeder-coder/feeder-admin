@php
    use Feeder\Core\Support\DecimalAmount;

    $currencies = is_array($currencies ?? null) ? $currencies : [];
    $kind = ($kind ?? 'amount') === 'paid' ? 'paid' : 'amount';
@endphp

@if ($blocked ?? false)
    <h2 class="fs-20 fw-medium mb-0 lh-sm text-body">Not shown</h2>
@elseif ($currencies === [])
    <h2 class="fs-20 fw-medium mb-0 lh-sm text-body">Not shown</h2>
@else
    <div class="d-flex flex-column gap-2">
        @foreach ($currencies as $code => $row)
            @php
                $row = is_array($row) ? $row : [];
                $amount = $kind === 'paid' ? ($row['paid_amount'] ?? null) : ($row['amount'] ?? null);
                $unreadable = (bool) ($row['unreadable'] ?? false);
                $unavailable = (bool) ($row['unavailable'] ?? false);
                $whenLabel = (string) (($row['date_label'] ?? '') !== '' ? $row['date_label'] : 'Today');
                $whenTitle = trim((string) ($row['timezone'] ?? ''));

                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($row['date'] ?? '')) === 1) {
                    $whenLabel = \Carbon\CarbonImmutable::createFromFormat('Y-m-d', (string) $row['date'])->format('d M Y');
                    $whenTitle = trim($row['date'].($whenTitle !== '' ? ' · '.$whenTitle : ''));
                }

                $detail = $kind === 'amount' && (int) ($row['omitted_count'] ?? 0) > 0
                    ? ((int) $row['omitted_count']).' record(s) have no stored amount and are not treated as zero.'
                    : null;
                $outstanding = $kind === 'paid' ? ($row['outstanding_amount'] ?? null) : null;
                $outstandingUnavailable = $kind === 'paid'
                    && (int) ($row['unrecognized_payment_status_count'] ?? 0) > 0
                    && $outstanding === null;
                $showOutstanding = $kind === 'paid' && ! $unavailable
                    && ($outstanding !== null || $outstandingUnavailable || $unreadable);
            @endphp
            <div>
                @if ($unavailable || $unreadable || $amount === null)
                    <div class="fs-12 text-uppercase text-secondary">{{ $code }}</div>
                @endif
                @if ($unavailable)
                    <div class="fs-20 fw-medium lh-sm text-body">Not shown</div>
                @elseif ($unreadable)
                    <div class="fs-14 fw-medium lh-sm text-body">A stored amount could not be read.</div>
                @elseif ($amount === null)
                    <div class="fs-20 fw-medium lh-sm text-body">No records</div>
                @else
                    <div class="fs-22 fw-medium lh-1 text-break finance-summary-amount">
                        <span class="fs-12 fw-normal text-secondary">{{ $code }}</span> {{ DecimalAmount::formatSigned($amount) }}
                    </div>
                @endif
                @if ($unavailable && ! empty($row['reason']))
                    <p class="fs-12 text-body mb-0 mt-1">{{ $row['reason'] }}</p>
                @endif
                @if ($detail)
                    <p class="fs-12 text-body mb-0 mt-1">{{ $detail }}</p>
                @endif
                <p class="fs-12 text-body mb-0 mt-1" @if ($whenTitle !== '') title="{{ $whenTitle }}" @endif>{{ $whenLabel }}</p>
                @if ($showOutstanding)
                    <p class="fs-12 mb-0 mt-1 d-flex justify-content-between gap-2">
                        <span class="text-body">Outstanding</span>
                        @if ($outstandingUnavailable || $unreadable)
                            <span class="text-body">Not shown</span>
                        @elseif ($outstanding === null)
                            <span class="text-body">No records</span>
                        @else
                            <span class="fw-medium text-break"><span class="fw-normal text-secondary">{{ $code }}</span> {{ DecimalAmount::formatSigned($outstanding) }}</span>
                        @endif
                    </p>
                @endif
            </div>
        @endforeach
    </div>
@endif
