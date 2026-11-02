@php
    $cell = $row['metrics'][$metric] ?? [];
@endphp
<div class="finance-print-source is-latest-details">
    @include('pages.finance.partials.metric-figure', [
        'available' => $cell['latest']['available'] ?? false,
        'currencies' => $cell['latest']['currencies'] ?? [],
        'date' => $row['date'],
        'field' => $metric === 'courier' ? 'charges' : $metric,
    ])
    @if (! empty($paid))
        <div class="mt-2">
            @include('pages.finance.partials.report-figure', [
                'available' => $row[$paid]['available'],
                'mode' => 'paid',
                'currencies' => $row[$paid]['currencies'],
                'date' => $row['date'],
                'field' => $paid,
            ])
        </div>
    @endif
</div>
<div class="finance-print-source is-next-payment">
    @include('pages.finance.partials.metric-figure', [
        'available' => $cell['next']['available'] ?? false,
        'currencies' => $cell['next']['currencies'] ?? [],
        'date' => $row['date'],
        'field' => $metric.'_next',
    ])
</div>
