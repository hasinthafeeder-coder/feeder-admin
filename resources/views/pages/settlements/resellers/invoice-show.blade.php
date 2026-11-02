@extends('layout_main.app')

@php
    $displayActor = $displayActor ?? static fn (?object $user): string => '—';
    $canRecordPayment = (bool) ($canRecordPayment ?? false);
    $invoiceEligibleForPayment = (bool) ($invoiceEligibleForPayment ?? false);
    $idempotencyKey = $idempotencyKey ?? (string) \Illuminate\Support\Str::ulid();
    $resellerName = $invoice->reseller_name_snapshot
        ?: ($invoice->reseller?->name ?? ($invoice->resellerCompany?->name ?? '—'));
    $currency = $invoice->currency_code_snapshot ?: '—';
    $adjustmentTotal = (float) $invoice->adjustment_total;
    $transferFeeAmount = (float) ($invoice->transfer_fee_amount ?? 0);
    $transferFeeStatus = (string) ($invoice->transfer_fee_status ?? '');
    $earningLines = $invoice->earningLines ?? collect();
    $debtAllocations = $invoice->debtAllocations ?? collect();
    $offsetsIssued = $invoice->offsetsIssued ?? collect();
    $offsetsReceived = $invoice->offsetsReceived ?? collect();
    $payments = $invoice->payments ?? collect();
    $defaultPaymentAmount = old('amount', $invoice->outstanding_balance);
@endphp

@push('styles')
    @include('pages.settlements.resellers.partials.styles')
@endpush

@section('content')
    <div class="main-content-container overflow-hidden reseller-settlement-ui" id="adminResellerSettlementInvoiceDetailPage">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-2 mt-1">
            <div>
                <h3 class="mb-1">Invoice {{ $invoice->invoice_number }}</h3>
                <p class="fs-15 text-body mb-0">
                    {{ $resellerName }} · batch {{ $batch->batch_number }}
                </p>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <a
                    href="{{ route('settlements.resellers.batches.invoices.print', [$batch, $invoice]) }}"
                    class="btn btn-light border"
                    target="_blank"
                    rel="noopener"
                >
                    Print
                </a>
                <a
                    href="{{ route('settlements.resellers.batches.invoices.pdf', [$batch, $invoice]) }}"
                    class="btn btn-light border"
                >
                    Download PDF
                </a>
                <a href="{{ route('settlements.resellers.batches.show', $batch) }}" class="btn btn-light border">Back to batch</a>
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
                <li class="breadcrumb-item">
                    <a href="{{ route('settlements.resellers.batches.show', $batch) }}" class="text-decoration-none">
                        <span class="text-body fs-14 hover">{{ $batch->batch_number }}</span>
                    </a>
                </li>
                <li class="breadcrumb-item active" aria-current="page">
                    <span class="text-secondary">{{ $invoice->invoice_number }}</span>
                </li>
            </ol>
        </nav>

        @if (session('success'))
            <div class="alert alert-success" role="alert" id="resellerSettlementInvoiceSuccess">{{ session('success') }}</div>
        @endif

        @if (session('error'))
            <div class="alert alert-danger" role="alert" id="resellerSettlementInvoiceError">{{ session('error') }}</div>
        @endif

        @if ($errors->any())
            <div class="alert alert-danger" role="alert" id="resellerSettlementInvoiceValidationErrors">
                <ul class="mb-0 ps-3">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="alert alert-light border mb-3" role="note">
            <div class="fw-semibold fs-14 mb-1">Persisted invoice totals only</div>
            <p class="fs-13 text-body mb-0">
                Financial figures below are the invoice's stored gross, debt, adjustment, net, paid, and outstanding amounts.
                Print and PDF views use the same persisted totals and never recalculate payout from live orders.
                Feeder does not transfer funds — record payment only after the transfer outside the system.
            </p>
        </div>

        <div class="card bg-white rounded-10 border border-white mb-4">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-0">Invoice summary</h4>
            </div>
            <div class="p-20">
                <div class="row g-3">
                    <div class="col-md-3">
                        <div class="detail-label">Reseller</div>
                        <div class="detail-value">{{ $resellerName }}</div>
                    </div>
                    <div class="col-md-3">
                        <div class="detail-label">Currency</div>
                        <div class="detail-value">{{ $currency }}</div>
                    </div>
                    <div class="col-md-3">
                        <div class="detail-label">Payment status</div>
                        <span class="status-badge is-{{ strtolower((string) $invoice->payment_status) }}">
                            {{ $invoice->payment_status ?: '—' }}
                        </span>
                        @if ($invoice->paymentStatusCaption() !== '')
                            <div class="fs-12 text-muted mt-1">{{ $invoice->paymentStatusCaption() }}</div>
                        @endif
                    </div>
                    <div class="col-md-3">
                        <div class="detail-label">Instruction status</div>
                        <div class="detail-value">{{ $invoice->instruction_status ?: '—' }}</div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card bg-white rounded-10 border border-white mb-4" id="resellerSettlementInvoiceFinancialBreakdown">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-1">Financial breakdown</h4>
                <div class="fs-13 text-body">Persisted invoice totals for {{ $currency }}.</div>
            </div>
            <div class="p-20">
                <div class="row g-3">
                    <div class="col-md-4 col-lg-2">
                        <div class="detail-label">Gross earnings</div>
                        <div class="detail-value">{{ number_format((float) $invoice->gross_earnings_total, 2) }}</div>
                    </div>
                    <div class="col-md-4 col-lg-2">
                        <div class="detail-label">Debt deduction</div>
                        <div class="detail-value">{{ number_format((float) $invoice->debt_deduction_total, 2) }}</div>
                    </div>
                    <div class="col-md-4 col-lg-2">
                        <div class="detail-label">Adjustment</div>
                        <div class="detail-value">{{ number_format((float) $adjustmentTotal, 2) }}</div>
                    </div>
                    <div class="col-md-4 col-lg-2">
                        <div class="detail-label">Transfer fee</div>
                        <div class="detail-value">{{ number_format($transferFeeAmount, 2) }}</div>
                        @if ($transferFeeStatus === \Feeder\Core\Models\ResellerSettlementInvoice::TRANSFER_FEE_STATUS_NOT_CONFIGURED)
                            <div class="fs-12 text-warning mt-1">transfer_fee_not_configured</div>
                        @endif
                    </div>
                    <div class="col-md-4 col-lg-2">
                        <div class="detail-label">Previous invoice offset</div>
                        <div class="detail-value">{{ number_format((float) ($invoice->previous_invoice_offset_total ?? 0), 2) }}</div>
                        <div class="fs-12 text-muted mt-1">Internal offset, not a bank transfer</div>
                    </div>
                    <div class="col-md-4 col-lg-2">
                        <div class="detail-label">Net payable</div>
                        <div class="detail-value">{{ number_format((float) $invoice->net_payable, 2) }}</div>
                    </div>
                    <div class="col-md-4 col-lg-2">
                        <div class="detail-label">Amount paid</div>
                        <div class="detail-value">{{ number_format((float) $invoice->amount_paid, 2) }}</div>
                        <div class="fs-12 text-muted mt-1">Cash payments only</div>
                    </div>
                    <div class="col-md-4 col-lg-2">
                        <div class="detail-label">Offset applied</div>
                        <div class="detail-value">{{ number_format((float) ($invoice->offset_applied_total ?? 0), 2) }}</div>
                        <div class="fs-12 text-muted mt-1">Settled by a later invoice</div>
                    </div>
                    <div class="col-md-4 col-lg-2">
                        <div class="detail-label">Outstanding</div>
                        <div class="detail-value">{{ number_format((float) $invoice->outstanding_balance, 2) }}</div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card bg-white rounded-10 border border-white mb-4">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-1">Earning lines</h4>
                <div class="fs-13 text-body">Persisted earning obligation lines on this invoice.</div>
            </div>
            <div class="p-20">
                <div class="default-table-area table-contact-list mb-4">
                    <div class="table-responsive">
                    <table class="table align-middle w-100" id="resellerSettlementInvoiceEarningLinesTable">
                        <thead>
                            <tr>
                                <th scope="col" class="fw-medium">Order</th>
                                <th scope="col" class="fw-medium">Obligation</th>
                                <th scope="col" class="fw-medium">Business date</th>
                                <th scope="col" class="fw-medium">COD</th>
                                <th scope="col" class="fw-medium">Service</th>
                                <th scope="col" class="fw-medium">Courier</th>
                                <th scope="col" class="fw-medium">Commission</th>
                                <th scope="col" class="fw-medium">Gross profit</th>
                                <th scope="col" class="fw-medium">Currency</th>
                                <th scope="col" class="fw-medium">Line status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($earningLines as $line)
                                <tr>
                                    <td class="text-body">{{ $line->order_number_snapshot ?: '—' }}</td>
                                    <td class="text-body">{{ $line->obligation_number_snapshot ?: '—' }}</td>
                                    <td class="text-body">{{ optional($line->business_date_snapshot)->format('Y-m-d') ?? '—' }}</td>
                                    <td class="text-body">{{ number_format((float) $line->cod_amount_snapshot, 2) }}</td>
                                    <td class="text-body">{{ number_format((float) $line->service_charge_snapshot, 2) }}</td>
                                    <td class="text-body">{{ number_format((float) $line->courier_charge_snapshot, 2) }}</td>
                                    <td class="text-body">{{ number_format((float) $line->company_commission_snapshot, 2) }}</td>
                                    <td class="text-body">{{ number_format((float) $line->gross_reseller_profit, 2) }}</td>
                                    <td class="text-body">{{ $line->currency_code_snapshot ?: '—' }}</td>
                                    <td>
                                        <span class="status-badge is-{{ strtolower((string) $line->line_payment_status) }}">
                                            {{ $line->line_payment_status ?: '—' }}
                                        </span>
                                        @if ((string) $line->line_payment_status !== \Feeder\Core\Models\ResellerSettlementInvoiceLine::LINE_PAYMENT_STATUS_PAID
                                            && in_array((string) $invoice->payment_status, [
                                                \Feeder\Core\Models\ResellerSettlementInvoice::PAYMENT_STATUS_PARTIALLY_OFFSET,
                                                \Feeder\Core\Models\ResellerSettlementInvoice::PAYMENT_STATUS_OFFSET_SETTLED,
                                                \Feeder\Core\Models\ResellerSettlementInvoice::PAYMENT_STATUS_OFFSET_AND_PAID,
                                                \Feeder\Core\Models\ResellerSettlementInvoice::PAYMENT_STATUS_PARTIAL_AND_OFFSET,
                                            ], true))
                                            <div class="fs-12 text-muted mt-1">Not marked paid. A line is paid only when the invoice is settled entirely by cash.</div>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="10" class="text-center text-muted py-4">No earning lines on this invoice.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                </div>
            </div>
        </div>

        <div class="card bg-white rounded-10 border border-white mb-4">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-1">Debt allocations</h4>
                <div class="fs-13 text-body">Debt amounts allocated against this invoice at generation time.</div>
            </div>
            <div class="p-20">
                <div class="default-table-area table-contact-list mb-4">
                    <div class="table-responsive">
                    <table class="table align-middle w-100" id="resellerSettlementInvoiceDebtAllocationsTable">
                        <thead>
                            <tr>
                                <th scope="col" class="fw-medium">Order</th>
                                <th scope="col" class="fw-medium">Debt obligation</th>
                                <th scope="col" class="fw-medium">Type</th>
                                <th scope="col" class="fw-medium">Return reason</th>
                                <th scope="col" class="fw-medium">Allocated</th>
                                <th scope="col" class="fw-medium">Before</th>
                                <th scope="col" class="fw-medium">After</th>
                                <th scope="col" class="fw-medium">Currency</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($debtAllocations as $allocation)
                                <tr>
                                    <td class="text-body">{{ $allocation->order_number_snapshot ?: '—' }}</td>
                                    <td class="text-body">{{ $allocation->debt_obligation_number_snapshot ?: '—' }}</td>
                                    <td class="text-body">{{ $allocation->obligation_type_snapshot ?: '—' }}</td>
                                    <td class="text-body">{{ $allocation->return_reason_snapshot ?: '—' }}</td>
                                    <td class="text-body">{{ number_format((float) $allocation->allocated_amount, 2) }}</td>
                                    <td class="text-body">{{ number_format((float) $allocation->debt_outstanding_before, 2) }}</td>
                                    <td class="text-body">{{ number_format((float) $allocation->debt_outstanding_after, 2) }}</td>
                                    <td class="text-body">{{ $allocation->currency_code_snapshot ?: '—' }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="8" class="text-center text-muted py-4">No debt allocations on this invoice.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                </div>
            </div>
        </div>

        <div class="card bg-white rounded-10 border border-white mb-4" id="resellerSettlementInvoiceOffsetsCard">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-1">Previous invoice offsets</h4>
                <div class="fs-13 text-body">Internal settlement of older invoice balances. These rows are not bank transfers and do not create payment records.</div>
            </div>
            <div class="p-20">
                <div class="default-table-area table-contact-list mb-4">
                    <div class="table-responsive">
                    <table class="table align-middle w-100" id="resellerSettlementInvoiceOffsetsTable">
                        <thead>
                            <tr>
                                <th scope="col" class="fw-medium">Direction</th>
                                <th scope="col" class="fw-medium">Invoice</th>
                                <th scope="col" class="fw-medium">Amount</th>
                                <th scope="col" class="fw-medium">Target outstanding before</th>
                                <th scope="col" class="fw-medium">Target outstanding after</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($offsetsIssued as $offset)
                                <tr>
                                    <td class="text-body">Applied to older invoice</td>
                                    <td class="text-body">{{ $offset->targetInvoice->invoice_number ?? ('#'.$offset->target_invoice_id) }}</td>
                                    <td class="text-body">{{ number_format((float) $offset->allocated_amount, 2) }}</td>
                                    <td class="text-body">{{ number_format((float) $offset->target_outstanding_before, 2) }}</td>
                                    <td class="text-body">{{ number_format((float) $offset->target_outstanding_after, 2) }}</td>
                                </tr>
                            @empty
                                @if ($offsetsReceived->isEmpty())
                                    <tr>
                                        <td colspan="5" class="text-center text-muted py-4">No previous-invoice offsets on this invoice.</td>
                                    </tr>
                                @endif
                            @endforelse
                            @foreach ($offsetsReceived as $offset)
                                <tr>
                                    <td class="text-body">Received from later invoice</td>
                                    <td class="text-body">{{ $offset->sourceInvoice->invoice_number ?? ('#'.$offset->source_invoice_id) }}</td>
                                    <td class="text-body">{{ number_format((float) $offset->allocated_amount, 2) }}</td>
                                    <td class="text-body">{{ number_format((float) $offset->target_outstanding_before, 2) }}</td>
                                    <td class="text-body">{{ number_format((float) $offset->target_outstanding_after, 2) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                </div>
            </div>
        </div>

        <div class="card bg-white rounded-10 border border-white mb-4">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-1">Payment history</h4>
                <div class="fs-13 text-body">Append-only payment ledger entries for this invoice.</div>
            </div>
            <div class="p-20">
                <div class="default-table-area table-contact-list mb-4">
                    <div class="table-responsive">
                    <table class="table align-middle w-100" id="resellerSettlementInvoicePaymentsTable">
                        <thead>
                            <tr>
                                <th scope="col" class="fw-medium">Payment</th>
                                <th scope="col" class="fw-medium">Type</th>
                                <th scope="col" class="fw-medium">Amount</th>
                                <th scope="col" class="fw-medium">Reference</th>
                                <th scope="col" class="fw-medium">Confirmed</th>
                                <th scope="col" class="fw-medium">By</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($payments as $payment)
                                <tr>
                                    <td class="text-body">
                                        <a href="{{ route('settlements.resellers.payments.show', $payment) }}">
                                            {{ $payment->payment_number }}
                                        </a>
                                    </td>
                                    <td>
                                        <span class="status-badge is-{{ strtolower((string) $payment->entry_type) }}">
                                            {{ $payment->entry_type }}
                                        </span>
                                    </td>
                                    <td class="text-body">
                                        {{ $payment->currency_code_snapshot }}
                                        {{ number_format((float) $payment->amount, 2) }}
                                    </td>
                                    <td class="text-body">{{ $payment->payment_reference ?: '—' }}</td>
                                    <td class="text-body">{{ optional($payment->confirmed_at)->format('Y-m-d H:i') ?? '—' }}</td>
                                    <td class="text-body">{{ $displayActor($payment->confirmedByUser) }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="text-center text-muted py-4">No payments recorded for this invoice.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                </div>
            </div>
        </div>

        @if ($invoiceEligibleForPayment)
            <div class="card bg-white rounded-10 border border-white mb-4" id="resellerSettlementRecordPaymentCard">
                <div class="p-20 border-bottom">
                    <h4 class="fs-18 mb-1">Record payment</h4>
                    <div class="fs-13 text-body">
                        Records a payment against this invoice after the transfer has been completed outside the system.
                        Partial amounts are allowed up to the outstanding balance.
                    </div>
                </div>
                <div class="p-20">
                    <form
                        method="POST"
                        action="{{ route('settlements.resellers.batches.invoices.payments.record', [$batch, $invoice]) }}"
                        id="resellerSettlementRecordPaymentForm"
                        onsubmit="return confirm('Confirm that the transfer for this invoice has already occurred. This will update the invoice payment balances.');"
                    >
                        @csrf
                        <input type="hidden" name="currency_id" value="{{ $invoice->currency_id }}">
                        <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">

                        <div class="row g-3">
                            <div class="col-md-4">
                                <label class="form-label fs-13" for="resellerSettlementPaymentAmount">Amount</label>
                                <input
                                    type="number"
                                    step="0.01"
                                    min="0.01"
                                    class="form-control @error('amount') is-invalid @enderror"
                                    name="amount"
                                    id="resellerSettlementPaymentAmount"
                                    value="{{ $defaultPaymentAmount }}"
                                    required
                                >
                                @error('amount')
                                    <div class="invalid-feedback d-block">{{ $message }}</div>
                                @enderror
                                <div class="fs-12 text-body mt-1">
                                    Outstanding: {{ $currency }} {{ number_format((float) $invoice->outstanding_balance, 2) }}
                                </div>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fs-13" for="resellerSettlementPaymentReference">Payment reference (optional)</label>
                                <input
                                    type="text"
                                    class="form-control @error('payment_reference') is-invalid @enderror"
                                    name="payment_reference"
                                    id="resellerSettlementPaymentReference"
                                    maxlength="100"
                                    value="{{ old('payment_reference') }}"
                                >
                                @error('payment_reference')
                                    <div class="invalid-feedback d-block">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>

                        <div class="form-check mt-3 mb-3">
                            <input
                                class="form-check-input"
                                type="checkbox"
                                value="1"
                                name="transfer_confirmed"
                                id="resellerSettlementTransferConfirmed"
                                @checked(old('transfer_confirmed'))
                                required
                            >
                            <label class="form-check-label fs-13" for="resellerSettlementTransferConfirmed">
                                I confirm the transfer of the amount entered above to the reseller has been completed
                                outside the system. Printing or downloading this invoice is not confirmation.
                            </label>
                        </div>
                        @error('transfer_confirmed')
                            <div class="text-danger fs-13 mb-2">{{ $message }}</div>
                        @enderror

                        <button type="submit" class="btn btn-primary" id="resellerSettlementRecordPaymentButton">
                            Record payment
                        </button>
                    </form>
                </div>
            </div>
        @elseif ($canRecordPayment)
            <div class="alert alert-light border mb-4" id="resellerSettlementPaymentUnavailable" role="status">
                Payment recording is unavailable for this invoice in its current batch or payment state.
            </div>
        @endif
    </div>
@endsection
