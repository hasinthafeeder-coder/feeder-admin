@extends('layout_main.app')

@php
    $supplierInvoices = $supplierInvoices ?? null;
    $displayActor = $displayActor ?? static fn (?object $user): string => '—';
    $canLockBatch = (bool) ($canLockBatch ?? false);
    $canPrepareBankExport = (bool) ($canPrepareBankExport ?? false);
    $batchNumber = $batch?->batch_number ?? '—';
    $readyExports = $batch
        ? ($batch->bankExports ?? collect())->filter(
            static fn ($export): bool => $export->status === \Feeder\Core\Models\SupplierSettlementBankExport::STATUS_READY
                && $export->superseded_at === null
                && filled($export->file_uuid)
        )
        : collect();
@endphp

@push('styles')
    @include('pages.settlements.suppliers.partials.styles')
@endpush

@section('content')
    <div class="main-content-container overflow-hidden supplier-settlement-ui" id="adminSupplierSettlementBatchDetailPage">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-2 mt-1">
            <div>
                <h3 class="mb-1">Batch {{ $batchNumber }}</h3>
                <p class="fs-15 text-body mb-0">
                    Supplier-wise settlement invoices included in this payment batch.
                </p>
            </div>
            <div class="d-flex flex-wrap gap-2">
                @if ($batch)
                    <a href="{{ route('settlements.suppliers.batches.print', $batch) }}" class="btn btn-light border" target="_blank" rel="noopener">Print</a>
                @endif
                <a href="{{ route('settlements.suppliers.batches') }}" class="btn btn-light border">Back to payment batches</a>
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
                    <a href="{{ route('settlements.suppliers.batches') }}" class="text-decoration-none">
                        <span class="text-body fs-14 hover">Payment Batches</span>
                    </a>
                </li>
                <li class="breadcrumb-item active" aria-current="page">
                    <span class="text-secondary">{{ $batchNumber }}</span>
                </li>
            </ol>
        </nav>

        @if (session('success'))
            <div class="alert alert-success" role="alert" id="supplierSettlementBatchSuccess">{{ session('success') }}</div>
        @endif

        @if (session('error'))
            <div class="alert alert-danger" role="alert" id="supplierSettlementBatchError">{{ session('error') }}</div>
        @endif

        @if ($errors->any())
            <div class="alert alert-danger" role="alert" id="supplierSettlementBatchValidationErrors">
                <ul class="mb-0 ps-3">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="alert alert-light border mb-3" role="note">
            <div class="fw-semibold fs-14 mb-1">Persisted settlement invoices only</div>
            <p class="fs-13 text-body mb-0">
                Rows below come from supplier settlement invoices for this batch.
                Payable amounts use each invoice's persisted payable total. Multi-currency suppliers appear as separate invoice rows.
                A READY bank export is not treated as proof of payment.
            </p>
        </div>

        <div class="card bg-white rounded-10 border border-white mb-4">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-0">Batch summary</h4>
            </div>
            <div class="p-20">
                <div class="row g-3">
                    <div class="col-md-3">
                        <div class="detail-label">Market</div>
                        <div class="detail-value">
                            {{ $batch->market_code_snapshot ?: ($batch->market?->code ?? '—') }}
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="detail-label">Business Date</div>
                        <div class="detail-value">
                            {{ optional($batch->settlement_date)->format('Y-m-d') ?? '—' }}
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="detail-label">Status</div>
                        @php $status = $batch->status ?? '—'; @endphp
                        <span class="status-badge is-{{ strtolower((string) $status) }}">{{ $status }}</span>
                    </div>
                    <div class="col-md-3">
                        <div class="detail-label">Generated By</div>
                        <div class="detail-value">
                            {{ $displayActor($batch->generatedByUser) }}
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="detail-label">Locked By</div>
                        <div class="detail-value">{{ $displayActor($batch->lockedByUser) }}</div>
                    </div>
                    <div class="col-md-3">
                        <div class="detail-label">Locked At</div>
                        <div class="detail-value">{{ optional($batch->locked_at)->format('Y-m-d H:i') ?? '—' }}</div>
                    </div>
                </div>
            </div>
        </div>

        @if ($batch && ($canLockBatch || $canPrepareBankExport || $readyExports->isNotEmpty()))
            <div class="card bg-white rounded-10 border border-white mb-4" id="supplierSettlementBatchActions">
                <div class="p-20 border-bottom">
                    <h4 class="fs-18 mb-1">Financial actions</h4>
                    <div class="fs-13 text-body">
                        Locking is a financial control and must follow review. Preparing or downloading a bank export does not mark suppliers as paid.
                    </div>
                </div>
                <div class="p-20">
                    <div class="d-flex flex-column gap-3">
                        @if ($canLockBatch)
                            <form
                                method="POST"
                                action="{{ route('settlements.suppliers.batches.lock', $batch) }}"
                                id="supplierSettlementLockForm"
                                onsubmit="return confirm('Locking is a financial control. Confirm this payment batch has been reviewed and should be locked.');"
                            >
                                @csrf
                                <div class="form-check mb-2">
                                    <input
                                        class="form-check-input"
                                        type="checkbox"
                                        value="1"
                                        name="confirm_lock"
                                        id="confirmLockBatch"
                                        @checked(old('confirm_lock'))
                                        required
                                    >
                                    <label class="form-check-label fs-13" for="confirmLockBatch">
                                        I confirm this payment batch has been reviewed and I understand locking is a financial control.
                                    </label>
                                </div>
                                <button type="submit" class="btn btn-primary" id="supplierSettlementLockButton">
                                    Lock batch
                                </button>
                            </form>
                        @endif

                        @if ($canPrepareBankExport)
                            <form
                                method="POST"
                                action="{{ route('settlements.suppliers.batches.bank-exports.prepare', $batch) }}"
                                id="supplierSettlementPrepareBankExportForm"
                            >
                                @csrf
                                <p class="fs-13 text-body mb-2">
                                    Prepares a READY bank-instruction workbook from persisted invoice amounts for the batch market currency.
                                </p>
                                <button type="submit" class="btn btn-primary" id="supplierSettlementPrepareBankExportButton">
                                    Prepare bank export
                                </button>
                            </form>
                        @endif

                        @if ($readyExports->isNotEmpty())
                            <div>
                                <div class="fs-13 text-body mb-2">READY bank workbook downloads</div>
                                <div class="d-flex flex-wrap gap-2">
                                    @foreach ($readyExports as $readyExport)
                                        <a
                                            href="{{ route('settlements.suppliers.batches.exports.download', [$batch, $readyExport]) }}"
                                            class="btn btn-sm btn-light border"
                                            title="Download READY {{ $readyExport->currency_code_snapshot }} bank workbook"
                                        >
                                            Download {{ $readyExport->currency_code_snapshot }}
                                            @if ($readyExport->ready_version)
                                                (v{{ $readyExport->ready_version }})
                                            @endif
                                        </a>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        @endif

        <div class="card bg-white rounded-10 border border-white mb-4">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-1">Supplier-wise Breakdown</h4>
                <div class="fs-13 text-body">
                    One row per settlement invoice in this batch. Different currencies for the same supplier are listed separately.
                </div>
            </div>
            <div class="p-20">
                <div class="default-table-area table-contact-list mb-4">
                    <div class="table-responsive">
                    <table class="table align-middle w-100" id="supplierSettlementBatchSuppliersTable">
                        <thead>
                            <tr>
                                <th scope="col" class="fw-medium">Supplier / Company</th>
                                <th scope="col" class="fw-medium">Invoice</th>
                                <th scope="col" class="fw-medium">Payable Orders</th>
                                <th scope="col" class="fw-medium">Payable Lines</th>
                                <th scope="col" class="fw-medium">Total Payable</th>
                                <th scope="col" class="fw-medium">Currency</th>
                                <th scope="col" class="fw-medium">Status</th>
                                <th scope="col" class="fw-medium">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @if ($supplierInvoices && $supplierInvoices->total() > 0)
                                @foreach ($supplierInvoices as $invoice)
                                    @php
                                        $supplierName = $invoice->supplier_company_name_snapshot
                                            ?: ($invoice->supplierCompany?->name ?? '—');
                                        $supplierCompany = $invoice->supplierCompany;
                                        $supplierDrillDownUrl = ($batch && $supplierCompany)
                                            ? route('settlements.suppliers.batches.suppliers.show', [
                                                $batch,
                                                $supplierCompany,
                                            ])
                                            : null;
                                        $invoicePrintUrl = ($batch && $supplierCompany)
                                            ? route('settlements.suppliers.batches.suppliers.invoices.print', [
                                                $batch,
                                                $supplierCompany,
                                                $invoice,
                                            ])
                                            : null;
                                        $invoicePdfUrl = ($batch && $supplierCompany)
                                            ? route('settlements.suppliers.batches.suppliers.invoices.pdf', [
                                                $batch,
                                                $supplierCompany,
                                                $invoice,
                                            ])
                                            : null;
                                        $paymentStatus = $invoice->payment_status ?: '—';
                                        $instructionStatus = $invoice->instruction_status;
                                    @endphp
                                    <tr>
                                        <td class="text-body">{{ $supplierName }}</td>
                                        <td class="text-body">{{ $invoice->invoice_number ?: '—' }}</td>
                                        <td class="text-body">{{ number_format((int) ($invoice->payable_order_count ?? 0)) }}</td>
                                        <td class="text-body">{{ number_format((int) ($invoice->payable_lines_count ?? 0)) }}</td>
                                        <td class="text-body">
                                            {{ number_format((float) ($invoice->net_payable ?? $invoice->payable_total), 2) }}
                                            <div class="fs-12 text-muted">
                                                Gross {{ number_format((float) $invoice->payable_total, 2) }}
                                                · Fee {{ number_format((float) ($invoice->transfer_fee_amount ?? 0), 2) }}
                                            </div>
                                        </td>
                                        <td class="text-body">{{ $invoice->currency_code_snapshot ?: '—' }}</td>
                                        <td class="text-body">
                                            <span class="status-badge is-{{ strtolower((string) $paymentStatus) }}">
                                                {{ $paymentStatus }}
                                            </span>
                                            @if (filled($instructionStatus))
                                                <div class="fs-12 text-body mt-1">Instruction: {{ $instructionStatus }}</div>
                                            @endif
                                        </td>
                                        <td class="text-body">
                                            <div class="d-flex flex-wrap gap-1">
                                                @if ($supplierDrillDownUrl)
                                                    <a href="{{ $supplierDrillDownUrl }}" class="btn btn-sm btn-light border">View</a>
                                                @endif
                                                @if ($invoicePrintUrl)
                                                    <a href="{{ $invoicePrintUrl }}" class="btn btn-sm btn-light border" target="_blank" rel="noopener">Print Invoice</a>
                                                @endif
                                                @if ($invoicePdfUrl)
                                                    <a href="{{ $invoicePdfUrl }}" class="btn btn-sm btn-light border">Download PDF</a>
                                                @endif
                                                @if (! $supplierDrillDownUrl && ! $invoicePrintUrl && ! $invoicePdfUrl)
                                                    <span class="text-muted">—</span>
                                                @endif
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            @else
                                <tr>
                                    <td colspan="8" class="text-center text-muted py-4">
                                        No settlement invoices on this batch.
                                    </td>
                                </tr>
                            @endif
                        </tbody>
                    </table>
                </div>
                </div>
                @if ($supplierInvoices)
                    @include('partials.system-list-pagination', [
                        'paginator' => $supplierInvoices,
                        'ariaLabel' => 'Supplier invoices pages',
                    ])
                @endif
            </div>
        </div>
    </div>
@endsection
