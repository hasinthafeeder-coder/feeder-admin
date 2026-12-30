@extends('layout_main.app')

@php
    $courierServices = $courierServices ?? [];
    $importHistory = $importHistory ?? null;
    $summaryCounts = $summaryCounts ?? [
        'rows_in_file' => 0,
        'matched' => 0,
        'unmatched' => 0,
        'duplicate' => 0,
    ];
    $previewRows = $previewRows ?? [];
    $uploadUrl = $uploadUrl ?? route('payments.courier.preview');
    $fileSummaryUrl = $fileSummaryUrl ?? route('payments.courier.file-summary');
    $templateUrl = $templateUrl ?? route('payments.courier.template');
    $previewShowUrlTemplate = $previewShowUrlTemplate ?? url('/payments/courier-update/imports/__IMPORT__');
    $confirmUrlTemplate = $confirmUrlTemplate ?? url('/payments/courier-update/imports/__IMPORT__/confirm');
    $summaryUrlTemplate = $summaryUrlTemplate ?? url('/payments/courier-update/imports/__IMPORT__/summary');
@endphp

@push('styles')
    <style>
        .courier-payment-update-ui .step-label {
            font-size: 12px;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            color: var(--feeder-text-soft);
            margin-bottom: 0.35rem;
        }

        .courier-payment-update-ui .upload-dropzone {
            border: 1.5px dashed var(--feeder-border-strong);
            border-radius: 10px;
            background: var(--feeder-surface-muted);
            padding: 1.5rem 1.25rem;
            text-align: center;
        }

        .courier-payment-update-ui .upload-dropzone .material-symbols-outlined {
            font-size: 36px;
            color: var(--feeder-text-soft);
        }

        .courier-payment-update-ui .invoice-summary-panel {
            border: 1px solid var(--feeder-border);
            border-radius: 10px;
            background: var(--feeder-surface-muted);
            padding: 1.1rem 1.15rem;
        }

        .courier-payment-update-ui .file-summary-panel {
            border: 1px solid var(--feeder-border);
            border-radius: 10px;
            background: var(--feeder-surface-muted);
            padding: 1.1rem 1.15rem;
        }

        .courier-payment-update-ui .file-summary-panel .file-summary-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
            gap: 0.75rem;
        }

        .courier-payment-update-ui .file-summary-panel .file-summary-item {
            border: 1px solid var(--feeder-border);
            border-radius: 8px;
            background: var(--feeder-surface);
            padding: 0.75rem 0.85rem;
        }

        .courier-payment-update-ui .file-summary-panel .file-summary-label {
            font-size: 12px;
            font-weight: 600;
            color: var(--feeder-text-soft);
            margin-bottom: 0.2rem;
        }

        .courier-payment-update-ui .file-summary-panel .file-summary-value {
            font-size: 1.25rem;
            font-weight: 700;
            color: var(--feeder-text-strong);
            margin: 0;
            line-height: 1.25;
        }

        .courier-payment-update-ui .file-summary-panel .file-summary-value.is-unavailable {
            font-size: 13px;
            font-weight: 600;
            color: var(--feeder-text-soft);
        }

        .courier-payment-update-ui .file-summary-panel .file-summary-error {
            display: none;
            font-size: 13px;
            color: var(--feeder-tone-danger);
            margin-top: 0.75rem;
            margin-bottom: 0;
        }

        .courier-payment-update-ui .file-summary-panel .file-summary-error.is-visible {
            display: block;
        }

        .courier-payment-update-ui .file-summary-panel .file-summary-pending {
            display: none;
            font-size: 13px;
            color: var(--feeder-text-soft);
            margin-top: 0.5rem;
            margin-bottom: 0;
        }

        .courier-payment-update-ui .file-summary-panel .file-summary-pending.is-visible {
            display: block;
        }

        .courier-payment-update-ui .file-derived-badge {
            display: inline-block;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 0.03em;
            text-transform: uppercase;
            color: var(--feeder-tone-info);
            background: rgba(3, 105, 161, 0.1);
            border-radius: 999px;
            padding: 0.15rem 0.55rem;
            margin-left: 0.35rem;
            vertical-align: middle;
        }

        .courier-payment-update-ui .net-income-display {
            min-height: 42px;
            display: flex;
            align-items: center;
            border: 1px solid var(--feeder-border);
            border-radius: 8px;
            background: var(--feeder-surface-muted);
            padding: 0.55rem 0.85rem;
            color: var(--feeder-text-strong);
            font-weight: 700;
        }

        .courier-payment-update-ui .net-income-display.is-empty {
            color: var(--feeder-text-soft);
            font-weight: 500;
            background: var(--feeder-surface-muted);
        }

        .courier-payment-update-ui .calculated-badge {
            display: inline-block;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 0.03em;
            text-transform: uppercase;
            color: var(--feeder-tone-indigo);
            background: rgba(67, 56, 202, 0.1);
            border-radius: 999px;
            padding: 0.15rem 0.55rem;
            margin-left: 0.35rem;
            vertical-align: middle;
        }

        .courier-payment-update-ui .template-actions {
            border: 1px solid var(--feeder-border);
            border-radius: 10px;
            background: var(--feeder-surface);
            padding: 0.95rem 1.1rem;
        }

        .courier-payment-update-ui .format-pill {
            display: inline-block;
            font-size: 12px;
            font-weight: 700;
            border-radius: 999px;
            padding: 0.2rem 0.65rem;
            color: var(--feeder-tone-teal);
            background: rgba(15, 118, 110, 0.1);
        }

        .courier-payment-update-ui .result-summary-cards {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
            gap: 0.75rem;
        }

        .courier-payment-update-ui .result-summary-card {
            border: 1px solid var(--feeder-border);
            border-radius: 10px;
            background: var(--feeder-surface-muted);
            padding: 0.9rem 1rem;
        }

        .courier-payment-update-ui .result-summary-card .summary-label {
            font-size: 12px;
            font-weight: 600;
            color: var(--feeder-text-soft);
            margin-bottom: 0.25rem;
        }

        .courier-payment-update-ui .result-summary-card .summary-count {
            font-size: 1.45rem;
            font-weight: 700;
            color: var(--feeder-text-strong);
            margin: 0;
            line-height: 1.2;
        }

        .courier-payment-update-ui .result-badge {
            display: inline-block;
            font-size: 12px;
            font-weight: 600;
            border-radius: 999px;
            padding: 0.2rem 0.65rem;
        }

        .courier-payment-update-ui .result-badge.is-matched {
            color: var(--feeder-tone-info);
            background: rgba(3, 105, 161, 0.1);
        }

        .courier-payment-update-ui .result-badge.is-unmatched {
            color: var(--feeder-tone-warning);
            background: rgba(180, 83, 9, 0.12);
        }

        .courier-payment-update-ui .result-badge.is-duplicate {
            color: var(--feeder-tone-violet);
            background: rgba(124, 58, 237, 0.1);
        }

        .courier-payment-update-ui .mock-banner {
            font-size: 12px;
            font-weight: 600;
            color: var(--feeder-text-soft);
        }

        .courier-payment-update-ui .field-error {
            display: none;
            font-size: 12px;
            color: var(--feeder-tone-danger);
            margin-top: 0.25rem;
        }

        .courier-payment-update-ui .field-error.is-visible {
            display: block;
        }

        .courier-payment-update-ui .is-invalid-field {
            border-color: #fca5a5 !important;
        }

        .courier-payment-update-ui .processing-progress {
            border: 1px solid var(--feeder-border);
            border-radius: 10px;
            background: var(--feeder-surface-muted);
            padding: 0.85rem 1rem;
        }

        .courier-payment-update-ui .processing-progress.is-error {
            border-color: rgba(185, 28, 28, 0.25);
            background: var(--feeder-tone-danger-bg);
        }

        .courier-payment-update-ui .processing-progress.is-success {
            border-color: rgba(21, 128, 61, 0.25);
            background: var(--feeder-tone-success-bg);
        }

        .courier-payment-update-ui .processing-progress .progress {
            height: 0.55rem;
            background: var(--feeder-surface-strong);
        }

        .courier-payment-update-ui .processing-progress .progress-bar {
            background: #0f766e;
        }

        .courier-payment-update-ui .processing-progress.is-error .progress-bar {
            background: #b91c1c;
        }

        .courier-payment-update-ui .processing-progress.is-success .progress-bar {
            background: #15803d;
        }

        .courier-payment-update-ui .preview-pagination-meta {
            font-size: 13px;
            color: var(--feeder-text-soft);
        }

        .courier-payment-update-ui .import-ref {
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
            font-size: 12px;
            color: var(--feeder-text-strong);
        }

        .courier-payment-update-ui .history-status-pill {
            display: inline-flex;
            align-items: center;
            border-radius: 999px;
            padding: 0.2rem 0.7rem;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 0.03em;
            text-transform: uppercase;
            background: var(--feeder-surface-strong);
            color: var(--feeder-text);
            white-space: nowrap;
        }

        .courier-payment-update-ui .history-status-pill.is-previewed {
            background: rgba(3, 105, 161, 0.12);
            color: var(--feeder-tone-info);
        }

        .courier-payment-update-ui .history-status-pill.is-failed {
            background: rgba(185, 28, 28, 0.12);
            color: var(--feeder-tone-danger);
        }

        .courier-payment-update-ui .history-status-pill.is-confirmed {
            background: rgba(21, 128, 61, 0.12);
            color: var(--feeder-tone-success);
        }

        .courier-payment-update-ui .history-counts {
            font-size: 12px;
            color: var(--feeder-text-soft);
            line-height: 1.35;
        }

        .courier-payment-update-ui .history-counts .history-counts-label {
            display: block;
            font-size: 11px;
            font-weight: 600;
            color: var(--feeder-text-soft);
            margin-bottom: 0.1rem;
        }
    </style>
@endpush

@section('content')
    <div
        class="main-content-container overflow-hidden courier-payment-update-ui"
        id="adminCourierPaymentUpdatePage"
        data-courier-services='@json($courierServices)'
        data-upload-url="{{ $uploadUrl }}"
        data-file-summary-url="{{ $fileSummaryUrl }}"
        data-template-url="{{ $templateUrl }}"
        data-preview-show-url-template="{{ $previewShowUrlTemplate }}"
        data-confirm-url-template="{{ $confirmUrlTemplate }}"
        data-apply-url-template="{{ $applyUrlTemplate ?? url('/payments/courier-update/imports/__IMPORT__/rows/__ROW__/apply') }}"
        data-summary-url-template="{{ $summaryUrlTemplate }}"
    >
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-2 mt-1">
            <div>
                <h3 class="mb-1">Courier Payment Update</h3>
                <p class="fs-15 text-body mb-0">
                    Upload and process courier payment files to confirm successfully delivered orders.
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
                    <span class="text-body fs-14">Payments</span>
                </li>
                <li class="breadcrumb-item active" aria-current="page">
                    <span class="text-secondary">Courier Payment Update</span>
                </li>
            </ol>
        </nav>

        {{-- Selection + invoice summary + upload --}}
        <div class="card bg-white rounded-10 border border-white mb-4">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-1">Process Courier Payment File</h4>
                <div class="fs-13 text-body">
                    Select a courier service, then upload a payment file.
                    Order count, collected COD, and delivery charge are loaded from that file.
                    A single invoice file may include orders belonging to multiple suppliers.
                </div>
            </div>

            <div class="p-20">
                {{-- Step 1 + Step 2 --}}
                <div class="row g-3 mb-4 align-items-start">
                    <div class="col-12 col-lg-6">
                        <div class="step-label">Step 1</div>
                        <label class="label" for="courierPaymentCourierService">Courier Service</label>
                        <select class="form-select form-control" id="courierPaymentCourierService" name="courier_service">
                            <option value="">Select courier service</option>
                            @foreach ($courierServices as $service)
                                <option
                                    value="{{ $service['id'] }}"
                                    data-format="{{ $service['template_format'] }}"
                                    data-format-id="{{ $service['format_id'] ?? '' }}"
                                    data-courier-code="{{ $service['courier_code'] ?? '' }}"
                                    data-currency="{{ $service['currency'] }}"
                                    data-name="{{ $service['name'] }}"
                                    data-format-label="{{ $service['format_label'] ?? '' }}"
                                    data-template-available="{{ ! empty($service['template_available']) ? '1' : '0' }}"
                                    data-template-unavailable-reason="{{ $service['template_unavailable_reason'] ?? '' }}"
                                >
                                    {{ $service['name'] }}
                                </option>
                            @endforeach
                        </select>
                        <small class="text-muted d-block mt-1">
                            The selected courier service scopes shipment matching. Import files use the Feeder template unless a verified native courier invoice format is registered.
                        </small>
                        <div class="mt-2" id="courierPaymentFormatDisplay" hidden>
                            <div class="d-flex align-items-center gap-2 flex-wrap">
                                <span class="format-pill" id="courierPaymentFormatPill">—</span>
                                <span class="fs-13 text-body" id="courierPaymentFormatHint">
                                    Download the Feeder import template before preparing the payment file.
                                </span>
                            </div>
                        </div>
                    </div>

                    <div class="col-12 col-lg-6" id="courierPaymentTemplateSection" hidden>
                        <div class="step-label">Step 2</div>
                        <div class="template-actions d-flex flex-wrap justify-content-between align-items-center gap-3 h-100">
                            <div>
                                <div class="fw-semibold fs-14 mb-1">Download Template</div>
                                <p class="fs-13 text-body mb-0" id="courierPaymentTemplateCopy">
                                    Download the Feeder import template for the selected courier service.
                                </p>
                            </div>
                            <button type="button" class="btn btn-outline-primary" id="courierPaymentDownloadTemplateBtn">
                                Download Template
                            </button>
                        </div>
                        <small class="text-muted d-block mt-2" id="courierPaymentTemplateFootnote">
                            Feeder import template — not a native Royal / TransExpress / Fardar invoice export.
                        </small>
                    </div>
                </div>

                {{-- Step 3: Invoice totals loaded from the uploaded file --}}
                <div class="mb-4">
                    <div class="step-label">Step 3</div>
                    <div class="invoice-summary-panel" id="courierPaymentInvoiceSummary">
                        <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
                            <div>
                                <h5 class="fs-16 mb-1">
                                    Invoice Totals
                                    <span class="file-derived-badge">From file</span>
                                </h5>
                                <p class="fs-13 text-body mb-0">
                                    Loaded when a CSV or Excel file is selected.
                                    Net income is total collected COD minus delivery charge. Amounts stay editable before preview.
                                </p>
                            </div>
                            <span class="mock-banner" id="courierPaymentCurrencyHint">Currency follows the selected courier service</span>
                        </div>

                        <div class="row g-3">
                            <div class="col-12 col-md-6 col-xl-3">
                                <label class="label" for="courierPaymentOrderCount">
                                    Order Count
                                    <span class="file-derived-badge">From file</span>
                                </label>
                                <input
                                    type="number"
                                    class="form-control"
                                    id="courierPaymentOrderCount"
                                    name="order_count"
                                    min="0"
                                    step="1"
                                    inputmode="numeric"
                                    placeholder="0"
                                    autocomplete="off"
                                >
                                <small class="text-muted d-block mt-1">
                                    DELIVERED rows eligible for matching (editable if needed).
                                </small>
                                <div class="field-error" id="courierPaymentOrderCountError" role="alert">
                                    Enter a whole number greater than or equal to 0.
                                </div>
                            </div>

                            <div class="col-12 col-md-6 col-xl-3">
                                <label class="label" for="courierPaymentTotalCollectedCod">
                                    Total Collected COD
                                    <span class="file-derived-badge">From file</span>
                                    <span class="text-muted fw-normal" id="courierPaymentCodCurrencyLabel"></span>
                                </label>
                                <input
                                    type="number"
                                    class="form-control"
                                    id="courierPaymentTotalCollectedCod"
                                    name="total_collected_cod"
                                    min="0"
                                    step="0.01"
                                    inputmode="decimal"
                                    placeholder="0.00"
                                    autocomplete="off"
                                >
                                <small class="text-muted d-block mt-1">
                                    Sum of collected COD / amount in the file.
                                </small>
                                <div class="field-error" id="courierPaymentTotalCollectedCodError" role="alert">
                                    Enter a non-negative amount.
                                </div>
                            </div>

                            <div class="col-12 col-md-6 col-xl-3">
                                <label class="label" for="courierPaymentDeliveryCharge">
                                    Delivery Charge
                                    <span class="file-derived-badge">From file</span>
                                    <span class="text-muted fw-normal" id="courierPaymentChargeCurrencyLabel"></span>
                                </label>
                                <input
                                    type="number"
                                    class="form-control"
                                    id="courierPaymentDeliveryCharge"
                                    name="delivery_charge"
                                    min="0"
                                    step="0.01"
                                    inputmode="decimal"
                                    placeholder="0.00"
                                    autocomplete="off"
                                >
                                <small class="text-muted d-block mt-1">
                                    Sum of courier charge in the file.
                                </small>
                                <div class="field-error" id="courierPaymentDeliveryChargeError" role="alert">
                                    Enter a non-negative amount.
                                </div>
                            </div>

                            <div class="col-12 col-md-6 col-xl-3">
                                <label class="label" for="courierPaymentNetIncome">
                                    Net Income
                                    <span class="calculated-badge">Calculated</span>
                                </label>
                                <div
                                    class="net-income-display is-empty"
                                    id="courierPaymentNetIncome"
                                    role="status"
                                    aria-live="polite"
                                    aria-readonly="true"
                                >
                                    —
                                </div>
                                <small class="text-muted d-block mt-1">
                                    Total Collected COD − Delivery Charge
                                </small>
                            </div>
                        </div>
                    </div>
                </div>

                {{-- Step 4: Upload + file-derived summary --}}
                <div class="mb-3">
                    <div class="step-label">Step 4</div>
                    <label class="label" for="courierPaymentExcelFile">Upload Courier Payment File</label>
                    <div class="upload-dropzone mb-2">
                        <span class="material-symbols-outlined d-block mb-2" aria-hidden="true">upload_file</span>
                        <p class="fs-14 fw-semibold mb-1">Courier invoice / payment file</p>
                        <p class="fs-13 text-body mb-3" id="courierPaymentAcceptHint">
                            Select a courier service to see the expected file type.
                        </p>
                        <input
                            type="file"
                            class="form-control mx-auto"
                            style="max-width: 420px;"
                            id="courierPaymentExcelFile"
                            name="courier_payment_file"
                            accept=".xlsx,.xls,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/vnd.ms-excel,text/csv"
                            disabled
                        >
                    </div>
                    <small class="text-muted d-block mb-3">
                        Upload builds a read-only reconciliation preview only. One file may contain orders from multiple suppliers.
                        CSV and Excel files load Step 3 as soon as the file is selected.
                    </small>

                    <div class="file-summary-panel" id="courierPaymentFileSummaryPanel" hidden>
                        <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
                            <div>
                                <h5 class="fs-16 mb-1">
                                    Courier Invoice File Summary
                                    <span class="file-derived-badge">From file</span>
                                </h5>
                                <p class="fs-13 text-body mb-0">
                                    Values derived from the selected courier invoice file. Blank and header rows are excluded.
                                    Collected COD and delivery charge are summed from the invoice columns when those columns are present.
                                </p>
                            </div>
                            <span class="mock-banner" id="courierPaymentFileSummarySource">Awaiting file</span>
                        </div>

                        <div class="file-summary-grid" id="courierPaymentFileSummaryGrid" hidden>
                            <div class="file-summary-item">
                                <div class="file-summary-label">Total data rows</div>
                                <p class="file-summary-value" id="courierPaymentFileSummaryTotalRows">—</p>
                            </div>
                            <div class="file-summary-item">
                                <div class="file-summary-label">DELIVERED (eligible)</div>
                                <p class="file-summary-value" id="courierPaymentFileSummaryDelivered">—</p>
                            </div>
                            <div class="file-summary-item">
                                <div class="file-summary-label">Returned or unclear status</div>
                                <p class="file-summary-value" id="courierPaymentFileSummarySkipped">—</p>
                            </div>
                            <div class="file-summary-item">
                                <div class="file-summary-label">Invalid tracking</div>
                                <p class="file-summary-value" id="courierPaymentFileSummaryInvalid">—</p>
                            </div>
                            <div class="file-summary-item">
                                <div class="file-summary-label">Duplicate tracking</div>
                                <p class="file-summary-value" id="courierPaymentFileSummaryDuplicate">—</p>
                            </div>
                            <div class="file-summary-item">
                                <div class="file-summary-label">COD total (file)</div>
                                <p class="file-summary-value is-unavailable" id="courierPaymentFileSummaryCod">Not available from this file format</p>
                            </div>
                            <div class="file-summary-item">
                                <div class="file-summary-label">Delivery charge total (file)</div>
                                <p class="file-summary-value is-unavailable" id="courierPaymentFileSummaryCharge">Not available from this file format</p>
                            </div>
                        </div>

                        <p class="file-summary-pending" id="courierPaymentFileSummaryPending" role="status">
                            Reading the invoice file…
                        </p>
                        <p class="file-summary-error" id="courierPaymentFileSummaryError" role="alert"></p>
                    </div>
                </div>

                {{-- Step 5: Preview --}}
                <div class="d-flex flex-wrap gap-2 align-items-center">
                    <div class="step-label w-100 mb-0">Step 5</div>
                    <button type="button" class="btn btn-primary text-white" id="courierPaymentPreviewBtn" disabled>
                        Preview Import
                    </button>
                    <span class="mock-banner" id="courierPaymentPreviewHint">
                        Select a courier service, complete the invoice summary, and choose a file to preview.
                    </span>
                </div>

                <div
                    class="processing-progress mt-3 d-none"
                    id="courierPaymentProgressPanel"
                    role="status"
                    aria-live="polite"
                    hidden
                >
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                        <span class="fs-13 fw-semibold text-body" id="courierPaymentProgressStatus">
                            Preparing upload…
                        </span>
                        <span class="fs-13 fw-bold text-body" id="courierPaymentProgressPercent">0%</span>
                    </div>
                    <div class="progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" id="courierPaymentProgressBarWrap">
                        <div class="progress-bar" id="courierPaymentProgressBar" style="width: 0%;"></div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Read-only preview / reconciliation (shown after Preview Import) --}}
        <div class="d-none" id="courierPaymentPreviewArea" aria-live="polite">
            <div class="card bg-white rounded-10 border border-white mb-4" id="courierPaymentMockResultArea">
                <div class="p-20 border-bottom d-flex justify-content-between align-items-start flex-wrap gap-2">
                    <div>
                        <h4 class="fs-18 mb-1">Import Preview / Reconciliation</h4>
                        <div class="fs-13 text-body" id="courierPaymentPreviewIntro">
                            Preview of imported rows and match results. Uploading or matching a waybill does not change order status.
                            Order amount and the Feeder courier charge stay booking values. File remittance amounts are stored only when the file provides them.
                        </div>
                    </div>
                    <span class="mock-banner" id="courierPaymentPreviewBanner">Read-only preview</span>
                </div>

                <div class="p-20">
                    <div class="result-summary-cards mb-3" role="group" aria-label="Import preview summary">
                        <div class="result-summary-card">
                            <div class="summary-label">Total Rows Imported</div>
                            <p class="summary-count" id="courierPaymentSummaryRows">{{ number_format((int) $summaryCounts['rows_in_file']) }}</p>
                        </div>
                        <div class="result-summary-card">
                            <div class="summary-label">Matched Orders</div>
                            <p class="summary-count" id="courierPaymentSummaryMatched">{{ number_format((int) $summaryCounts['matched']) }}</p>
                        </div>
                        <div class="result-summary-card">
                            <div class="summary-label">Unmatched Orders</div>
                            <p class="summary-count" id="courierPaymentSummaryUnmatched">{{ number_format((int) $summaryCounts['unmatched']) }}</p>
                        </div>
                        <div class="result-summary-card">
                            <div class="summary-label">Duplicate Rows</div>
                            <p class="summary-count" id="courierPaymentSummaryDuplicate">{{ number_format((int) $summaryCounts['duplicate']) }}</p>
                        </div>
                        <div class="result-summary-card">
                            <div class="summary-label">Invalid Rows</div>
                            <p class="summary-count" id="courierPaymentSummaryInvalid">0</p>
                        </div>
                        <div class="result-summary-card">
                            <div class="summary-label">Already Applied</div>
                            <p class="summary-count" id="courierPaymentSummaryAlreadyApplied">0</p>
                        </div>
                    </div>

                    <div class="alert alert-light border mb-3" role="note" id="courierPaymentReconcileNotes">
                        <p class="fs-13 text-body mb-0">
                            This preview does not change order statuses or record courier payment receipt.
                            Unmatched and Duplicate rows require review and do not automatically change an order.
                            A single invoice file can include orders belonging to multiple suppliers.
                        </p>
                    </div>

                    <div class="mb-3" id="courierPaymentMockResultTable">
                        <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-2">
                            <div>
                                <h5 class="fs-16 mb-1">Delivered Order Preview</h5>
                                <div class="fs-13 text-body mb-0">
                                    Waybill matches scoped to the selected courier service. Order details come from Feeder records when a match is resolved.
                                </div>
                            </div>
                            <label class="fs-13 text-body mb-0" for="courierPaymentResultFilter">Row filter</label>
                            <select class="form-select form-select-sm" id="courierPaymentResultFilter" style="max-width: 220px;">
                                <option value="">All rows</option>
                                <option value="MATCHED">Matched</option>
                                <option value="UNMATCHED">Unmatched</option>
                                <option value="DUPLICATE">Duplicate</option>
                                <option value="INVALID">Invalid</option>
                                <option value="ALREADY_APPLIED">Already applied</option>
                            </select>
                        </div>

                        <div class="default-table-area table-contact-list mb-4">
                            <div class="table-responsive">
                            <table class="table align-middle w-100" id="courierPaymentResultsTable">
                                <thead>
                                    <tr>
                                        <th scope="col" class="fw-medium">Waybill Number</th>
                                        <th scope="col" class="fw-medium">Feeder Order Number</th>
                                        <th scope="col" class="fw-medium">Order Amount</th>
                                        <th scope="col" class="fw-medium">Feeder Courier Charge</th>
                                        <th scope="col" class="fw-medium">File Gross</th>
                                        <th scope="col" class="fw-medium">File Charge</th>
                                        <th scope="col" class="fw-medium">File Net</th>
                                        <th scope="col" class="fw-medium">Currency</th>
                                        <th scope="col" class="fw-medium">Business Date</th>
                                        <th scope="col" class="fw-medium">Match / Processing Result</th>
                                        <th scope="col" class="fw-medium">Apply</th>
                                    </tr>
                                </thead>
                                <tbody id="courierPaymentResultsBody">
                                    <tr id="courierPaymentResultsEmptyRow">
                                        <td colspan="11" class="text-body text-center py-4">
                                            Preview results will appear here after a successful upload.
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        </div>

                        <div class="mt-3" id="courierPaymentPagination"></div>
                    </div>

                    <div class="d-flex flex-wrap gap-2 align-items-center pt-2 border-top" id="courierPaymentConfirmBar">
                        <button type="button" class="btn btn-success text-white" id="courierPaymentConfirmBtn" disabled>
                            Confirm Processing
                        </button>
                        <span class="mock-banner" id="courierPaymentConfirmHint">
                            Preview the import first. Confirm Processing is enabled only when the preview has no blocking reasons.
                        </span>
                    </div>
                </div>
            </div>
        </div>

        {{-- Import history (persisted CourierReceiptImport records) --}}
        <div class="card bg-white rounded-10 border border-white mb-4" id="courier-import-history">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-1">Courier Invoice Import History</h4>
                <div class="fs-13 text-body">
                    Confirmed courier invoice files only.
                    Open the read-only summary for confirmation outcomes.
                </div>
            </div>
            <div class="p-20" id="courierImportHistoryPanel">
                @if ($importHistory && $importHistory->total() > 0)
                    <div class="default-table-area table-contact-list mb-4">
                        <div class="table-responsive">
                        <table class="table align-middle w-100" id="courierImportHistoryTable">
                            <thead>
                                <tr>
                                    <th scope="col" class="fw-medium">Import Ref</th>
                                    <th scope="col" class="fw-medium">Courier / Service</th>
                                    <th scope="col" class="fw-medium">Filename</th>
                                    <th scope="col" class="fw-medium">Uploaded</th>
                                    <th scope="col" class="fw-medium">Confirmed</th>
                                    <th scope="col" class="fw-medium">Status</th>
                                    <th scope="col" class="fw-medium">Preview Counts</th>
                                    <th scope="col" class="fw-medium">Confirmation Outcomes</th>
                                    <th scope="col" class="fw-medium text-end">Summary</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($importHistory as $historyImport)
                                    @php
                                        /** @var \Feeder\Core\Models\CourierReceiptImport $historyImport */
                                        $statusValue = $historyImport->status instanceof \Feeder\Core\Enums\CourierReceiptImportStatus
                                            ? $historyImport->status->value
                                            : (string) $historyImport->getRawOriginal('status');
                                        $statusClass = match ($statusValue) {
                                            \Feeder\Core\Enums\CourierReceiptImportStatus::PREVIEWED->value => 'is-previewed',
                                            \Feeder\Core\Enums\CourierReceiptImportStatus::FAILED->value => 'is-failed',
                                            \Feeder\Core\Enums\CourierReceiptImportStatus::CONFIRMED->value => 'is-confirmed',
                                            default => '',
                                        };
                                        $fullUuid = (string) $historyImport->uuid;
                                        $shortRef = strlen($fullUuid) > 8
                                            ? substr($fullUuid, 0, 8).'…'
                                            : $fullUuid;
                                        $courierLabel = trim(
                                            (string) ($historyImport->courierService?->courier?->name
                                                ?? $historyImport->courierService?->name
                                                ?? '—')
                                        );
                                        if ($historyImport->courierService?->name
                                            && $historyImport->courierService?->courier?->name
                                        ) {
                                            $courierLabel = $historyImport->courierService->courier->name
                                                .' / '.$historyImport->courierService->name;
                                        }
                                        $confirmationSummary = $historyImport->confirmation_summary;
                                        $hasConfirmationSummary = is_array($confirmationSummary);
                                        $summaryUrl = route('payments.courier.imports.summary', $historyImport);
                                    @endphp
                                    <tr data-import-uuid="{{ $fullUuid }}" data-import-status="{{ $statusValue }}">
                                        <td>
                                            <span class="import-ref" title="{{ $fullUuid }}">{{ $shortRef }}</span>
                                        </td>
                                        <td class="text-body">{{ $courierLabel }}</td>
                                        <td class="text-body">{{ $historyImport->original_filename ?: '—' }}</td>
                                        <td class="text-body">
                                            {{ optional($historyImport->created_at)->format('Y-m-d H:i') ?? '—' }}
                                        </td>
                                        <td class="text-body">
                                            {{ optional($historyImport->confirmed_at)->format('Y-m-d H:i') ?? '—' }}
                                        </td>
                                        <td>
                                            <span class="history-status-pill {{ $statusClass }}">{{ $statusValue }}</span>
                                        </td>
                                        <td>
                                            <div class="history-counts">
                                                <span class="history-counts-label">Rows / Matched / Unmatched / Dup</span>
                                                {{ number_format((int) $historyImport->file_row_count) }} / {{ number_format((int) $historyImport->matched_count) }} / {{ number_format((int) $historyImport->unmatched_count) }} / {{ number_format((int) $historyImport->duplicate_count) }}
                                            </div>
                                        </td>
                                        <td>
                                            @if ($hasConfirmationSummary)
                                                <div class="history-counts">
                                                    <span class="history-counts-label">Delivered / Skipped / Ineligible</span>
                                                    {{ number_format((int) ($confirmationSummary['delivered_count'] ?? 0)) }} / {{ number_format((int) ($confirmationSummary['skipped_count'] ?? 0)) }} / {{ number_format((int) ($confirmationSummary['ineligible_count'] ?? 0)) }}
                                                </div>
                                            @else
                                                <span class="text-muted fs-12">Not available</span>
                                            @endif
                                        </td>
                                        <td class="text-end">
                                            <a
                                                href="{{ $summaryUrl }}"
                                                class="btn btn-sm btn-light border courier-import-history-summary-link"
                                            >
                                                View Summary
                                            </a>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    </div>
                    <div id="courierImportHistoryPagination">
                        @include('partials.system-list-pagination', [
                            'paginator' => $importHistory,
                            'ariaLabel' => 'Courier import history pages',
                        ])
                    </div>
                @else
                    <div class="text-center text-muted py-4" id="courierImportHistoryEmpty">
                        No confirmed courier invoices yet.
                    </div>
                @endif
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script>
        (function () {
            const page = document.getElementById('adminCourierPaymentUpdatePage');
            if (!page) {
                return;
            }

            const uploadUrl = page.dataset.uploadUrl || '';
            const fileSummaryUrl = page.dataset.fileSummaryUrl || '';
            const templateUrl = page.dataset.templateUrl || '';
            const previewShowUrlTemplate = page.dataset.previewShowUrlTemplate || '';
            const confirmUrlTemplate = page.dataset.confirmUrlTemplate || '';
            const applyUrlTemplate = page.dataset.applyUrlTemplate || '';
            const summaryUrlTemplate = page.dataset.summaryUrlTemplate || '';
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

            const serviceEl = document.getElementById('courierPaymentCourierService');
            const formatDisplay = document.getElementById('courierPaymentFormatDisplay');
            const formatPill = document.getElementById('courierPaymentFormatPill');
            const formatHint = document.getElementById('courierPaymentFormatHint');
            const templateSection = document.getElementById('courierPaymentTemplateSection');
            const templateCopy = document.getElementById('courierPaymentTemplateCopy');
            const templateFootnote = document.getElementById('courierPaymentTemplateFootnote');
            const downloadBtn = document.getElementById('courierPaymentDownloadTemplateBtn');
            const orderCountEl = document.getElementById('courierPaymentOrderCount');
            const codEl = document.getElementById('courierPaymentTotalCollectedCod');
            const chargeEl = document.getElementById('courierPaymentDeliveryCharge');
            const netIncomeEl = document.getElementById('courierPaymentNetIncome');
            const currencyHint = document.getElementById('courierPaymentCurrencyHint');
            const codCurrencyLabel = document.getElementById('courierPaymentCodCurrencyLabel');
            const chargeCurrencyLabel = document.getElementById('courierPaymentChargeCurrencyLabel');
            const fileEl = document.getElementById('courierPaymentExcelFile');
            const acceptHint = document.getElementById('courierPaymentAcceptHint');
            const previewBtn = document.getElementById('courierPaymentPreviewBtn');
            const previewHint = document.getElementById('courierPaymentPreviewHint');
            const previewArea = document.getElementById('courierPaymentPreviewArea');
            const confirmBtn = document.getElementById('courierPaymentConfirmBtn');
            const confirmHint = document.getElementById('courierPaymentConfirmHint');
            const reconcileNotes = document.getElementById('courierPaymentReconcileNotes');
            const resultsBody = document.getElementById('courierPaymentResultsBody');
            const paginationHost = document.getElementById('courierPaymentPagination');
            const progressPanel = document.getElementById('courierPaymentProgressPanel');
            const progressStatus = document.getElementById('courierPaymentProgressStatus');
            const progressPercent = document.getElementById('courierPaymentProgressPercent');
            const progressBar = document.getElementById('courierPaymentProgressBar');
            const progressBarWrap = document.getElementById('courierPaymentProgressBarWrap');

            const orderCountError = document.getElementById('courierPaymentOrderCountError');
            const codError = document.getElementById('courierPaymentTotalCollectedCodError');
            const chargeError = document.getElementById('courierPaymentDeliveryChargeError');

            const fileSummaryPanel = document.getElementById('courierPaymentFileSummaryPanel');
            const fileSummaryGrid = document.getElementById('courierPaymentFileSummaryGrid');
            const fileSummaryPending = document.getElementById('courierPaymentFileSummaryPending');
            const fileSummaryError = document.getElementById('courierPaymentFileSummaryError');
            const fileSummarySource = document.getElementById('courierPaymentFileSummarySource');
            const fileSummaryTotalRows = document.getElementById('courierPaymentFileSummaryTotalRows');
            const fileSummaryDelivered = document.getElementById('courierPaymentFileSummaryDelivered');
            const fileSummarySkipped = document.getElementById('courierPaymentFileSummarySkipped');
            const fileSummaryInvalid = document.getElementById('courierPaymentFileSummaryInvalid');
            const fileSummaryDuplicate = document.getElementById('courierPaymentFileSummaryDuplicate');
            const fileSummaryCod = document.getElementById('courierPaymentFileSummaryCod');
            const fileSummaryCharge = document.getElementById('courierPaymentFileSummaryCharge');

            const FILE_SUMMARY_NOT_AVAILABLE = 'Not available from this file format';
            const PREVIEW_PER_PAGE = 25;
            let previewState = {
                importId: null,
                importStatus: null,
                rows: [],
                summary: null,
                reconciliation: null,
                deliveryStatusImport: false,
                page: 1,
                perPage: PREVIEW_PER_PAGE,
            };
            let resultFilter = '';
            let fileSummaryState = {
                summary: null,
                error: null,
                source: null,
                pendingXlsx: false,
                autoFilledOrderCount: false,
                autoFilledCod: false,
                autoFilledCharge: false,
            };
            let previewRequestInFlight = false;
            let confirmRequestInFlight = false;
            let fileSummaryRequestToken = 0;

            function selectedServiceOption() {
                return serviceEl.options[serviceEl.selectedIndex] || null;
            }

            function selectedFormat() {
                const option = selectedServiceOption();
                return option && option.value ? (option.dataset.format || '') : '';
            }

            function selectedCurrency() {
                const option = selectedServiceOption();
                return option && option.value ? (option.dataset.currency || 'LKR') : 'LKR';
            }

            function selectedServiceName() {
                const option = selectedServiceOption();
                return option && option.value ? (option.dataset.name || option.textContent || 'courier') : 'courier';
            }

            function templateAvailable() {
                const option = selectedServiceOption();
                return option && option.dataset.templateAvailable === '1';
            }

            function formatExtensionLabel(format) {
                return format ? ('.' + format) : '—';
            }

            function parseNonNegativeNumber(value) {
                if (value === '' || value === null || value === undefined) {
                    return null;
                }
                const number = Number(value);
                if (!Number.isFinite(number) || number < 0) {
                    return NaN;
                }
                return number;
            }

            function isWholeNonNegativeInteger(value) {
                if (value === '' || value === null || value === undefined) {
                    return null;
                }
                if (!/^\d+$/.test(String(value).trim())) {
                    return NaN;
                }
                return Number(value);
            }

            function formatMoney(amount, currency) {
                const formatted = Number(amount).toLocaleString(undefined, {
                    minimumFractionDigits: 2,
                    maximumFractionDigits: 2,
                });
                return currency + ' ' + formatted;
            }

            function setFieldValidity(input, errorEl, isValid) {
                if (!input || !errorEl) {
                    return;
                }
                if (isValid) {
                    input.classList.remove('is-invalid-field');
                    errorEl.classList.remove('is-visible');
                } else {
                    input.classList.add('is-invalid-field');
                    errorEl.classList.add('is-visible');
                }
            }

            function validateInvoiceSummary(showErrors) {
                const orderCount = isWholeNonNegativeInteger(orderCountEl.value);
                const cod = parseNonNegativeNumber(codEl.value);
                const charge = parseNonNegativeNumber(chargeEl.value);

                const orderCountValid = orderCount !== null && !Number.isNaN(orderCount);
                const codValid = cod !== null && !Number.isNaN(cod);
                const chargeValid = charge !== null && !Number.isNaN(charge);

                if (showErrors) {
                    setFieldValidity(orderCountEl, orderCountError, orderCountEl.value === '' || orderCountValid);
                    setFieldValidity(codEl, codError, codEl.value === '' || codValid);
                    setFieldValidity(chargeEl, chargeError, chargeEl.value === '' || chargeValid);
                }

                return {
                    ready: orderCountValid && codValid && chargeValid,
                    orderCount: orderCountValid ? orderCount : null,
                    cod: codValid ? cod : null,
                    charge: chargeValid ? charge : null,
                };
            }

            function updateNetIncome() {
                const currency = selectedCurrency();
                const cod = parseNonNegativeNumber(codEl.value);
                const charge = parseNonNegativeNumber(chargeEl.value);

                if (cod === null || charge === null || Number.isNaN(cod) || Number.isNaN(charge)) {
                    netIncomeEl.textContent = '—';
                    netIncomeEl.classList.add('is-empty');
                    return;
                }

                const net = cod - charge;
                netIncomeEl.textContent = formatMoney(net, currency);
                netIncomeEl.classList.remove('is-empty');
            }

            function updateCurrencyLabels() {
                const hasService = Boolean(serviceEl.value);
                const currency = selectedCurrency();

                if (hasService) {
                    currencyHint.textContent = 'Amounts in ' + currency;
                    codCurrencyLabel.textContent = '(' + currency + ')';
                    chargeCurrencyLabel.textContent = '(' + currency + ')';
                } else {
                    currencyHint.textContent = 'Currency follows the selected courier service';
                    codCurrencyLabel.textContent = '';
                    chargeCurrencyLabel.textContent = '';
                }
            }

            function isRoyalExpressNativeFormat() {
                return deliveryStatusNativeKind() === 'royal';
            }

            function isTransExpressNativeFormat() {
                return deliveryStatusNativeKind() === 'transexpress';
            }

            function isFardarNativeFormat() {
                return deliveryStatusNativeKind() === 'fardar';
            }

            function isDeliveryStatusNativeFormat() {
                return deliveryStatusNativeKind() !== null;
            }

            function deliveryStatusNativeKind() {
                const option = selectedServiceOption();
                if (!option) {
                    return null;
                }
                const formatId = option.dataset.formatId || '';
                const code = (option.dataset.courierCode || '').toUpperCase();
                if (formatId === 'ROYAL_EXPRESS_INVOICE_V1' || code === 'ROYAL') {
                    return 'royal';
                }
                if (formatId === 'TRANSEXPRESS_INVOICE_V1' || code === 'TRANSEXPRESS') {
                    return 'transexpress';
                }
                if (formatId === 'FARDAR_INVOICE_V1' || code === 'FARDAR') {
                    return 'fardar';
                }
                return null;
            }

            function nativeTemplateCopy(nativeKind, format) {
                const serviceName = selectedServiceName();
                const ext = formatExtensionLabel(format);
                if (nativeKind === 'royal') {
                    return 'Download the Royal Express delivery-report column sample for '
                        + serviceName + ' (' + ext + ').';
                }
                if (nativeKind === 'transexpress') {
                    return 'Download the TransExpress delivery-report column sample for '
                        + serviceName + ' (' + ext + ').';
                }
                if (nativeKind === 'fardar') {
                    return 'Download the Fardar delivery-report column sample for '
                        + serviceName + ' (' + ext + ').';
                }
                return 'Download the Feeder import template for ' + serviceName + ' (' + ext + ').';
            }

            function nativeTemplateFootnote(nativeKind) {
                if (nativeKind === 'royal') {
                    return 'Native Royal Express invoice — processes DELIVERED waybills only. Collected COD and Delivery Charge are stored when present and are not the Feeder courier fee.';
                }
                if (nativeKind === 'transexpress') {
                    return 'Native TransExpress invoice — processes Delivered waybills only. Payable is the file net when present. Order Date is not a remittance date.';
                }
                if (nativeKind === 'fardar') {
                    return 'Native Fardar invoice — processes Delivered waybills only. Amount and Delivery Fee are stored when present. Commission and return fee are not subtracted.';
                }
                return 'Feeder import template — not a native Royal / TransExpress / Fardar invoice export.';
            }

            function nativeAcceptHint(nativeKind) {
                const serviceName = selectedServiceName();
                if (nativeKind === 'royal') {
                    return 'Accepted for ' + serviceName
                        + ': .csv and .xlsx (Royal Express delivery report with Waybill Number + Status).';
                }
                if (nativeKind === 'transexpress') {
                    return 'Accepted for ' + serviceName
                        + ': .csv and .xlsx (TransExpress delivery report with Waybill ID + Order Status).';
                }
                if (nativeKind === 'fardar') {
                    return 'Accepted for ' + serviceName
                        + ': .csv and .xlsx (Fardar delivery report with Waybill ID + Delivery Status).';
                }
                return 'Accepted for ' + serviceName + ': .csv and .xlsx (Feeder template).';
            }

            function clearFileSummary() {
                fileSummaryRequestToken += 1;
                fileSummaryState = {
                    summary: null,
                    error: null,
                    source: null,
                    pendingXlsx: false,
                    autoFilledOrderCount: false,
                    autoFilledCod: false,
                    autoFilledCharge: false,
                };
                if (fileSummaryPanel) {
                    fileSummaryPanel.hidden = true;
                }
                if (fileSummaryGrid) {
                    fileSummaryGrid.hidden = true;
                }
                if (fileSummaryPending) {
                    fileSummaryPending.classList.remove('is-visible');
                }
                if (fileSummaryError) {
                    fileSummaryError.classList.remove('is-visible');
                    fileSummaryError.textContent = '';
                }
                if (fileSummarySource) {
                    fileSummarySource.textContent = 'Awaiting file';
                }
                [
                    fileSummaryTotalRows,
                    fileSummaryDelivered,
                    fileSummarySkipped,
                    fileSummaryInvalid,
                    fileSummaryDuplicate,
                ].forEach(function (el) {
                    if (el) {
                        el.textContent = '—';
                        el.classList.remove('is-unavailable');
                    }
                });
                if (fileSummaryCod) {
                    fileSummaryCod.textContent = FILE_SUMMARY_NOT_AVAILABLE;
                    fileSummaryCod.classList.add('is-unavailable');
                }
                if (fileSummaryCharge) {
                    fileSummaryCharge.textContent = FILE_SUMMARY_NOT_AVAILABLE;
                    fileSummaryCharge.classList.add('is-unavailable');
                }
            }

            function resetInvoiceTotals() {
                if (orderCountEl) {
                    orderCountEl.value = '';
                }
                if (codEl) {
                    codEl.value = '';
                }
                if (chargeEl) {
                    chargeEl.value = '';
                }
                fileSummaryState.autoFilledOrderCount = false;
                fileSummaryState.autoFilledCod = false;
                fileSummaryState.autoFilledCharge = false;
                updateNetIncome();
            }

            function clearStaleFileSummaryOnFileChange() {
                clearFileSummary();
                resetInvoiceTotals();
            }

            function alignInvoiceTotalsWithSelectedFile() {
                const file = fileEl && fileEl.files && fileEl.files[0] ? fileEl.files[0] : null;
                if (!file) {
                    resetInvoiceTotals();
                    return;
                }
                resetInvoiceTotals();
                summarizeSelectedFile();
            }

            function renderFileSummary(summary, sourceLabel, errorMessage, pendingXlsx) {
                if (!fileSummaryPanel) {
                    return;
                }

                fileSummaryPanel.hidden = false;
                fileSummaryState.summary = summary || null;
                fileSummaryState.error = errorMessage || null;
                fileSummaryState.source = sourceLabel || null;
                fileSummaryState.pendingXlsx = Boolean(pendingXlsx);

                if (fileSummarySource) {
                    fileSummarySource.textContent = sourceLabel || (errorMessage ? 'Validation failed' : 'Awaiting file');
                }

                if (fileSummaryError) {
                    if (errorMessage) {
                        fileSummaryError.textContent = errorMessage;
                        fileSummaryError.classList.add('is-visible');
                    } else {
                        fileSummaryError.textContent = '';
                        fileSummaryError.classList.remove('is-visible');
                    }
                }

                if (fileSummaryPending) {
                    if (pendingXlsx && !summary && !errorMessage) {
                        fileSummaryPending.classList.add('is-visible');
                    } else {
                        fileSummaryPending.classList.remove('is-visible');
                    }
                }

                if (!summary) {
                    if (fileSummaryGrid) {
                        fileSummaryGrid.hidden = true;
                    }
                    return;
                }

                if (fileSummaryGrid) {
                    fileSummaryGrid.hidden = false;
                }

                if (fileSummaryTotalRows) {
                    fileSummaryTotalRows.textContent = Number(summary.total_data_rows || 0).toLocaleString();
                }
                if (fileSummaryDelivered) {
                    fileSummaryDelivered.textContent = Number(summary.delivered_eligible_rows || 0).toLocaleString();
                }
                if (fileSummarySkipped) {
                    fileSummarySkipped.textContent = Number(summary.non_delivered_skipped_rows || 0).toLocaleString();
                }
                if (fileSummaryInvalid) {
                    fileSummaryInvalid.textContent = Number(summary.invalid_tracking_rows || 0).toLocaleString();
                }
                if (fileSummaryDuplicate) {
                    fileSummaryDuplicate.textContent = Number(summary.duplicate_tracking_rows || 0).toLocaleString();
                }

                if (fileSummaryCod) {
                    if (summary.cod_total_available && summary.cod_total !== null && summary.cod_total !== undefined) {
                        fileSummaryCod.textContent = formatMoney(summary.cod_total, selectedCurrency());
                        fileSummaryCod.classList.remove('is-unavailable');
                    } else {
                        fileSummaryCod.textContent = FILE_SUMMARY_NOT_AVAILABLE;
                        fileSummaryCod.classList.add('is-unavailable');
                    }
                }

                if (fileSummaryCharge) {
                    if (summary.delivery_charge_total_available
                        && summary.delivery_charge_total !== null
                        && summary.delivery_charge_total !== undefined
                    ) {
                        fileSummaryCharge.textContent = formatMoney(summary.delivery_charge_total, selectedCurrency());
                        fileSummaryCharge.classList.remove('is-unavailable');
                    } else {
                        fileSummaryCharge.textContent = FILE_SUMMARY_NOT_AVAILABLE;
                        fileSummaryCharge.classList.add('is-unavailable');
                    }
                }

                applyInvoiceTotalsFromSummary(summary);
            }

            function moneyInputValue(amount) {
                const number = Number(amount);
                if (!Number.isFinite(number) || number < 0) {
                    return null;
                }
                return number.toFixed(2);
            }

            function applyInvoiceTotalsFromSummary(summary) {
                if (!summary) {
                    return;
                }

                if (orderCountEl) {
                    if (typeof summary.delivered_eligible_rows === 'number'
                        && !Number.isNaN(summary.delivered_eligible_rows)
                    ) {
                        orderCountEl.value = String(summary.delivered_eligible_rows);
                        fileSummaryState.autoFilledOrderCount = true;
                    } else {
                        orderCountEl.value = '';
                        fileSummaryState.autoFilledOrderCount = false;
                    }
                }

                if (codEl) {
                    const codValue = summary.cod_total_available
                        && summary.cod_total !== null
                        && summary.cod_total !== undefined
                        ? moneyInputValue(summary.cod_total)
                        : null;
                    if (codValue !== null) {
                        codEl.value = codValue;
                        fileSummaryState.autoFilledCod = true;
                    } else {
                        codEl.value = '';
                        fileSummaryState.autoFilledCod = false;
                    }
                }

                if (chargeEl) {
                    const chargeValue = summary.delivery_charge_total_available
                        && summary.delivery_charge_total !== null
                        && summary.delivery_charge_total !== undefined
                        ? moneyInputValue(summary.delivery_charge_total)
                        : null;
                    if (chargeValue !== null) {
                        chargeEl.value = chargeValue;
                        fileSummaryState.autoFilledCharge = true;
                    } else {
                        chargeEl.value = '';
                        fileSummaryState.autoFilledCharge = false;
                    }
                }

                updateNetIncome();
                updatePreviewButton(true);
            }

            function firstValidationMessage(payload) {
                const errors = payload && payload.errors ? payload.errors : {};
                const keys = Object.keys(errors);
                if (keys.length && errors[keys[0]] && errors[keys[0]][0]) {
                    return errors[keys[0]][0];
                }
                return (payload && payload.message) || 'The selected file could not be read for summary.';
            }

            async function summarizeSelectedFile() {
                const token = ++fileSummaryRequestToken;
                const file = fileEl.files && fileEl.files[0] ? fileEl.files[0] : null;
                const nativeKind = deliveryStatusNativeKind();

                if (!file || !serviceEl.value || !nativeKind) {
                    clearFileSummary();
                    return;
                }

                const extension = (file.name.split('.').pop() || '').toLowerCase();
                if (extension !== 'csv' && extension !== 'xlsx') {
                    renderFileSummary(
                        null,
                        'Validation failed',
                        'Unsupported file type. Upload a .csv or .xlsx file.',
                        false
                    );
                    return;
                }

                if (!fileSummaryUrl) {
                    renderFileSummary(null, 'Validation failed', 'File summary is unavailable.', false);
                    return;
                }

                renderFileSummary(null, 'Reading invoice file', null, true);

                const formData = new FormData();
                formData.append('courier_service', serviceEl.value);
                formData.append('file', file);

                try {
                    const response = await fetch(fileSummaryUrl, {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body: formData,
                        credentials: 'same-origin',
                    });
                    const payload = await response.json().catch(function () { return {}; });
                    if (token !== fileSummaryRequestToken) {
                        return;
                    }
                    if (!response.ok) {
                        renderFileSummary(null, 'Validation failed', firstValidationMessage(payload), false);
                        return;
                    }
                    const summary = payload.data && payload.data.file_summary ? payload.data.file_summary : null;
                    if (!summary) {
                        renderFileSummary(null, 'Validation failed', 'The selected file could not be summarized.', false);
                        return;
                    }
                    renderFileSummary(summary, 'Calculated from selected file', null, false);
                } catch (error) {
                    if (token !== fileSummaryRequestToken) {
                        return;
                    }
                    renderFileSummary(
                        null,
                        'Validation failed',
                        'The selected file could not be read for summary.',
                        false
                    );
                }
            }

            function updateCourierSelectionUi() {
                const format = selectedFormat();
                const hasService = Boolean(serviceEl.value);
                const option = selectedServiceOption();
                const available = templateAvailable();
                const formatLabel = option && option.dataset.formatLabel
                    ? option.dataset.formatLabel
                    : '';
                const unavailableReason = option && option.dataset.templateUnavailableReason
                    ? option.dataset.templateUnavailableReason
                    : 'No verified template is available for this courier.';
                const nativeKind = deliveryStatusNativeKind();
                const hadFile = Boolean(fileEl.files && fileEl.files.length > 0);

                if (hasService && format) {
                    formatDisplay.hidden = false;
                    templateSection.hidden = false;
                    formatPill.textContent = formatExtensionLabel(format).toUpperCase();
                    formatHint.textContent = formatLabel || 'Feeder import template';
                    templateCopy.textContent = available
                        ? nativeTemplateCopy(nativeKind, format)
                        : unavailableReason;
                    if (templateFootnote) {
                        templateFootnote.textContent = available
                            ? nativeTemplateFootnote(nativeKind)
                            : unavailableReason;
                    }
                    downloadBtn.disabled = !available;
                    acceptHint.textContent = nativeAcceptHint(nativeKind);
                    fileEl.disabled = false;
                    fileEl.accept = '.csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
                } else if (hasService && !format) {
                    formatDisplay.hidden = false;
                    templateSection.hidden = false;
                    formatPill.textContent = 'N/A';
                    formatHint.textContent = unavailableReason;
                    templateCopy.textContent = unavailableReason;
                    if (templateFootnote) {
                        templateFootnote.textContent = unavailableReason;
                    }
                    downloadBtn.disabled = true;
                    acceptHint.textContent = unavailableReason;
                    fileEl.disabled = true;
                    fileEl.value = '';
                } else {
                    formatDisplay.hidden = true;
                    templateSection.hidden = true;
                    acceptHint.textContent = 'Select a courier service to see the expected file type.';
                    fileEl.disabled = true;
                    fileEl.value = '';
                    downloadBtn.disabled = true;
                }

                updateCurrencyLabels();
                updateNetIncome();
                updatePreviewButton(false);
                hidePreview();
                clearStaleFileSummaryOnFileChange();
                if (hasService && format && hadFile && fileEl.files && fileEl.files.length > 0) {
                    summarizeSelectedFile();
                }
            }

            function hidePreview() {
                if (previewArea) {
                    previewArea.classList.add('d-none');
                }
                previewState = {
                    importId: null,
                    importStatus: null,
                    rows: [],
                    summary: null,
                    reconciliation: null,
                    deliveryStatusImport: false,
                    page: 1,
                    perPage: PREVIEW_PER_PAGE,
                };
                updateConfirmUi('Preview the import first. Confirm Processing is enabled only when the preview has no blocking reasons.');
                if (paginationHost) {
                    paginationHost.innerHTML = '';
                }
            }

            function confirmationBlockedReasons() {
                const reconciliation = previewState.reconciliation || {};
                return Array.isArray(reconciliation.confirmation_blocked_reasons)
                    ? reconciliation.confirmation_blocked_reasons
                    : [];
            }

            function canConfirmPreview() {
                return Boolean(previewState.importId)
                    && previewState.importStatus === 'PREVIEWED'
                    && confirmationBlockedReasons().length === 0
                    && !confirmRequestInFlight;
            }

            function updateConfirmUi(hintText) {
                if (confirmBtn) {
                    confirmBtn.disabled = !canConfirmPreview();
                }
                if (confirmHint && typeof hintText === 'string') {
                    confirmHint.textContent = hintText;
                }
            }

            function confirmUrlForImport(importId) {
                if (!confirmUrlTemplate || !importId) {
                    return '';
                }
                return confirmUrlTemplate.replace('__IMPORT__', encodeURIComponent(importId));
            }

            function summaryUrlForImport(importId) {
                if (!summaryUrlTemplate || !importId) {
                    return '';
                }
                return summaryUrlTemplate.replace('__IMPORT__', encodeURIComponent(importId));
            }

            function previewShowUrlForImport(importId) {
                if (!previewShowUrlTemplate || !importId) {
                    return '';
                }
                return previewShowUrlTemplate.replace('__IMPORT__', encodeURIComponent(importId));
            }

            function updatePreviewButton(showErrors) {
                const validation = validateInvoiceSummary(showErrors);
                const ready = Boolean(serviceEl.value)
                    && Boolean(selectedFormat())
                    && validation.ready
                    && Boolean(fileEl.files && fileEl.files.length > 0)
                    && !previewRequestInFlight;

                previewBtn.disabled = !ready;

                if (previewRequestInFlight) {
                    return;
                }

                if (ready) {
                    previewHint.textContent = 'Ready to upload and preview reconciliation — no order statuses will change.';
                } else {
                    previewHint.textContent = 'Select a courier service, complete the invoice summary, and choose a file to preview.';
                }
            }

            function escapeHtml(value) {
                return String(value ?? '')
                    .replace(/&/g, '&amp;')
                    .replace(/</g, '&lt;')
                    .replace(/>/g, '&gt;')
                    .replace(/"/g, '&quot;')
                    .replace(/'/g, '&#39;');
            }

            function displayOrDash(value) {
                if (value === null || value === undefined || value === '') {
                    return '—';
                }
                return String(value);
            }

            function resultBadgeClass(result) {
                if (result === 'Matched') {
                    return 'is-matched';
                }
                if (result === 'Unmatched') {
                    return 'is-unmatched';
                }
                if (result === 'Duplicate') {
                    return 'is-duplicate';
                }
                if (result === 'Invalid' || result === 'Already applied') {
                    return 'is-unmatched';
                }
                if (result === 'Skipped') {
                    return 'is-unmatched';
                }
                return '';
            }

            function setProgressVisible(visible) {
                if (!progressPanel) {
                    return;
                }
                if (visible) {
                    progressPanel.classList.remove('d-none');
                    progressPanel.hidden = false;
                } else {
                    progressPanel.classList.add('d-none');
                    progressPanel.hidden = true;
                }
            }

            function setProgressState(percent, statusText, state) {
                const clamped = Math.max(0, Math.min(100, Math.round(Number(percent) || 0)));
                if (progressStatus) {
                    progressStatus.textContent = statusText;
                }
                if (progressPercent) {
                    progressPercent.textContent = clamped + '%';
                }
                if (progressBar) {
                    progressBar.style.width = clamped + '%';
                }
                if (progressBarWrap) {
                    progressBarWrap.setAttribute('aria-valuenow', String(clamped));
                }
                if (progressPanel) {
                    progressPanel.classList.remove('is-error', 'is-success');
                    if (state === 'error') {
                        progressPanel.classList.add('is-error');
                    } else if (state === 'success') {
                        progressPanel.classList.add('is-success');
                    }
                }
                setProgressVisible(true);
            }

            function renderSummaryAndNotes() {
                const summary = previewState.summary || {};
                const reconciliation = previewState.reconciliation || {};
                const deliveryStatusImport = previewState.deliveryStatusImport;

                document.getElementById('courierPaymentSummaryRows').textContent = Number(summary.rows_in_file || 0).toLocaleString();
                document.getElementById('courierPaymentSummaryMatched').textContent = Number(summary.matched || 0).toLocaleString();
                document.getElementById('courierPaymentSummaryUnmatched').textContent = Number(summary.unmatched || 0).toLocaleString();
                document.getElementById('courierPaymentSummaryDuplicate').textContent = Number(summary.duplicate || 0).toLocaleString();
                const invalidEl = document.getElementById('courierPaymentSummaryInvalid');
                const alreadyEl = document.getElementById('courierPaymentSummaryAlreadyApplied');
                if (invalidEl) {
                    invalidEl.textContent = Number(summary.invalid || 0).toLocaleString();
                }
                if (alreadyEl) {
                    alreadyEl.textContent = Number(summary.already_applied || 0).toLocaleString();
                }

                const notes = Array.isArray(reconciliation.notes) ? reconciliation.notes : [];
                const blocked = Array.isArray(reconciliation.confirmation_blocked_reasons)
                    ? reconciliation.confirmation_blocked_reasons
                    : [];
                let notesHtml = '<p class="fs-13 text-body mb-2">'
                    + (deliveryStatusImport
                        ? 'Delivery-status preview: a matched DISPATCHED order becomes DELIVERED only when Apply or Confirm Processing succeeds. '
                            + 'File gross, charge, and net are stored only from columns the file contains. '
                            + 'They are not used as the Feeder courier fee and do not settle supplier or reseller payments.'
                        : ('This preview does not change order statuses or record courier payment receipt. '
                            + 'Totals reconcile: <strong>'
                            + (reconciliation.totals_reconcile ? 'Yes' : 'No')
                            + '</strong>.'))
                    + '</p>';
                if (deliveryStatusImport && Number(summary.skipped || 0) > 0) {
                    notesHtml += '<p class="fs-13 text-body mb-2">Rows without an explicit DELIVERED status: <strong>'
                        + Number(summary.skipped || 0).toLocaleString()
                        + '</strong>. A matched row is confirmed as RETURNED. An empty status blocks the import.</p>';
                }
                if (notes.length) {
                    notesHtml += '<ul class="fs-13 text-body mb-0">';
                    notes.forEach(function (note) {
                        notesHtml += '<li>' + escapeHtml(note) + '</li>';
                    });
                    notesHtml += '</ul>';
                }
                if (blocked.length) {
                    notesHtml += '<p class="fs-12 text-muted mt-2 mb-0">Confirmation blocked reasons: '
                        + escapeHtml(blocked.join(', '))
                        + '</p>';
                }
                if (reconcileNotes) {
                    reconcileNotes.innerHTML = notesHtml;
                }
            }

            function filteredPreviewRows() {
                const rows = previewState.rows || [];
                if (!resultFilter) {
                    return rows;
                }
                return rows.filter(function (row) {
                    return (row.match_result || '') === resultFilter;
                });
            }

            function moneyOrDash(value) {
                return value === null || value === undefined || value === '' ? '—' : String(value);
            }

            function applyUrlForRow(importId, rowNumber) {
                if (!applyUrlTemplate || !importId || !rowNumber) {
                    return '';
                }
                return applyUrlTemplate
                    .replace('__IMPORT__', encodeURIComponent(importId))
                    .replace('__ROW__', encodeURIComponent(String(rowNumber)));
            }

            function compactPreviewPages(currentPage, lastPage) {
                const edge = 2;
                if (lastPage < 1) {
                    return [];
                }

                const current = Math.max(1, Math.min(currentPage, lastPage));
                const included = [];
                for (let page = 1; page <= lastPage; page += 1) {
                    const nearStart = page <= edge;
                    const nearEnd = page > lastPage - edge;
                    const nearCurrent = Math.abs(page - current) <= 1;
                    if (nearStart || nearEnd || nearCurrent) {
                        included.push(page);
                    }
                }

                const pages = [];
                let previous = null;
                included.forEach(function (page) {
                    if (previous !== null && page > previous + 1) {
                        pages.push('...');
                    }
                    pages.push(page);
                    previous = page;
                });

                return pages;
            }

            function renderPreviewPage() {
                const rows = filteredPreviewRows();
                const total = rows.length;
                const perPage = Math.max(1, previewState.perPage || PREVIEW_PER_PAGE);
                const totalPages = Math.max(1, Math.ceil(total / perPage) || 1);
                if (previewState.page > totalPages) {
                    previewState.page = totalPages;
                }
                if (previewState.page < 1) {
                    previewState.page = 1;
                }

                const start = (previewState.page - 1) * perPage;
                const pageRows = rows.slice(start, start + perPage);

                if (!resultsBody) {
                    return;
                }

                if (!total) {
                    resultsBody.innerHTML = '<tr><td colspan="11" class="text-body text-center py-4">No rows for this filter.</td></tr>';
                    if (paginationHost) {
                        paginationHost.innerHTML = '';
                    }
                    return;
                }

                resultsBody.innerHTML = pageRows.map(function (row) {
                    const badgeClass = resultBadgeClass(row.result);
                    const matchLabel = row.result || '—';
                    const outcome = row.order_outcome ? row.order_outcome : '';
                    const applyButton = row.can_apply
                        ? '<button type="button" class="btn btn-sm btn-success text-white" data-apply-row="'
                            + escapeHtml(String(row.row_number)) + '">Apply</button>'
                        : '<span class="fs-12 text-muted">' + (row.applied_at ? 'Applied' : '—') + '</span>';
                    return '<tr>'
                        + '<td class="text-body">' + escapeHtml(displayOrDash(row.waybill_number || row.tracking_number)) + '</td>'
                        + '<td class="text-body">' + escapeHtml(displayOrDash(row.order_number)) + '</td>'
                        + '<td class="text-body">' + escapeHtml(displayOrDash(row.order_amount)) + '</td>'
                        + '<td class="text-body">' + escapeHtml(displayOrDash(row.courier_charge)) + '</td>'
                        + '<td class="text-body">' + escapeHtml(moneyOrDash(row.file_gross_remittance)) + '</td>'
                        + '<td class="text-body">' + escapeHtml(moneyOrDash(row.file_courier_charge)) + '</td>'
                        + '<td class="text-body">' + escapeHtml(moneyOrDash(row.file_net_remittance)) + '</td>'
                        + '<td class="text-body">' + escapeHtml(moneyOrDash(row.remittance_currency)) + '</td>'
                        + '<td class="text-body">' + escapeHtml(moneyOrDash(row.remittance_business_date)) + '</td>'
                        + '<td><span class="result-badge ' + badgeClass + '">' + escapeHtml(matchLabel) + '</span>'
                        + '<div class="fs-12 text-muted mt-1">' + escapeHtml(outcome) + '</div>'
                        + (row.message ? '<div class="fs-12 text-muted">' + escapeHtml(row.message) + '</div>' : '')
                        + '</td>'
                        + '<td>' + applyButton + '</td>'
                        + '</tr>';
                }).join('');

                const showingFrom = start + 1;
                const showingTo = start + pageRows.length;

                if (!paginationHost) {
                    return;
                }

                const pageLinks = compactPreviewPages(previewState.page, totalPages).map(function (page) {
                    if (page === '...') {
                        return '<li class="page-item disabled"><span class="page-link d-flex align-items-center justify-content-center">...</span></li>';
                    }
                    if (page === previewState.page) {
                        return '<li class="page-item active" aria-current="page"><span class="page-link d-flex align-items-center justify-content-center">' + page + '</span></li>';
                    }
                    return '<li class="page-item"><button type="button" class="page-link d-flex align-items-center justify-content-center" data-preview-page="'
                        + page + '">' + page + '</button></li>';
                }).join('');

                const onFirstPage = previewState.page <= 1;
                const onLastPage = previewState.page >= totalPages;
                paginationHost.innerHTML = ''
                    + '<div class="d-flex justify-content-between align-items-center mb-4">'
                    + '<div class="text-muted fs-14" id="courierPaymentPaginationMeta">Showing '
                    + showingFrom + ' to ' + showingTo + ' of ' + total + ' results</div>'
                    + '<nav class="custom-pagination" aria-label="Delivered order preview pages"><ul class="pagination mb-0 justify-content-center">'
                    + '<li class="page-item' + (onFirstPage ? ' disabled' : '') + '">'
                    + (onFirstPage
                        ? '<span class="page-link icon d-flex align-items-center justify-content-center" id="courierPaymentPrevPage" aria-hidden="true"><i class="material-symbols-outlined">west</i></span>'
                        : '<button type="button" class="page-link icon d-flex align-items-center justify-content-center" id="courierPaymentPrevPage" aria-label="Previous page"><i class="material-symbols-outlined">west</i></button>')
                    + '</li>'
                    + pageLinks
                    + '<li class="page-item' + (onLastPage ? ' disabled' : '') + '">'
                    + (onLastPage
                        ? '<span class="page-link icon d-flex align-items-center justify-content-center" id="courierPaymentNextPage" aria-hidden="true"><i class="material-symbols-outlined">east</i></span>'
                        : '<button type="button" class="page-link icon d-flex align-items-center justify-content-center" id="courierPaymentNextPage" aria-label="Next page"><i class="material-symbols-outlined">east</i></button>')
                    + '</li>'
                    + '</ul></nav></div>';

                paginationHost.querySelectorAll('[data-preview-page]').forEach(function (button) {
                    button.addEventListener('click', function () {
                        previewState.page = Number(button.getAttribute('data-preview-page')) || 1;
                        renderPreviewPage();
                    });
                });

                const prevBtn = document.getElementById('courierPaymentPrevPage');
                const nextBtn = document.getElementById('courierPaymentNextPage');
                if (prevBtn && !onFirstPage) {
                    prevBtn.addEventListener('click', function () {
                        previewState.page -= 1;
                        renderPreviewPage();
                    });
                }
                if (nextBtn && !onLastPage) {
                    nextBtn.addEventListener('click', function () {
                        previewState.page += 1;
                        renderPreviewPage();
                    });
                }
            }

            function renderPreview(payload, keepPage) {
                const importData = payload.import || {};
                const pagination = importData.pagination || {};
                const previousPage = previewState.page || 1;

                previewState = {
                    importId: importData.id || null,
                    importStatus: importData.status || null,
                    rows: Array.isArray(payload.rows) ? payload.rows : [],
                    summary: importData.summary || {},
                    reconciliation: importData.reconciliation || {},
                    deliveryStatusImport: Boolean(importData.delivery_status_import),
                    page: keepPage ? previousPage : 1,
                    perPage: Number(pagination.per_page) > 0 ? Number(pagination.per_page) : PREVIEW_PER_PAGE,
                };

                if (importData.file_summary) {
                    renderFileSummary(importData.file_summary, 'Calculated from uploaded file', null, false);
                }

                renderSummaryAndNotes();
                renderPreviewPage();

                const blocked = confirmationBlockedReasons();
                if (previewState.importStatus === 'CONFIRMED') {
                    const confirmation = payload.confirmation || {};
                    const delivered = Number(confirmation.delivered_count || 0);
                    const returned = Number(confirmation.returned_count || 0);
                    const skipped = Number(confirmation.skipped_count || 0);
                    const ineligible = Number(confirmation.ineligible_count || 0);
                    updateConfirmUi(
                        'Import confirmed. Delivered: ' + delivered
                        + '. Returned: ' + returned
                        + '. Skipped: ' + skipped
                        + '. Ineligible at confirmation: ' + ineligible + '.'
                    );
                } else if (blocked.length) {
                    updateConfirmUi('Confirmation blocked: ' + blocked.join(', ') + '.');
                } else if (previewState.importStatus === 'PREVIEWED') {
                    updateConfirmUi('Preview ready. Confirm Processing updates every matched row together: DELIVERED or RETURNED.');
                } else {
                    updateConfirmUi('This import cannot be confirmed in its current state.');
                }

                previewArea.classList.remove('d-none');
                previewArea.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }

            function downloadTemplate() {
                if (!templateAvailable() || !serviceEl.value || !templateUrl) {
                    return;
                }
                const url = templateUrl + (templateUrl.indexOf('?') === -1 ? '?' : '&')
                    + 'courier_service=' + encodeURIComponent(serviceEl.value);
                window.location.href = url;
            }

            function postPreviewRequest(formData) {
                return new Promise(function (resolve, reject) {
                    const xhr = new XMLHttpRequest();
                    xhr.open('POST', uploadUrl);
                    xhr.setRequestHeader('Accept', 'application/json');
                    xhr.setRequestHeader('X-CSRF-TOKEN', csrfToken);
                    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
                    xhr.withCredentials = true;

                    xhr.upload.onprogress = function (event) {
                        if (!event.lengthComputable || event.total <= 0) {
                            setProgressState(5, 'Uploading invoice…', 'active');
                            return;
                        }
                        // Upload occupies 0–90%. Remaining work waits on the synchronous server response.
                        const uploadRatio = event.loaded / event.total;
                        const percent = Math.max(1, Math.min(90, Math.round(uploadRatio * 90)));
                        setProgressState(percent, 'Uploading invoice — ' + percent + '%', 'active');
                    };

                    xhr.upload.onload = function () {
                        setProgressState(92, 'Processing delivery report — 92%', 'active');
                    };

                    xhr.onerror = function () {
                        reject(new Error('network'));
                    };

                    xhr.onload = function () {
                        let payload = {};
                        try {
                            payload = JSON.parse(xhr.responseText || '{}');
                        } catch (parseError) {
                            payload = {};
                        }
                        resolve({
                            ok: xhr.status >= 200 && xhr.status < 300,
                            status: xhr.status,
                            payload: payload,
                        });
                    };

                    setProgressState(1, 'Uploading invoice — 1%', 'active');
                    xhr.send(formData);
                });
            }

            async function runPreview() {
                const validation = validateInvoiceSummary(true);
                if (previewRequestInFlight
                    || !validation.ready
                    || !serviceEl.value
                    || !(fileEl.files && fileEl.files.length > 0)
                ) {
                    updatePreviewButton(true);
                    return;
                }

                const formData = new FormData();
                formData.append('courier_service', serviceEl.value);
                formData.append('order_count', String(validation.orderCount));
                formData.append('total_collected_cod', String(validation.cod));
                formData.append('delivery_charge', String(validation.charge));
                formData.append('net_income', String(validation.cod - validation.charge));
                formData.append('file', fileEl.files[0]);

                previewRequestInFlight = true;
                previewBtn.disabled = true;
                fileEl.disabled = true;
                previewHint.textContent = 'Upload in progress — please wait.';
                hidePreview();
                setProgressState(1, 'Uploading invoice — 1%', 'active');

                try {
                    const response = await postPreviewRequest(formData);

                    if (!response.ok) {
                        const errors = response.payload.errors || {};
                        const first = Object.keys(errors).length
                            ? errors[Object.keys(errors)[0]][0]
                            : (response.payload.message || 'Unable to preview this courier payment file.');
                        setProgressState(100, 'Preview failed — ' + first, 'error');
                        previewHint.textContent = first;
                        // Keep the selected file; surface file validation in the file summary panel.
                        if (fileSummaryState.pendingXlsx || !fileSummaryState.summary) {
                            renderFileSummary(null, 'Validation failed', first, false);
                        } else if (fileSummaryState.summary && Object.keys(errors).indexOf('file') !== -1) {
                            renderFileSummary(fileSummaryState.summary, fileSummaryState.source || 'From selected file', first, false);
                        }
                        return;
                    }

                    setProgressState(95, 'Preparing preview — 95%', 'active');
                    renderPreview(response.payload.data || {});
                    setProgressState(100, 'Preview ready — 100%', 'success');
                    previewHint.textContent = 'Preview ready. Previewing does not change order statuses or record courier payment receipt.';
                } catch (error) {
                    setProgressState(100, 'Preview failed — please try again.', 'error');
                    previewHint.textContent = 'Unable to preview this courier payment file. Please try again.';
                } finally {
                    previewRequestInFlight = false;
                    fileEl.disabled = !(Boolean(serviceEl.value) && Boolean(selectedFormat()));
                    updatePreviewButton(false);
                }
            }

            serviceEl.addEventListener('change', updateCourierSelectionUi);

            [orderCountEl, codEl, chargeEl].forEach(function (input) {
                input.addEventListener('input', function () {
                    updateNetIncome();
                    updatePreviewButton(true);
                    hidePreview();
                });
            });

            fileEl.addEventListener('change', function () {
                clearStaleFileSummaryOnFileChange();
                updatePreviewButton(true);
                hidePreview();
                summarizeSelectedFile();
            });

            downloadBtn.addEventListener('click', downloadTemplate);

            previewBtn.addEventListener('click', function () {
                runPreview();
            });

            const resultFilterEl = document.getElementById('courierPaymentResultFilter');
            if (resultFilterEl) {
                resultFilterEl.addEventListener('change', function () {
                    resultFilter = resultFilterEl.value || '';
                    previewState.page = 1;
                    renderPreviewPage();
                });
            }

            if (resultsBody) {
                resultsBody.addEventListener('click', function (event) {
                    const button = event.target.closest('[data-apply-row]');
                    if (!button || button.disabled) {
                        return;
                    }
                    applyRemittanceRow(button);
                });
            }

            async function applyRemittanceRow(button) {
                const importId = previewState.importId;
                const rowNumber = button.getAttribute('data-apply-row');
                const url = applyUrlForRow(importId, rowNumber);
                if (!url) {
                    return;
                }

                button.disabled = true;
                try {
                    const response = await fetch(url, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body: '{}',
                    });
                    const payload = await response.json().catch(function () { return {}; });
                    const data = payload.data || null;
                    if (data && data.import) {
                        renderPreview(data, true);
                    }
                    const applied = Boolean(data && data.applied === true);
                    const message = payload.message || (applied
                        ? 'Remittance applied.'
                        : 'The remittance row was not applied.');
                    updateConfirmUi(message);
                    if (!response.ok || !applied) {
                        button.disabled = false;
                    }
                } catch (error) {
                    updateConfirmUi('Apply failed. The order was not marked delivered.');
                    button.disabled = false;
                }
            }

            async function refreshPersistedImport(importId) {
                const url = previewShowUrlForImport(importId);
                if (!url) {
                    return null;
                }
                const response = await fetch(url, {
                    method: 'GET',
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                });
                const payload = await response.json().catch(function () { return {}; });
                if (!response.ok) {
                    throw new Error(payload.message || 'Unable to refresh import preview.');
                }
                return payload.data || null;
            }

            async function runConfirm() {
                if (!canConfirmPreview() || !confirmBtn) {
                    return;
                }

                const importId = previewState.importId;
                const url = confirmUrlForImport(importId);
                if (!url) {
                    updateConfirmUi('Confirm endpoint is not available.');
                    return;
                }

                let navigatedToSummary = false;
                confirmRequestInFlight = true;
                confirmBtn.disabled = true;
                updateConfirmUi('Confirming import — please wait.');

                try {
                    const response = await fetch(url, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body: '{}',
                    });

                    const payload = await response.json().catch(function () { return {}; });
                    if (!response.ok) {
                        const errors = payload.errors || {};
                        const firstKey = Object.keys(errors)[0];
                        const first = firstKey
                            ? errors[firstKey][0]
                            : (payload.message || 'Unable to confirm this courier receipt import.');
                        updateConfirmUi(first);
                        return;
                    }

                    const data = payload.data || {};
                    const redirectUrl = payload.redirect_url
                        || data.summary_url
                        || summaryUrlForImport(importId || (data.import && data.import.id));

                    if (redirectUrl) {
                        navigatedToSummary = true;
                        updateConfirmUi('Import confirmed. Opening summary…');
                        window.location.assign(redirectUrl);
                        return;
                    }

                    // Fallback when summary URL is unavailable: keep preview context.
                    renderPreview(data, true);
                    if (payload.message) {
                        updateConfirmUi(payload.message);
                    }
                } catch (error) {
                    updateConfirmUi('Unable to confirm this courier receipt import. Please try again.');
                } finally {
                    // Keep the button locked while navigating to the summary page.
                    if (!navigatedToSummary) {
                        confirmRequestInFlight = false;
                        if (confirmBtn) {
                            confirmBtn.disabled = !canConfirmPreview();
                        }
                    }
                }
            }

            confirmBtn.addEventListener('click', function () {
                runConfirm();
            });

            updateCourierSelectionUi();
            window.addEventListener('pageshow', function () {
                alignInvoiceTotalsWithSelectedFile();
                window.setTimeout(alignInvoiceTotalsWithSelectedFile, 0);
            });
        })();
    </script>
@endpush
