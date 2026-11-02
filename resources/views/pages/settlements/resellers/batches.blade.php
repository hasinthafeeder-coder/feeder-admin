@extends('layout_main.app')

@php
    $batches = $batches ?? null;
    $canGenerateSettlements = (bool) ($canGenerateSettlements ?? false);
    $batchReportTypeFilter = $batchReportTypeFilter ?? null;
    $batchReportTypeCounts = $batchReportTypeCounts ?? ['all' => 0, 'PLUS' => 0, 'MINUS' => 0];
    $emptySummary = [
        'eligible_record_count' => 0,
        'eligible_order_count' => 0,
        'totals_by_currency' => [
            ['currency' => 'LKR', 'amount' => '0.00'],
            ['currency' => 'MYR', 'amount' => '0.00'],
        ],
        'business_dates' => [],
        'can_generate' => false,
        'last_automatic_generation_at' => null,
        'last_automatic_generation_timezone' => 'Asia/Colombo',
        'error' => null,
    ];
    $plusSummary = $plusSummary ?? $emptySummary;
    $minusSummary = $minusSummary ?? $emptySummary;
    $reportTypeLabel = static function (?string $reportType): string {
        return match ($reportType) {
            'PLUS' => 'Plus Report',
            'MINUS' => 'Minus Report',
            default => 'Combined',
        };
    };
    $batchTabHref = static function (?string $reportType = null): string {
        return $reportType === null
            ? route('settlements.resellers.batches')
            : route('settlements.resellers.batches', ['report_type' => $reportType]);
    };
@endphp

@push('styles')
    @include('pages.settlements.resellers.partials.styles')
@endpush

@section('content')
    <div class="main-content-container overflow-hidden reseller-settlement-ui" id="adminResellerSettlementBatchesPage">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-2 mt-1">
            <div>
                <h3 class="mb-1">Payment Batches</h3>
                <p class="fs-15 text-body mb-0">
                    Daily reseller payment batches with review, lock, print, and per-invoice payment recording.
                </p>
            </div>
        </div>

        <nav aria-label="breadcrumb" class="mb-4">
            <ol class="breadcrumb align-items-center mb-0 lh-1">
                <li class="breadcrumb-item">
                    <a href="{{ route('dashboard') }}" class="d-flex align-items-center text-decoration-none">
                        <i class="ri-home-8-line fs-15 text-primary me-1"></i>
                        <span class="text-body fs-14 hover">Dashboard</span>
                    </a>
                </li>
                <li class="breadcrumb-item">
                    <span class="text-body fs-14">Settlements</span>
                </li>
                <li class="breadcrumb-item active" aria-current="page">
                    <span class="text-secondary">Payment Batches</span>
                </li>
            </ol>
        </nav>

        @if (session('error'))
            <div class="alert alert-danger border mb-3" role="alert">
                {{ session('error') }}
            </div>
        @endif

        @if (session('success'))
            <div class="alert alert-success border mb-3" role="alert">
                {{ session('success') }}
            </div>
        @endif

        @if (session('warning'))
            <div class="alert alert-warning border mb-3" role="alert" id="resellerSettlementGenerationWarning">
                {{ session('warning') }}
            </div>
        @endif

        <div class="alert alert-light border mb-3" role="note">
            <div class="fw-semibold fs-14 mb-1">Payment batch visibility and generation</div>
            <p class="fs-13 text-body mb-0">
                Opening, printing, or viewing a batch does not generate payments. Plus Report and Minus Report are
                generated separately from eligible records. No settlement date is selected. Generation does not mark
                resellers as paid, and a Minus Report does not reduce outstanding debt. Payments are recorded only from
                a Plus or Combined invoice after an external transfer is confirmed.
            </p>
        </div>

        @include('pages.settlements.resellers.partials.report-generation-summary', [
            'summaryId' => 'resellerPlusReportSummary',
            'title' => 'Plus Report — eligible earnings',
            'description' => 'Persisted reseller earning obligations that are not yet on a settlement invoice. Totals are gross reseller profit by currency. The configured transfer fee is applied per reseller when the batch is generated. Debt is not deducted here.',
            'summary' => $plusSummary,
            'recordLabel' => 'Eligible earnings',
            'orderLabel' => 'Distinct orders',
            'amountLabel' => 'Gross payable',
            'dateLabel' => 'Earning business dates',
            'emptyMessage' => 'No eligible reseller earnings are waiting for a Plus Report.',
            'canGenerateSettlements' => $canGenerateSettlements,
            'formId' => 'resellerPlusReportGenerateForm',
            'buttonId' => 'resellerPlusReportGenerateButton',
            'checkboxId' => 'confirmGeneratePlusReport',
            'action' => route('settlements.resellers.batches.generate-plus'),
            'buttonLabel' => 'Generate Plus Report',
            'confirmMessage' => 'Generate the Plus Report now? This creates unpaid earning invoices only. It does not create Minus Report records or mark resellers as paid.',
        ])

        @include('pages.settlements.resellers.partials.report-generation-summary', [
            'summaryId' => 'resellerMinusReportSummary',
            'title' => 'Minus Report — eligible deductions',
            'description' => 'Outstanding reseller debt obligations that are not yet included in a Minus Report. Totals are current outstanding amounts by currency. Generating this report does not reduce the debt balance and does not record a payment.',
            'summary' => $minusSummary,
            'recordLabel' => 'Eligible deductions',
            'orderLabel' => 'Distinct orders',
            'amountLabel' => 'Outstanding deductions',
            'dateLabel' => 'Deduction effective dates',
            'emptyMessage' => 'No eligible reseller deductions are waiting for a Minus Report.',
            'canGenerateSettlements' => $canGenerateSettlements,
            'formId' => 'resellerMinusReportGenerateForm',
            'buttonId' => 'resellerMinusReportGenerateButton',
            'checkboxId' => 'confirmGenerateMinusReport',
            'action' => route('settlements.resellers.batches.generate-minus'),
            'buttonLabel' => 'Generate Minus Report',
            'confirmMessage' => 'Generate the Minus Report now? This records eligible deductions on a separate batch. It does not reduce debt balances, create earning invoices, or mark resellers as paid.',
        ])


        <div class="card bg-white rounded-10 border border-white mb-4" id="resellerSettlementBatchesCard">
            <div class="p-20 border-bottom d-flex justify-content-between align-items-start flex-wrap gap-2">
                <div>
                    <h4 class="fs-18 mb-1">Payment Batches</h4>
                    <div class="fs-13 text-body">One row per generated reseller payment batch.</div>
                </div>
            </div>
            <div class="p-20 border-bottom">
                <div
                    class="reseller-settlement-batch-filter-row"
                    id="resellerSettlementBatchReportTabs"
                    aria-label="Payment batch report type filters"
                >
                    <a
                        href="{{ $batchTabHref(null) }}"
                        class="filter-chip{{ $batchReportTypeFilter === null ? ' is-active' : '' }}"
                        id="resellerSettlementBatchTabAll"
                    >
                        All
                        <span class="tab-count">{{ number_format((int) ($batchReportTypeCounts['all'] ?? 0)) }}</span>
                    </a>
                    <a
                        href="{{ $batchTabHref('PLUS') }}"
                        class="filter-chip{{ $batchReportTypeFilter === 'PLUS' ? ' is-active' : '' }}"
                        id="resellerSettlementBatchTabPlus"
                    >
                        PLUS Reports
                        <span class="tab-count">{{ number_format((int) ($batchReportTypeCounts['PLUS'] ?? 0)) }}</span>
                    </a>
                    <a
                        href="{{ $batchTabHref('MINUS') }}"
                        class="filter-chip{{ $batchReportTypeFilter === 'MINUS' ? ' is-active' : '' }}"
                        id="resellerSettlementBatchTabMinus"
                    >
                        MINUS Reports
                        <span class="tab-count">{{ number_format((int) ($batchReportTypeCounts['MINUS'] ?? 0)) }}</span>
                    </a>
                </div>
            </div>
            <div class="p-20">
                @if ($batches && $batches->total() > 0)
                    <div class="default-table-area table-contact-list mb-4">
                        <div class="table-responsive">
                        <table class="table align-middle w-100" id="resellerSettlementBatchesTable">
                            <thead>
                                <tr>
                                    <th scope="col" class="fw-medium">Batch Number</th>
                                    <th scope="col" class="fw-medium">Report</th>
                                    <th scope="col" class="fw-medium">Market</th>
                                    <th scope="col" class="fw-medium">Settlement Date</th>
                                    <th scope="col" class="fw-medium">Kind</th>
                                    <th scope="col" class="fw-medium">Status</th>
                                    <th scope="col" class="fw-medium">Resellers</th>
                                    <th scope="col" class="fw-medium">Amount</th>
                                    <th scope="col" class="fw-medium">Review Items</th>
                                    <th scope="col" class="fw-medium">Settled</th>
                                    <th scope="col" class="fw-medium text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($batches as $batch)
                                    @php
                                        $marketCode = $batch->market_code_snapshot ?: ($batch->market?->code ?? '—');
                                        $payableTotalsByCurrency = $batch->payable_totals_by_currency ?? [];
                                        $settledColumn = $batch->settled_column ?? [
                                            'mode' => 'empty',
                                            'label' => '—',
                                            'title' => 'Settlement status is unavailable for this batch.',
                                            'invoice_count' => 0,
                                        ];
                                    @endphp
                                    <tr>
                                        <td class="text-body">{{ $batch->batch_number }}</td>
                                        <td class="text-body">{{ $reportTypeLabel($batch->report_type) }}</td>
                                        <td class="text-body">{{ $marketCode }}</td>
                                        <td class="text-body">{{ optional($batch->settlement_date)->format('Y-m-d') ?? '—' }}</td>
                                        <td class="text-body">{{ $batch->kind ?: '—' }}</td>
                                        <td>
                                            <span class="status-badge is-{{ strtolower((string) $batch->status) }}">{{ $batch->status }}</span>
                                        </td>
                                        <td class="text-body">{{ number_format((int) ($batch->reseller_count ?? 0)) }}</td>
                                        <td class="text-body text-break">
                                            @if ($payableTotalsByCurrency === [] || $payableTotalsByCurrency === null)
                                                —
                                            @else
                                                @foreach ($payableTotalsByCurrency as $index => $payableTotal)
                                                    @if ($index > 0)<span class="text-muted"> · </span>@endif
                                                    {{ $payableTotal['currency'] }} {{ number_format((float) $payableTotal['amount'], 2) }}
                                                @endforeach
                                            @endif
                                        </td>
                                        <td class="text-body">{{ number_format((int) ($batch->review_item_count ?? 0)) }}</td>
                                        <td>
                                            @php $settledMode = (string) ($settledColumn['mode'] ?? ''); @endphp
                                            @if ($settledMode === 'settled')
                                                <span
                                                    class="status-badge is-settled"
                                                    title="{{ $settledColumn['title'] }}"
                                                    id="resellerSettlementBatchSettled-{{ $batch->uuid }}"
                                                >
                                                    Settled
                                                </span>
                                            @elseif ($settledMode === 'partial')
                                                <span
                                                    class="status-badge is-partial"
                                                    title="{{ $settledColumn['title'] }}"
                                                    id="resellerSettlementBatchPartial-{{ $batch->uuid }}"
                                                >
                                                    {{ $settledColumn['label'] ?? 'Partial' }}
                                                </span>
                                            @elseif ($settledMode === 'unsettled')
                                                <span
                                                    class="status-badge is-unsettled"
                                                    title="{{ $settledColumn['title'] }}"
                                                    id="resellerSettlementBatchUnsettled-{{ $batch->uuid }}"
                                                >
                                                    {{ $settledColumn['label'] ?? 'Unsettled' }}
                                                </span>
                                            @elseif ($settledMode === 'report_only')
                                                <span
                                                    class="status-badge is-not-tracked"
                                                    title="{{ $settledColumn['title'] }}"
                                                    id="resellerSettlementBatchReportOnly-{{ $batch->uuid }}"
                                                >
                                                    {{ $settledColumn['label'] ?? 'Not settled' }}
                                                </span>
                                            @else
                                                <span
                                                    class="text-muted"
                                                    title="{{ $settledColumn['title'] ?? '' }}"
                                                    id="resellerSettlementBatchSettleEmpty-{{ $batch->uuid }}"
                                                >
                                                    {{ $settledColumn['label'] ?? '—' }}
                                                </span>
                                            @endif
                                        </td>
                                        <td class="text-end">
                                            <div class="reseller-settlement-row-actions">
                                                <a href="{{ route('settlements.resellers.batches.show', $batch) }}" class="btn btn-sm btn-light border">
                                                    View
                                                </a>
                                                <a href="{{ route('settlements.resellers.batches.print', $batch) }}" class="btn btn-sm btn-light border" target="_blank" rel="noopener">
                                                    Print
                                                </a>
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    </div>
                    @include('partials.system-list-pagination', [
                        'paginator' => $batches,
                        'ariaLabel' => 'Reseller settlement batches pages',
                    ])
                @else
                    <div class="text-center text-muted py-4" id="resellerSettlementBatchesEmptyState">
                        No settlement batches found
                    </div>
                @endif
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script>
        (function () {
            function disableSubmitOnce(form) {
                var button = form.querySelector('button[type="submit"]');
                if (!button || button.disabled) {
                    return false;
                }
                button.disabled = true;
                button.dataset.feederSubmitting = '1';
                return true;
            }

            window.feederResellerSettlementConfirmGenerate = function (form) {
                if (!form.checkValidity()) {
                    return true;
                }
                var message = form.getAttribute('data-confirm-message')
                    || 'Generate this reseller report now? Resellers will not be marked as paid.';
                if (!window.confirm(message)) {
                    return false;
                }
                return disableSubmitOnce(form);
            };
        })();
    </script>
@endpush
