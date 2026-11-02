@extends('layout_main.app')

@php
    $batches = $batches ?? null;
    $canGenerateSettlements = (bool) ($canGenerateSettlements ?? false);
    $canRecordPayment = (bool) ($canRecordPayment ?? false);
    $eligibleSummary = $eligibleSummary ?? [
        'eligible_order_count' => 0,
        'eligible_item_count' => 0,
        'payable_totals_by_currency' => [
            ['currency' => 'LKR', 'amount' => '0.00'],
            ['currency' => 'MYR', 'amount' => '0.00'],
        ],
        'business_dates' => [],
        'can_generate' => false,
        'last_automatic_generation_at' => null,
        'last_automatic_generation_timezone' => 'Asia/Colombo',
        'error' => null,
    ];
    $eligibleTotalsLabel = collect($eligibleSummary['payable_totals_by_currency'] ?? [])
        ->map(static fn (array $total): string => $total['currency'].' '.number_format((float) $total['amount'], 2))
        ->implode(', ');
@endphp

@push('styles')
    @include('pages.settlements.suppliers.partials.styles')
@endpush

@section('content')
    <div class="main-content-container overflow-hidden supplier-settlement-ui" id="adminSupplierSettlementBatchesPage">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-2 mt-1">
            <div>
                <h3 class="mb-1">Payment Batches</h3>
                <p class="fs-15 text-body mb-0">
                    Daily supplier payment batches with review, print, and bank workbook download actions.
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
            <div class="alert alert-warning border mb-3" role="alert" id="supplierSettlementGenerationWarning">
                {{ session('warning') }}
            </div>
        @endif

        <div class="alert alert-light border mb-3" role="note">
            <div class="fw-semibold fs-14 mb-1">Payment batch visibility and generation</div>
            <p class="fs-13 text-body mb-0">
                Opening, printing, or viewing a batch does not generate payments. Bank workbook download serves only an
                existing READY export file and never prepares a new export. Eligible batches are generated from confirmed
                courier receipts using each item's historical unit cost snapshot. Generation does not require a selected
                date and never marks suppliers as paid.
            </p>
        </div>

        <div class="card bg-white rounded-10 border border-white mb-4" id="supplierSettlementEligibleSummary">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-1">Eligible settlements awaiting batch generation</h4>
                <div class="fs-13 text-body">
                    Delivered orders with a confirmed courier receipt that are not yet included in a supplier settlement
                    batch. Payable amounts use <code>order_items.unit_cost_snapshot × quantity</code>. LKR and MYR are
                    kept separate.
                </div>
            </div>
            <div class="p-20">
                @if (! empty($eligibleSummary['error']))
                    <div class="alert alert-danger border mb-3" id="supplierSettlementEligibleSummaryError" role="alert">
                        {{ $eligibleSummary['error'] }}
                    </div>
                @endif

                <div class="row g-3 mb-3">
                    <div class="col-sm-6 col-xl-3">
                        <div class="border rounded-10 p-3 h-100">
                            <div class="detail-label">Eligible orders</div>
                            <div class="detail-value" id="supplierSettlementEligibleOrderCount">
                                {{ number_format((int) $eligibleSummary['eligible_order_count']) }}
                            </div>
                        </div>
                    </div>
                    <div class="col-sm-6 col-xl-3">
                        <div class="border rounded-10 p-3 h-100">
                            <div class="detail-label">Eligible order items</div>
                            <div class="detail-value" id="supplierSettlementEligibleItemCount">
                                {{ number_format((int) $eligibleSummary['eligible_item_count']) }}
                            </div>
                        </div>
                    </div>
                    <div class="col-sm-6 col-xl-3">
                        <div class="border rounded-10 p-3 h-100">
                            <div class="detail-label">Total payable</div>
                            <div class="detail-value text-break" id="supplierSettlementEligibleTotals">
                                @foreach ($eligibleSummary['payable_totals_by_currency'] as $index => $total)
                                    @if ($index > 0)<span class="text-muted"> · </span>@endif
                                    <span>{{ $total['currency'] }} {{ number_format((float) $total['amount'], 2) }}</span>
                                @endforeach
                            </div>
                        </div>
                    </div>
                    <div class="col-sm-6 col-xl-3">
                        <div class="border rounded-10 p-3 h-100">
                            <div class="detail-label">Last automatic generation</div>
                            <div class="detail-value text-break" id="supplierSettlementLastAutomaticGeneration">
                                @if (! empty($eligibleSummary['last_automatic_generation_at']))
                                    {{ $eligibleSummary['last_automatic_generation_at'] }}
                                    <span class="fs-13 text-body">({{ $eligibleSummary['last_automatic_generation_timezone'] }})</span>
                                @else
                                    Not recorded
                                @endif
                            </div>
                        </div>
                    </div>
                </div>

                @if (($eligibleSummary['business_dates'] ?? []) !== [])
                    <p class="fs-13 text-body mb-3" id="supplierSettlementEligibleBusinessDates">
                        Receipt business dates with eligible items:
                        {{ implode(', ', $eligibleSummary['business_dates']) }}.
                        Each date is generated as its own batch.
                    </p>
                @endif

                @if ((int) $eligibleSummary['eligible_item_count'] === 0 && empty($eligibleSummary['error']))
                    <div class="alert alert-warning border mb-0" id="supplierSettlementEligibleEmptyState" role="status">
                        No eligible supplier payable items are waiting for batch generation.
                    </div>
                @endif
            </div>
        </div>

        @if ($canGenerateSettlements)
            <div class="card bg-white rounded-10 border border-white mb-4" id="supplierSettlementManualGenerationCard">
                <div class="p-20 border-bottom">
                    <h4 class="fs-18 mb-1">Generate eligible batches</h4>
                    <div class="fs-13 text-body">
                        Generates every eligible unbatched supplier payable using the same process as the daily schedule.
                        No settlement date is selected. Suppliers are not marked as paid.
                    </div>
                </div>
                <div class="p-20">
                    @if (! empty($eligibleSummary['can_generate']))
                        <form
                            method="POST"
                            action="{{ route('settlements.suppliers.batches.generate-eligible') }}"
                            id="supplierSettlementGenerateEligibleForm"
                            onsubmit="return window.feederSupplierSettlementConfirmGenerate(this);"
                        >
                            @csrf
                            <div class="form-check mb-2">
                                <input
                                    class="form-check-input"
                                    type="checkbox"
                                    value="1"
                                    name="confirm_generate"
                                    id="confirmGenerateSettlement"
                                    required
                                >
                                <label class="form-check-label fs-13" for="confirmGenerateSettlement">
                                    I confirm generation of
                                    {{ number_format((int) $eligibleSummary['eligible_order_count']) }} eligible order(s)
                                    and
                                    {{ number_format((int) $eligibleSummary['eligible_item_count']) }} eligible item(s).
                                    Expected totals: {{ $eligibleTotalsLabel }}.
                                    This does not mark suppliers as paid.
                                </label>
                            </div>
                            @error('confirm_generate')
                                <div class="text-danger fs-13 mb-2">{{ $message }}</div>
                            @enderror
                            <button type="submit" class="btn btn-primary" id="supplierSettlementGenerateEligibleButton">
                                Generate Eligible Batches
                            </button>
                        </form>
                    @else
                        <button
                            type="button"
                            class="btn btn-primary"
                            id="supplierSettlementGenerateEligibleButton"
                            disabled
                        >
                            Generate Eligible Batches
                        </button>
                    @endif
                </div>
            </div>
        @endif

        <div class="card bg-white rounded-10 border border-white mb-4" id="supplierSettlementBatchesCard">
            <div class="p-20 border-bottom d-flex justify-content-between align-items-start flex-wrap gap-2">
                <div>
                    <h4 class="fs-18 mb-1">Payment Batches</h4>
                    <div class="fs-13 text-body">One row per generated daily supplier payment batch.</div>
                </div>
            </div>
            <div class="p-20">
                @if ($batches && $batches->total() > 0)
                    <div class="default-table-area table-contact-list mb-4">
                        <div class="table-responsive">
                        <table class="table align-middle w-100" id="supplierSettlementBatchesTable">
                            <thead>
                                <tr>
                                    <th scope="col" class="fw-medium">Business Date</th>
                                    <th scope="col" class="fw-medium">Batch Number</th>
                                    <th scope="col" class="fw-medium">Market / Currency</th>
                                    <th scope="col" class="fw-medium">Suppliers</th>
                                    <th scope="col" class="fw-medium">Total Payable</th>
                                    <th scope="col" class="fw-medium">Status</th>
                                    <th scope="col" class="fw-medium">Settled</th>
                                    <th scope="col" class="fw-medium text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($batches as $batch)
                                    @php
                                        $marketCode = $batch->market_code_snapshot ?: ($batch->market?->code ?? '—');
                                        $currencyCodes = filled($batch->currency_codes) ? $batch->currency_codes : '—';
                                        $payableTotalsByCurrency = $batch->payable_totals_by_currency ?? [];
                                        $readyExports = $batch->bankExports ?? collect();
                                        $settledColumn = $batch->settled_column ?? [
                                            'mode' => 'ineligible',
                                            'label' => 'Not eligible',
                                            'title' => 'Settlement status is unavailable for this batch.',
                                            'invoice_count' => 0,
                                            'payable_totals_by_currency' => [],
                                        ];
                                        $settleTotals = $settledColumn['payable_totals_by_currency'] ?? [];
                                        $settleTotalsLabel = collect($settleTotals)
                                            ->map(static fn (array $total): string => $total['currency'].' '.number_format((float) $total['amount'], 2))
                                            ->implode(' · ');
                                    @endphp
                                    <tr>
                                        <td class="text-body">{{ optional($batch->settlement_date)->format('Y-m-d') ?? '—' }}</td>
                                        <td class="text-body">{{ $batch->batch_number }}</td>
                                        <td class="text-body">{{ $marketCode }} / {{ $currencyCodes }}</td>
                                        <td class="text-body">{{ number_format((int) ($batch->supplier_count ?? 0)) }}</td>
                                        <td class="text-body">
                                            @if ($payableTotalsByCurrency === [] || $payableTotalsByCurrency === null)
                                                —
                                            @else
                                                @foreach ($payableTotalsByCurrency as $index => $payableTotal)
                                                    @if ($index > 0)<span class="text-muted"> · </span>@endif
                                                    {{ $payableTotal['currency'] }} {{ number_format((float) $payableTotal['amount'], 2) }}
                                                @endforeach
                                            @endif
                                        </td>
                                        <td>
                                            <span class="status-badge is-{{ strtolower((string) $batch->status) }}">{{ $batch->status }}</span>
                                        </td>
                                        <td>
                                            @if (($settledColumn['mode'] ?? '') === 'settled')
                                                <span
                                                    class="status-badge is-settled"
                                                    title="{{ $settledColumn['title'] }}"
                                                    id="supplierSettlementBatchSettled-{{ $batch->uuid }}"
                                                >
                                                    Settled
                                                </span>
                                            @elseif (($settledColumn['mode'] ?? '') === 'settle' && $canRecordPayment)
                                                <button
                                                    type="button"
                                                    class="btn btn-sm btn-primary"
                                                    id="supplierSettlementBatchSettleButton-{{ $batch->uuid }}"
                                                    title="{{ $settledColumn['title'] }}"
                                                    data-feeder-settle-open="1"
                                                    data-batch-uuid="{{ $batch->uuid }}"
                                                    data-batch-number="{{ $batch->batch_number }}"
                                                    data-market-code="{{ $marketCode }}"
                                                    data-settlement-date="{{ optional($batch->settlement_date)->format('Y-m-d') ?? '—' }}"
                                                    data-invoice-count="{{ (int) ($settledColumn['invoice_count'] ?? 0) }}"
                                                    data-totals-label="{{ $settleTotalsLabel !== '' ? $settleTotalsLabel : '—' }}"
                                                    data-settle-url="{{ route('settlements.suppliers.batches.settle', $batch) }}"
                                                >
                                                    Settle
                                                </button>
                                            @elseif (($settledColumn['mode'] ?? '') === 'settle')
                                                <span
                                                    class="text-muted"
                                                    title="Payment-recording permission is required to settle this batch."
                                                    id="supplierSettlementBatchUnsettled-{{ $batch->uuid }}"
                                                >
                                                    Unsettled
                                                </span>
                                            @else
                                                <span
                                                    class="text-muted"
                                                    title="{{ $settledColumn['title'] ?? '' }}"
                                                    id="supplierSettlementBatchSettleIneligible-{{ $batch->uuid }}"
                                                >
                                                    {{ $settledColumn['label'] ?? 'Not eligible' }}
                                                </span>
                                            @endif
                                        </td>
                                        <td class="text-end">
                                            <div class="supplier-settlement-row-actions">
                                                <a href="{{ route('settlements.suppliers.batches.show', $batch) }}" class="btn btn-sm btn-light border">
                                                    View
                                                </a>
                                                <a href="{{ route('settlements.suppliers.batches.print', $batch) }}" class="btn btn-sm btn-light border" target="_blank" rel="noopener">
                                                    Print
                                                </a>
                                                @forelse ($readyExports as $readyExport)
                                                    <a
                                                        href="{{ route('settlements.suppliers.batches.exports.download', [$batch, $readyExport]) }}"
                                                        class="btn btn-sm btn-light border"
                                                        title="Download READY {{ $readyExport->currency_code_snapshot }} bank workbook"
                                                        aria-label="Download READY {{ $readyExport->currency_code_snapshot }} bank workbook for {{ $batch->batch_number }}"
                                                    >
                                                        <i class="ri-download-2-line" aria-hidden="true"></i>
                                                        <span class="ms-1">{{ $readyExport->currency_code_snapshot }}</span>
                                                    </a>
                                                @empty
                                                    <button
                                                        type="button"
                                                        class="btn btn-sm btn-light border"
                                                        disabled
                                                        title="No READY bank workbook file is available for this batch."
                                                        aria-label="Bank workbook unavailable"
                                                    >
                                                        <i class="ri-download-2-line" aria-hidden="true"></i>
                                                    </button>
                                                @endforelse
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
                        'ariaLabel' => 'Supplier settlement batches pages',
                    ])
                @else
                    <div class="text-center text-muted py-4" id="supplierSettlementBatchesEmptyState">
                        No settlement batches found
                    </div>
                @endif
            </div>
        </div>

        @if ($canRecordPayment)
            <div
                class="modal fade"
                id="supplierSettlementBatchSettleModal"
                tabindex="-1"
                aria-labelledby="supplierSettlementBatchSettleModalLabel"
                aria-hidden="true"
            >
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content">
                        <form
                            method="POST"
                            action="#"
                            id="supplierSettlementBatchSettleForm"
                            onsubmit="return window.feederSupplierSettlementConfirmSettle(this);"
                        >
                            @csrf
                            <input type="hidden" name="idempotency_key" id="supplierSettlementBatchSettleIdempotencyKey" value="">
                            <div class="modal-header">
                                <h5 class="modal-title" id="supplierSettlementBatchSettleModalLabel">Confirm batch settlement</h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                            </div>
                            <div class="modal-body">
                                <div class="row g-3 mb-3">
                                    <div class="col-md-6">
                                        <div class="detail-label">Batch reference</div>
                                        <div class="detail-value" id="supplierSettlementBatchSettleBatchNumber">—</div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="detail-label">Market</div>
                                        <div class="detail-value" id="supplierSettlementBatchSettleMarket">—</div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="detail-label">Settlement date</div>
                                        <div class="detail-value" id="supplierSettlementBatchSettleDate">—</div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="detail-label">Supplier invoices</div>
                                        <div class="detail-value" id="supplierSettlementBatchSettleInvoiceCount">—</div>
                                    </div>
                                    <div class="col-12">
                                        <div class="detail-label">Total amount to settle</div>
                                        <div class="detail-value text-break" id="supplierSettlementBatchSettleTotals">—</div>
                                    </div>
                                </div>

                                <div class="alert alert-warning border mb-3" role="alert">
                                    Confirming records payment through the existing payment ledger for every unpaid
                                    eligible supplier invoice in this batch. Full invoice amounts are recorded per
                                    invoice currency. Do not confirm if payment was already recorded — duplicate
                                    payments are blocked, but repeated confirmation is still unsafe if bank transfers
                                    were not completed outside the system.
                                </div>

                                <div class="mb-3">
                                    <label class="form-label fs-13" for="supplierSettlementBatchSettleBankReference">
                                        Bank reference (optional)
                                    </label>
                                    <input
                                        type="text"
                                        class="form-control"
                                        name="bank_reference"
                                        id="supplierSettlementBatchSettleBankReference"
                                        maxlength="100"
                                        value="{{ old('bank_reference') }}"
                                    >
                                </div>

                                <div class="form-check mb-0">
                                    <input
                                        class="form-check-input"
                                        type="checkbox"
                                        value="1"
                                        name="bank_transfer_confirmed"
                                        id="supplierSettlementBatchSettleBankTransferConfirmed"
                                        required
                                    >
                                    <label class="form-check-label fs-13" for="supplierSettlementBatchSettleBankTransferConfirmed">
                                        I confirm the bank transfer for the amount(s) shown above has been completed
                                        outside the system. Preparing or downloading a settlement workbook is not confirmation.
                                    </label>
                                </div>
                            </div>
                            <div class="modal-footer">
                                <button
                                    type="button"
                                    class="btn btn-light border"
                                    data-bs-dismiss="modal"
                                    id="supplierSettlementBatchSettleCancelButton"
                                >
                                    Cancel
                                </button>
                                <button
                                    type="submit"
                                    class="btn btn-primary"
                                    id="supplierSettlementBatchSettleConfirmButton"
                                >
                                    Confirm Settlement
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        @endif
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

            function newIdempotencyKey() {
                if (window.crypto && typeof window.crypto.randomUUID === 'function') {
                    return window.crypto.randomUUID().replace(/-/g, '').slice(0, 26);
                }
                return 'settle' + Date.now().toString(36) + Math.random().toString(36).slice(2, 10);
            }

            window.feederSupplierSettlementConfirmGenerate = function (form) {
                if (!form.checkValidity()) {
                    return true;
                }
                if (!window.confirm('Generate eligible supplier settlement batches now? Suppliers will not be marked as paid.')) {
                    return false;
                }
                var button = form.querySelector('button[type="submit"]');
                if (!disableSubmitOnce(form)) {
                    return false;
                }
                if (button) {
                    button.textContent = 'Generating...';
                }
                return true;
            };

            window.feederSupplierSettlementConfirmSettle = function (form) {
                if (!form.checkValidity()) {
                    return true;
                }
                return disableSubmitOnce(form);
            };

            var settleModalElement = document.getElementById('supplierSettlementBatchSettleModal');
            var settleForm = document.getElementById('supplierSettlementBatchSettleForm');
            if (!settleModalElement || !settleForm || typeof bootstrap === 'undefined') {
                return;
            }

            var settleModal = bootstrap.Modal.getOrCreateInstance(settleModalElement);
            var confirmButton = document.getElementById('supplierSettlementBatchSettleConfirmButton');

            document.querySelectorAll('[data-feeder-settle-open="1"]').forEach(function (button) {
                button.addEventListener('click', function () {
                    settleForm.setAttribute('action', button.getAttribute('data-settle-url') || '#');
                    document.getElementById('supplierSettlementBatchSettleBatchNumber').textContent =
                        button.getAttribute('data-batch-number') || '—';
                    document.getElementById('supplierSettlementBatchSettleMarket').textContent =
                        button.getAttribute('data-market-code') || '—';
                    document.getElementById('supplierSettlementBatchSettleDate').textContent =
                        button.getAttribute('data-settlement-date') || '—';
                    document.getElementById('supplierSettlementBatchSettleInvoiceCount').textContent =
                        button.getAttribute('data-invoice-count') || '0';
                    document.getElementById('supplierSettlementBatchSettleTotals').textContent =
                        button.getAttribute('data-totals-label') || '—';
                    document.getElementById('supplierSettlementBatchSettleIdempotencyKey').value = newIdempotencyKey();
                    document.getElementById('supplierSettlementBatchSettleBankReference').value = '';
                    document.getElementById('supplierSettlementBatchSettleBankTransferConfirmed').checked = false;
                    if (confirmButton) {
                        confirmButton.disabled = false;
                        delete confirmButton.dataset.feederSubmitting;
                    }
                    settleModal.show();
                });
            });

            settleModalElement.addEventListener('hidden.bs.modal', function () {
                settleForm.setAttribute('action', '#');
                if (confirmButton) {
                    confirmButton.disabled = false;
                    delete confirmButton.dataset.feederSubmitting;
                }
            });
        })();
    </script>
@endpush
