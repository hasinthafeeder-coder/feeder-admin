@extends('layout_main.app')

@php
    $invoices = $invoices ?? null;
    $displayActor = $displayActor ?? static fn (?object $user): string => '—';
    $canLockBatch = (bool) ($canLockBatch ?? false);
    $canSettleBatch = (bool) ($canSettleBatch ?? false);
    $batchNumber = $batch?->batch_number ?? '—';
    $reviewItems = $batch?->reviewItems ?? collect();
    $deductionLines = $deductionLines ?? null;
    $reportType = (string) ($batch?->report_type ?? 'COMBINED');
    $reportTypeLabel = match ($reportType) {
        'PLUS' => 'Plus Report',
        'MINUS' => 'Minus Report',
        default => 'Combined',
    };
    $isMinus = $reportType === 'MINUS';
@endphp

@push('styles')
    @include('pages.settlements.resellers.partials.styles')
@endpush

@section('content')
    <div class="main-content-container overflow-hidden reseller-settlement-ui" id="adminResellerSettlementBatchDetailPage">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-2 mt-1">
            <div>
                <h3 class="mb-1">Batch {{ $batchNumber }}</h3>
                <p class="fs-15 text-body mb-0">
                    @if ($isMinus)
                        Minus Report deductions included in this batch. Inclusion is not a payment and does not reduce outstanding debt.
                    @else
                        Reseller settlement invoices and review items included in this {{ $reportTypeLabel }}.
                    @endif
                </p>
            </div>
            <div class="d-flex flex-wrap gap-2">
                @if ($batch)
                    <a href="{{ route('settlements.resellers.batches.print', $batch) }}" class="btn btn-light border" target="_blank" rel="noopener">Print</a>
                @endif
                <a href="{{ route('settlements.resellers.batches') }}" class="btn btn-light border">Back to payment batches</a>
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
                    <a href="{{ route('settlements.resellers.batches') }}" class="text-decoration-none">
                        <span class="text-body fs-14 hover">Payment Batches</span>
                    </a>
                </li>
                <li class="breadcrumb-item active" aria-current="page">
                    <span class="text-secondary">{{ $batchNumber }}</span>
                </li>
            </ol>
        </nav>

        @if (session('success'))
            <div class="alert alert-success" role="alert" id="resellerSettlementBatchSuccess">{{ session('success') }}</div>
        @endif

        @if (session('error'))
            <div class="alert alert-danger" role="alert" id="resellerSettlementBatchError">{{ session('error') }}</div>
        @endif

        @if ($errors->any())
            <div class="alert alert-danger" role="alert" id="resellerSettlementBatchValidationErrors">
                <ul class="mb-0 ps-3">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="alert alert-light border mb-3" role="note">
            <div class="fw-semibold fs-14 mb-1">{{ $reportTypeLabel }}</div>
            <p class="fs-13 text-body mb-0">
                @if ($isMinus)
                    Rows below are deduction records included in this Minus Report. Outstanding debt balances are unchanged.
                    This is not a settlement payment. Printing does not record payment.
                @else
                    Rows below come from reseller settlement invoices for this batch.
                    Amounts use each invoice's persisted gross, debt, net, and payment totals. Multi-currency resellers appear as separate invoice rows.
                    A generated invoice is not the same as a recorded payment. Printing does not record payment.
                @endif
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
                        <div class="detail-label">Settlement Date</div>
                        <div class="detail-value">
                            {{ optional($batch->settlement_date)->format('Y-m-d') ?? '—' }}
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="detail-label">Report</div>
                        <div class="detail-value" id="resellerSettlementBatchReportType">{{ $reportTypeLabel }}</div>
                    </div>
                    <div class="col-md-3">
                        <div class="detail-label">Kind</div>
                        <div class="detail-value">{{ $batch->kind ?: '—' }}</div>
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

        @if ($batch && ($canLockBatch || $canSettleBatch))
            <div class="card bg-white rounded-10 border border-white mb-4" id="resellerSettlementBatchActions">
                <div class="p-20 border-bottom">
                    <h4 class="fs-18 mb-1">Financial actions</h4>
                    <div class="fs-13 text-body">
                        Locking is a financial control and must follow review. Settlement records a payment only after transfer confirmation.
                    </div>
                </div>
                <div class="p-20">
                    <div class="d-flex flex-column gap-3">
                        @if ($canLockBatch)
                            <form
                                method="POST"
                                action="{{ route('settlements.resellers.batches.lock', $batch) }}"
                                id="resellerSettlementLockForm"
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
                                <button type="submit" class="btn btn-primary" id="resellerSettlementLockButton">
                                    Lock batch
                                </button>
                            </form>
                        @endif

                        @if ($canSettleBatch)
                            <form
                                method="POST"
                                action="{{ route('settlements.resellers.batches.settle', $batch) }}"
                                id="resellerSettlementSettleBatchForm"
                                onsubmit="return confirm('Settle all eligible unpaid reseller invoices in this locked batch after confirming the transfer outside the system?');"
                            >
                                @csrf
                                <div class="fs-13 text-body mb-2">
                                    Records payment for each unpaid eligible invoice in this batch using the persisted invoice totals and market currency.
                                </div>
                                <div class="form-check mb-2">
                                    <input
                                        class="form-check-input"
                                        type="checkbox"
                                        value="1"
                                        name="transfer_confirmed"
                                        id="confirmSettleBatch"
                                        @checked(old('transfer_confirmed'))
                                        required
                                    >
                                    <label class="form-check-label fs-13" for="confirmSettleBatch">
                                        I confirm the external transfer for this reseller batch has been completed and I want to record the payment now.
                                    </label>
                                </div>
                                <div class="mb-2">
                                    <label for="resellerSettleBatchReference" class="form-label fs-13 mb-1">Payment reference</label>
                                    <input
                                        type="text"
                                        name="payment_reference"
                                        id="resellerSettleBatchReference"
                                        class="form-control"
                                        maxlength="100"
                                        value="{{ old('payment_reference') }}"
                                        placeholder="Optional reference"
                                    >
                                </div>
                                <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::ulid() }}">
                                <button type="submit" class="btn btn-primary" id="resellerSettlementSettleBatchButton">
                                    Settle / Mark as Paid
                                </button>
                            </form>
                        @endif
                    </div>
                </div>
            </div>
        @endif

        @if ($isMinus)
            <div class="card bg-white rounded-10 border border-white mb-4" id="resellerSettlementBatchDeductionsCard">
                <div class="p-20 border-bottom">
                    <h4 class="fs-18 mb-1">Deduction records</h4>
                    <div class="fs-13 text-body">
                        One row per debt obligation included in this Minus Report. Amounts are the outstanding balance snapshotted at generation. LKR and MYR stay separate.
                    </div>
                </div>
                <div class="p-20">
                    <div class="default-table-area table-contact-list mb-4">
                        <div class="table-responsive">
                        <table class="table align-middle w-100" id="resellerSettlementBatchDeductionsTable">
                            <thead>
                                <tr>
                                    <th scope="col" class="fw-medium">Reseller</th>
                                    <th scope="col" class="fw-medium">Order</th>
                                    <th scope="col" class="fw-medium">Obligation</th>
                                    <th scope="col" class="fw-medium">Effective date</th>
                                    <th scope="col" class="fw-medium">Outstanding</th>
                                    <th scope="col" class="fw-medium">Currency</th>
                                    <th scope="col" class="fw-medium">Type</th>
                                </tr>
                            </thead>
                            <tbody>
                                @if ($deductionLines && $deductionLines->total() > 0)
                                    @foreach ($deductionLines as $line)
                                        <tr>
                                            <td class="text-body">{{ $line->reseller_name_snapshot ?: '—' }}</td>
                                            <td class="text-body">{{ $line->order_number_snapshot ?: '—' }}</td>
                                            <td class="text-body">{{ $line->debt_obligation_number_snapshot ?: '—' }}</td>
                                            <td class="text-body">{{ optional($line->effective_date_snapshot)->format('Y-m-d') ?? '—' }}</td>
                                            <td class="text-body">{{ number_format((float) $line->outstanding_amount_snapshot, 2) }}</td>
                                            <td class="text-body">{{ $line->currency_code_snapshot ?: '—' }}</td>
                                            <td class="text-body">{{ $line->obligation_type_snapshot ?: '—' }}</td>
                                        </tr>
                                    @endforeach
                                @else
                                    <tr>
                                        <td colspan="7" class="text-center text-muted py-4">
                                            No deduction records on this Minus Report.
                                        </td>
                                    </tr>
                                @endif
                            </tbody>
                        </table>
                        </div>
                    </div>
                    @if ($deductionLines)
                        @include('partials.system-list-pagination', [
                            'paginator' => $deductionLines,
                            'ariaLabel' => 'Reseller deduction records pages',
                        ])
                    @endif
                </div>
            </div>
        @endif

        <div class="card bg-white rounded-10 border border-white mb-4">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-1">Reseller invoices</h4>
                <div class="fs-13 text-body">
                    One row per settlement invoice in this batch. Different currencies for the same reseller are listed separately.
                </div>
            </div>
            <div class="p-20">
                <div class="default-table-area table-contact-list mb-4">
                    <div class="table-responsive">
                    <table class="table align-middle w-100" id="resellerSettlementBatchInvoicesTable">
                        <thead>
                            <tr>
                                <th scope="col" class="fw-medium">Reseller</th>
                                <th scope="col" class="fw-medium">Invoice</th>
                                <th scope="col" class="fw-medium">Gross</th>
                                <th scope="col" class="fw-medium">Debt</th>
                                <th scope="col" class="fw-medium">Net Payable</th>
                                <th scope="col" class="fw-medium">Paid</th>
                                <th scope="col" class="fw-medium">Outstanding</th>
                                <th scope="col" class="fw-medium">Currency</th>
                                <th scope="col" class="fw-medium">Status</th>
                                <th scope="col" class="fw-medium">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @if ($invoices && $invoices->total() > 0)
                                @foreach ($invoices as $invoice)
                                    @php
                                        $resellerName = $invoice->reseller_name_snapshot
                                            ?: ($invoice->reseller?->name ?? '—');
                                        $paymentStatus = $invoice->payment_status ?: '—';
                                        $instructionStatus = $invoice->instruction_status;
                                    @endphp
                                    <tr>
                                        <td class="text-body">{{ $resellerName }}</td>
                                        <td class="text-body">{{ $invoice->invoice_number ?: '—' }}</td>
                                        <td class="text-body">{{ number_format((float) $invoice->gross_earnings_total, 2) }}</td>
                                        <td class="text-body">{{ number_format((float) $invoice->debt_deduction_total, 2) }}</td>
                                        <td class="text-body">{{ number_format((float) $invoice->net_payable, 2) }}</td>
                                        <td class="text-body">{{ number_format((float) $invoice->amount_paid, 2) }}</td>
                                        <td class="text-body">{{ number_format((float) $invoice->outstanding_balance, 2) }}</td>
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
                                            <a
                                                href="{{ route('settlements.resellers.batches.invoices.show', [$batch, $invoice]) }}"
                                                class="btn btn-sm btn-light border"
                                            >
                                                View
                                            </a>
                                        </td>
                                    </tr>
                                @endforeach
                            @else
                                <tr>
                                    <td colspan="10" class="text-center text-muted py-4">
                                        No settlement invoices on this batch.
                                    </td>
                                </tr>
                            @endif
                        </tbody>
                    </table>
                </div>
                </div>
                @if ($invoices)
                    @include('partials.system-list-pagination', [
                        'paginator' => $invoices,
                        'ariaLabel' => 'Reseller settlement invoices pages',
                    ])
                @endif
            </div>
        </div>

        <div class="card bg-white rounded-10 border border-white mb-4" id="resellerSettlementBatchReviewItemsCard">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-1">Review items</h4>
                <div class="fs-13 text-body">
                    Earnings flagged for review (for example negative gross profit). These are excluded from payout invoices.
                </div>
            </div>
            <div class="p-20">
                <div class="default-table-area table-contact-list mb-4">
                    <div class="table-responsive">
                    <table class="table align-middle w-100" id="resellerSettlementBatchReviewItemsTable">
                        <thead>
                            <tr>
                                <th scope="col" class="fw-medium">Order</th>
                                <th scope="col" class="fw-medium">Obligation</th>
                                <th scope="col" class="fw-medium">Gross profit</th>
                                <th scope="col" class="fw-medium">Currency</th>
                                <th scope="col" class="fw-medium">Reason</th>
                                <th scope="col" class="fw-medium">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($reviewItems as $reviewItem)
                                <tr>
                                    <td class="text-body">{{ $reviewItem->order_number_snapshot ?: '—' }}</td>
                                    <td class="text-body">{{ $reviewItem->obligation_number_snapshot ?: '—' }}</td>
                                    <td class="text-body">{{ number_format((float) $reviewItem->gross_reseller_profit, 2) }}</td>
                                    <td class="text-body">{{ $reviewItem->currency_code_snapshot ?: '—' }}</td>
                                    <td class="text-body">{{ $reviewItem->review_reason ?: '—' }}</td>
                                    <td>
                                        <span class="status-badge is-{{ strtolower((string) ($reviewItem->status ?? '')) }}">
                                            {{ $reviewItem->status ?: '—' }}
                                        </span>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="text-center text-muted py-4">
                                        No review items on this batch.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                </div>
            </div>
        </div>
    </div>
@endsection
