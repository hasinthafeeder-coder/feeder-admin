@extends('layout_main.app')

@php
    /** @var \Feeder\Core\Models\CourierReceiptImport $import */
    $preview = $preview ?? [];
    $confirmation = $confirmation ?? [
        'delivered_count' => 0,
        'skipped_count' => 0,
        'ineligible_count' => 0,
    ];
    $uploaderLabel = $uploader_label ?? '—';
    $confirmerLabel = $confirmer_label ?? '—';
    $statusValue = $import->status?->value ?? (string) $import->getRawOriginal('status');
    $isConfirmed = $statusValue === \Feeder\Core\Enums\CourierReceiptImportStatus::CONFIRMED->value;
    $courierName = $preview['courier_service_name'] ?? '—';
    $formatId = $preview['format_id'] ?? ($import->format_id ?? '—');
    $previewSummary = $preview['summary'] ?? [];
    $reconciliation = $preview['reconciliation'] ?? [];
    $notes = is_array($reconciliation['notes'] ?? null) ? $reconciliation['notes'] : [];
    $rows = is_array($rows ?? null) ? $rows : [];
    $resultFilter = (string) ($result_filter ?? '');
    $rowPaginator = $rowPaginator ?? null;
    $remittanceTotals = is_array($reconciliation['remittance_totals_by_currency'] ?? null)
        ? $reconciliation['remittance_totals_by_currency']
        : ['by_currency' => [], 'unspecified_currency_row_count' => 0];
    $resultFilters = [
        '' => 'All',
        'MATCHED' => 'Matched',
        'UNMATCHED' => 'Unmatched',
        'DUPLICATE' => 'Duplicate',
        'INVALID' => 'Invalid',
        'ALREADY_APPLIED' => 'Already applied',
    ];
@endphp

@push('styles')
    <style>
        .courier-import-summary-ui .detail-label {
            font-size: 12px;
            font-weight: 700;
            letter-spacing: 0.03em;
            text-transform: uppercase;
            color: var(--feeder-text-soft);
            margin-bottom: 0.25rem;
        }

        .courier-import-summary-ui .detail-value {
            font-size: 15px;
            color: var(--feeder-text-strong);
            word-break: break-word;
        }

        .courier-import-summary-ui .section-card {
            border: 1px solid var(--feeder-border);
            border-radius: 10px;
            background: var(--feeder-surface);
        }

        .courier-import-summary-ui .metric-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
            gap: 0.85rem;
        }

        .courier-import-summary-ui .metric-tile {
            border: 1px solid var(--feeder-border);
            border-radius: 10px;
            background: var(--feeder-surface-muted);
            padding: 0.9rem 1rem;
        }

        .courier-import-summary-ui .metric-tile .metric-label {
            font-size: 12px;
            font-weight: 600;
            color: var(--feeder-text-soft);
            margin-bottom: 0.35rem;
        }

        .courier-import-summary-ui .metric-tile .metric-value {
            font-size: 1.35rem;
            font-weight: 700;
            color: var(--feeder-text-strong);
            margin: 0;
            line-height: 1.2;
        }

        .courier-import-summary-ui .status-pill {
            display: inline-flex;
            align-items: center;
            border-radius: 999px;
            padding: 0.2rem 0.7rem;
            font-size: 12px;
            font-weight: 700;
            letter-spacing: 0.03em;
            text-transform: uppercase;
            background: var(--feeder-surface-strong);
            color: var(--feeder-text);
        }

        .courier-import-summary-ui .status-pill.is-confirmed {
            background: var(--feeder-tone-success-bg);
            color: var(--feeder-tone-success);
        }

        .courier-import-summary-ui .notes-list {
            margin: 0;
            padding-left: 1.1rem;
        }

        .courier-import-summary-ui .notes-list li + li {
            margin-top: 0.35rem;
        }
    </style>
@endpush

@section('content')
    <div class="main-content-container overflow-hidden courier-import-summary-ui" id="adminCourierImportSummaryPage">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-2 mt-1">
            <div>
                <h3 class="mb-1">Courier Import Summary</h3>
                <p class="fs-15 text-body mb-0">
                    Read-only confirmation summary for this courier invoice import.
                </p>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <a
                    href="{{ route('payments.courier.imports.original', $import) }}"
                    class="btn btn-primary"
                    id="courierImportSummaryDownloadOriginalBtn"
                >
                    Download Original Invoice
                </a>
                <a href="{{ route('payments.courier.update') }}" class="btn btn-light border">
                    Back to Courier Payment Update
                </a>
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
                    <a href="{{ route('payments.courier.update') }}" class="text-decoration-none">
                        <span class="text-body fs-14 hover">Courier Payment Update</span>
                    </a>
                </li>
                <li class="breadcrumb-item active" aria-current="page">
                    <span class="text-secondary">Import Summary</span>
                </li>
            </ol>
        </nav>

        <div class="section-card mb-4">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-1">Import Reference</h4>
                <div class="fs-13 text-body">Identity and processing status for this uploaded invoice.</div>
            </div>
            <div class="p-20">
                <div class="row g-3">
                    <div class="col-md-4">
                        <div class="detail-label">Import UUID</div>
                        <div class="detail-value" id="courierImportSummaryUuid">{{ $import->uuid }}</div>
                    </div>
                    <div class="col-md-4">
                        <div class="detail-label">Courier / Service</div>
                        <div class="detail-value">{{ $courierName }}</div>
                    </div>
                    <div class="col-md-4">
                        <div class="detail-label">Processing Status</div>
                        <div class="detail-value">
                            <span class="status-pill {{ $isConfirmed ? 'is-confirmed' : '' }}">{{ $statusValue }}</span>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="detail-label">Original Filename</div>
                        <div class="detail-value">{{ $import->original_filename ?: '—' }}</div>
                    </div>
                    <div class="col-md-4">
                        <div class="detail-label">File Format</div>
                        <div class="detail-value">{{ $formatId }} ({{ $import->file_type ?: '—' }})</div>
                    </div>
                    <div class="col-md-4">
                        <div class="detail-label">Uploaded By</div>
                        <div class="detail-value">{{ $uploaderLabel }}</div>
                    </div>
                    <div class="col-md-4">
                        <div class="detail-label">Uploaded At</div>
                        <div class="detail-value">{{ optional($import->created_at)->format('Y-m-d H:i:s') ?? '—' }}</div>
                    </div>
                    <div class="col-md-4">
                        <div class="detail-label">Confirmed At</div>
                        <div class="detail-value">{{ optional($import->confirmed_at)->format('Y-m-d H:i:s') ?? '—' }}</div>
                    </div>
                    <div class="col-md-4">
                        <div class="detail-label">Confirmed By</div>
                        <div class="detail-value">{{ $isConfirmed ? $confirmerLabel : '—' }}</div>
                    </div>
                </div>
            </div>
        </div>

        <div class="section-card mb-4" id="courierImportSummaryPreviewOutcomes">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-1">Preview / Matching Results</h4>
                <div class="fs-13 text-body">
                    Outcomes from upload reconciliation. These are not the final confirmation delivery counts.
                </div>
            </div>
            <div class="p-20">
                <div class="metric-grid">
                    <div class="metric-tile">
                        <div class="metric-label">Total File Rows</div>
                        <p class="metric-value">{{ number_format((int) ($previewSummary['rows_in_file'] ?? 0)) }}</p>
                    </div>
                    <div class="metric-tile">
                        <div class="metric-label">Matched</div>
                        <p class="metric-value">{{ number_format((int) ($previewSummary['matched'] ?? 0)) }}</p>
                    </div>
                    <div class="metric-tile">
                        <div class="metric-label">Unmatched</div>
                        <p class="metric-value">{{ number_format((int) ($previewSummary['unmatched'] ?? 0)) }}</p>
                    </div>
                    <div class="metric-tile">
                        <div class="metric-label">Duplicate</div>
                        <p class="metric-value">{{ number_format((int) ($previewSummary['duplicate'] ?? 0)) }}</p>
                    </div>
                    <div class="metric-tile">
                        <div class="metric-label">Skipped (preview)</div>
                        <p class="metric-value">{{ number_format((int) ($previewSummary['skipped'] ?? 0)) }}</p>
                    </div>
                    <div class="metric-tile">
                        <div class="metric-label">Previously Processed</div>
                        <p class="metric-value">{{ number_format((int) ($previewSummary['previously_processed'] ?? 0)) }}</p>
                    </div>
                    <div class="metric-tile">
                        <div class="metric-label">Ambiguous</div>
                        <p class="metric-value">{{ number_format((int) ($previewSummary['ambiguous'] ?? 0)) }}</p>
                    </div>
                    <div class="metric-tile">
                        <div class="metric-label">Service Mismatch</div>
                        <p class="metric-value">{{ number_format((int) ($previewSummary['service_mismatch'] ?? 0)) }}</p>
                    </div>
                    <div class="metric-tile">
                        <div class="metric-label">Invalid</div>
                        <p class="metric-value">{{ number_format((int) ($previewSummary['invalid'] ?? 0)) }}</p>
                    </div>
                </div>
            </div>
        </div>

        <div class="section-card mb-4" id="courierImportSummaryConfirmationOutcomes">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-1">Confirmation Outcomes</h4>
                <div class="fs-13 text-body">
                    Final counts produced when this import was confirmed. Distinct from preview matching results.
                </div>
            </div>
            <div class="p-20">
                @if ($isConfirmed)
                    <div class="metric-grid">
                        <div class="metric-tile">
                            <div class="metric-label">Delivered</div>
                            <p class="metric-value" id="courierImportSummaryDeliveredCount">
                                {{ number_format((int) ($confirmation['delivered_count'] ?? 0)) }}
                            </p>
                        </div>
                        <div class="metric-tile">
                            <div class="metric-label">Returned</div>
                            <p class="metric-value" id="courierImportSummaryReturnedCount">
                                {{ number_format((int) ($confirmation['returned_count'] ?? 0)) }}
                            </p>
                        </div>
                        <div class="metric-tile">
                            <div class="metric-label">Skipped at confirmation</div>
                            <p class="metric-value" id="courierImportSummarySkippedCount">
                                {{ number_format((int) ($confirmation['skipped_count'] ?? 0)) }}
                            </p>
                        </div>
                        <div class="metric-tile">
                            <div class="metric-label">Ineligible at confirmation</div>
                            <p class="metric-value" id="courierImportSummaryIneligibleCount">
                                {{ number_format((int) ($confirmation['ineligible_count'] ?? 0)) }}
                            </p>
                        </div>
                    </div>
                @else
                    <p class="mb-0 text-body" id="courierImportSummaryNotConfirmed">
                        This import has not been confirmed yet. Confirmation outcome counts are available only after successful processing.
                    </p>
                @endif
            </div>
        </div>

        <div class="section-card mb-4" id="courierImportSummaryReconciliation">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-1">Reconciliation Totals</h4>
                <div class="fs-13 text-body">Entered invoice summary compared with file totals and stored notes.</div>
            </div>
            <div class="p-20">
                <div class="row g-3 mb-3">
                    <div class="col-md-3">
                        <div class="detail-label">Entered Order Count</div>
                        <div class="detail-value">{{ number_format((int) ($preview['entered']['order_count'] ?? $import->entered_order_count)) }}</div>
                    </div>
                    <div class="col-md-3">
                        <div class="detail-label">Entered Total Collected COD</div>
                        <div class="detail-value">{{ $preview['entered']['total_collected_cod'] ?? $import->entered_total_collected_cod }}</div>
                    </div>
                    <div class="col-md-3">
                        <div class="detail-label">Entered Delivery Charge</div>
                        <div class="detail-value">{{ $preview['entered']['delivery_charge'] ?? $import->entered_delivery_charge }}</div>
                    </div>
                    <div class="col-md-3">
                        <div class="detail-label">Entered Net Income</div>
                        <div class="detail-value">{{ $preview['entered']['net_income'] ?? $import->entered_net_income }}</div>
                    </div>
                    <div class="col-md-3">
                        <div class="detail-label">Imported COD Total</div>
                        <div class="detail-value">{{ $reconciliation['imported_cod_total'] ?? '—' }}</div>
                    </div>
                    <div class="col-md-3">
                        <div class="detail-label">Imported Delivery Charge Total</div>
                        <div class="detail-value">{{ $reconciliation['imported_delivery_charge_total'] ?? '—' }}</div>
                    </div>
                    <div class="col-md-3">
                        <div class="detail-label">Order Count Matches</div>
                        <div class="detail-value">{{ ! empty($reconciliation['order_count_matches']) ? 'Yes' : 'No' }}</div>
                    </div>
                    <div class="col-md-3">
                        <div class="detail-label">Totals Reconcile</div>
                        <div class="detail-value">{{ ! empty($reconciliation['totals_reconcile']) ? 'Yes' : 'No' }}</div>
                    </div>
                </div>

                <div class="detail-label">Reconciliation Notes</div>
                @if ($notes === [])
                    <div class="detail-value">No stored reconciliation notes.</div>
                @else
                    <ul class="notes-list detail-value">
                        @foreach ($notes as $note)
                            <li>{{ $note }}</li>
                        @endforeach
                    </ul>
                @endif

                @if (! empty($import->failure_reason))
                    <div class="detail-label mt-3">Failure Reason</div>
                    <div class="detail-value">{{ $import->failure_reason }}</div>
                @endif
            </div>
        </div>

        @if (session('status') || session('warning'))
            <div class="alert {{ session('status') ? 'alert-success' : 'alert-warning' }} mb-4" role="status">
                {{ session('status') ?: session('warning') }}
            </div>
        @endif

        <div class="section-card mb-4" id="courierImportSummaryRows">
            <div class="p-20 border-bottom d-flex justify-content-between align-items-start flex-wrap gap-2">
                <div>
                    <h4 class="fs-18 mb-1">Remittance Rows</h4>
                    <div class="fs-13 text-body">
                        File gross, charge, and net are shown only when the source file provided them.
                        Apply marks a matched DISPATCHED order delivered and records which row did it.
                    </div>
                </div>
                <div class="d-flex flex-wrap gap-2" aria-label="Row result filters">
                    @foreach ($resultFilters as $value => $label)
                        <a
                            href="{{ route('payments.courier.imports.summary', ['import' => $import, 'result' => $value]) }}"
                            class="btn btn-sm {{ $resultFilter === $value ? 'btn-primary' : 'btn-light border' }}"
                        >{{ $label }}</a>
                    @endforeach
                </div>
            </div>
            <div class="p-20">
                <div class="mb-3">
                    <div class="detail-label">Company receipt by file currency</div>
                    @if (($remittanceTotals['by_currency'] ?? []) === [])
                        <div class="detail-value">No currency-specific remittance total. Amounts without a file currency are not assigned to LKR or MYR.</div>
                    @else
                        <ul class="notes-list detail-value">
                            @foreach ($remittanceTotals['by_currency'] as $currency => $bucket)
                                <li>
                                    {{ $currency }}:
                                    gross {{ $bucket['gross'] ?? '—' }},
                                    charge {{ $bucket['charge'] ?? '—' }},
                                    net {{ $bucket['net'] ?? '—' }}
                                    ({{ number_format((int) ($bucket['row_count'] ?? 0)) }} matched)
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    <div class="fs-13 text-muted mt-2">
                        Matched rows with amounts but no file currency:
                        {{ number_format((int) ($remittanceTotals['unspecified_currency_row_count'] ?? 0)) }}.
                        Those amounts are not added to a currency total.
                    </div>
                </div>

                <div class="default-table-area table-contact-list mb-4">
                <div class="table-responsive">
                    <table class="table align-middle w-100" id="courierImportSummaryRowsTable">
                        <thead>
                            <tr>
                                <th scope="col" class="fw-medium">Row</th>
                                <th scope="col" class="fw-medium">Waybill</th>
                                <th scope="col" class="fw-medium">Order</th>
                                <th scope="col" class="fw-medium">Result</th>
                                <th scope="col" class="fw-medium">Gross</th>
                                <th scope="col" class="fw-medium">Charge</th>
                                <th scope="col" class="fw-medium">Net</th>
                                <th scope="col" class="fw-medium">Currency</th>
                                <th scope="col" class="fw-medium">Business date</th>
                                <th scope="col" class="fw-medium">Applied</th>
                                <th scope="col" class="fw-medium"></th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($rows as $row)
                                <tr>
                                    <td>{{ $row['row_number'] ?? '—' }}</td>
                                    <td>{{ $row['waybill_number'] ?? '—' }}</td>
                                    <td>{{ $row['order_number'] ?? '—' }}</td>
                                    <td>
                                        {{ $row['result'] ?? ($row['match_result'] ?? '—') }}
                                        <div class="fs-12 text-muted">{{ $row['message'] ?? '' }}</div>
                                    </td>
                                    <td>{{ $row['file_gross_remittance'] ?? '—' }}</td>
                                    <td>{{ $row['file_courier_charge'] ?? '—' }}</td>
                                    <td>{{ $row['file_net_remittance'] ?? '—' }}</td>
                                    <td>{{ $row['remittance_currency'] ?? '—' }}</td>
                                    <td>{{ $row['remittance_business_date'] ?? '—' }}</td>
                                    <td>{{ $row['application_uuid'] ?? ($row['applied_at'] ?? '—') }}</td>
                                    <td>
                                        @if (! empty($row['can_apply']))
                                            <form method="POST" action="{{ route('payments.courier.imports.apply', ['import' => $import, 'rowNumber' => $row['row_number']]) }}">
                                                @csrf
                                                <button type="submit" class="btn btn-sm btn-success text-white">Apply</button>
                                            </form>
                                        @else
                                            <span class="text-muted">—</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="11" class="text-center text-muted py-4">No rows for this filter.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                </div>

                <div id="courierImportSummaryRowsPagination">
                    @if ($rowPaginator instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator)
                        @include('partials.system-list-pagination', [
                            'paginator' => $rowPaginator,
                            'ariaLabel' => 'Remittance rows pages',
                        ])
                    @endif
                </div>
            </div>
        </div>

        <div class="alert alert-light border mb-4" role="note">
            Confirm processes every matched row together. A blocked import does not change any order.
            Delivery and return do not mark supplier or reseller settlements paid.
        </div>
    </div>
@endsection
