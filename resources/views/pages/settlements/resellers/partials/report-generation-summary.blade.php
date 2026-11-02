@php
    $summary = $summary ?? [];
    $totals = $summary['totals_by_currency'] ?? [];
    $totalsLabel = collect($totals)
        ->map(static fn (array $total): string => $total['currency'].' '.number_format((float) $total['amount'], 2))
        ->implode(', ');
    $canGenerateSettlements = (bool) ($canGenerateSettlements ?? false);
@endphp

<div class="card bg-white rounded-10 border border-white mb-4" id="{{ $summaryId }}">
    <div class="p-20 border-bottom">
        <h4 class="fs-18 mb-1">{{ $title }}</h4>
        <div class="fs-13 text-body">{{ $description }}</div>
    </div>
    <div class="p-20">
        @if (! empty($summary['error']))
            <div class="alert alert-danger border mb-3" id="{{ $summaryId }}Error" role="alert">
                {{ $summary['error'] }}
            </div>
        @endif

        <div class="row g-3 mb-3">
            <div class="col-sm-6 col-xl-3">
                <div class="border rounded-10 p-3 h-100">
                    <div class="detail-label">{{ $recordLabel }}</div>
                    <div class="detail-value" id="{{ $summaryId }}RecordCount">
                        {{ number_format((int) ($summary['eligible_record_count'] ?? 0)) }}
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-xl-3">
                <div class="border rounded-10 p-3 h-100">
                    <div class="detail-label">{{ $orderLabel }}</div>
                    <div class="detail-value" id="{{ $summaryId }}OrderCount">
                        {{ number_format((int) ($summary['eligible_order_count'] ?? 0)) }}
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-xl-3">
                <div class="border rounded-10 p-3 h-100">
                    <div class="detail-label">{{ $amountLabel }}</div>
                    <div class="detail-value text-break" id="{{ $summaryId }}Totals">
                        @foreach ($totals as $index => $total)
                            @if ($index > 0)<span class="text-muted"> · </span>@endif
                            <span>{{ $total['currency'] }} {{ number_format((float) $total['amount'], 2) }}</span>
                        @endforeach
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-xl-3">
                <div class="border rounded-10 p-3 h-100">
                    <div class="detail-label">Last scheduled batch</div>
                    <div class="detail-value text-break" id="{{ $summaryId }}LastAutomatic">
                        @if (! empty($summary['last_automatic_generation_at']))
                            {{ $summary['last_automatic_generation_at'] }}
                            <span class="fs-13 text-body">({{ $summary['last_automatic_generation_timezone'] }})</span>
                        @else
                            Not recorded
                        @endif
                    </div>
                </div>
            </div>
        </div>

        @if (($summary['business_dates'] ?? []) !== [])
            <p class="fs-13 text-body mb-3" id="{{ $summaryId }}BusinessDates">
                {{ $dateLabel }}:
                {{ implode(', ', $summary['business_dates']) }}.
                Each date is generated as its own batch.
            </p>
        @endif

        @if ((int) ($summary['eligible_record_count'] ?? 0) === 0 && empty($summary['error']))
            <div class="alert alert-warning border mb-3" id="{{ $summaryId }}Empty" role="status">
                {{ $emptyMessage }}
            </div>
        @endif

        @if ($canGenerateSettlements)
            @if (! empty($summary['can_generate']))
                <form
                    method="POST"
                    action="{{ $action }}"
                    id="{{ $formId }}"
                    data-confirm-message="{{ $confirmMessage }}"
                    onsubmit="return window.feederResellerSettlementConfirmGenerate(this);"
                >
                    @csrf
                    <div class="form-check mb-2">
                        <input
                            class="form-check-input"
                            type="checkbox"
                            value="1"
                            name="confirm_generate"
                            id="{{ $checkboxId }}"
                            required
                        >
                        <label class="form-check-label fs-13" for="{{ $checkboxId }}">
                            I confirm generation of
                            {{ number_format((int) ($summary['eligible_record_count'] ?? 0)) }}
                            eligible record(s) across
                            {{ number_format((int) ($summary['eligible_order_count'] ?? 0)) }}
                            order(s). Expected totals: {{ $totalsLabel }}.
                            This does not mark resellers as paid.
                        </label>
                    </div>
                    @error('confirm_generate')
                        <div class="text-danger fs-13 mb-2">{{ $message }}</div>
                    @enderror
                    <button type="submit" class="btn btn-primary" id="{{ $buttonId }}">
                        {{ $buttonLabel }}
                    </button>
                </form>
            @else
                <button type="button" class="btn btn-primary" id="{{ $buttonId }}" disabled>
                    {{ $buttonLabel }}
                </button>
            @endif
        @endif
    </div>
</div>
