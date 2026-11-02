@php
    use Feeder\Core\Support\DecimalAmount;

    $isPrimary = (bool) ($primary ?? false);
    $isUnavailable = (bool) ($unavailable ?? false);
@endphp

<div>
    @if ($amount === null && $isUnavailable)
        <div class="fs-12 text-uppercase text-secondary">{{ $currency }}</div>
        <div class="{{ $isPrimary ? 'fs-20 lh-sm' : 'fs-16' }} text-body">Not shown</div>
    @elseif ($amount === null)
        <div class="fs-12 text-uppercase text-secondary">{{ $currency }}</div>
        <div class="{{ $isPrimary ? 'fs-20 lh-sm' : 'fs-16' }} text-body">No records</div>
    @else
        <div class="{{ $isPrimary ? 'fs-20' : 'fs-16' }} fw-medium lh-sm text-break">
            <span class="fs-12 fw-normal text-secondary">{{ $currency }}</span> {{ DecimalAmount::formatSigned($amount) }}
        </div>
    @endif
    @if (! empty($detail))
        <div class="fs-12 text-body mt-1">{{ $detail }}</div>
    @endif
</div>
