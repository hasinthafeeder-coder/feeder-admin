@extends('layout_main.app')

@php
    $payment = $payment;
    $displayActor = $displayActor ?? static fn (?object $user): string => '—';
    $original = $payment->entry_type === 'REVERSAL' ? $payment->reversedPayment : $payment;
    $reversal = $payment->entry_type === 'REVERSAL' ? $payment : $payment->reversal;
    $invoice = $payment->invoice;
    $batch = $invoice?->batch;
    $supplierCompany = $payment->supplierCompany;
    $supplierCompanyName = $supplierCompanyName
        ?? ($supplierCompany?->name
            ?: ($invoice?->supplier_company_name_snapshot ?? '—'));
    $payableLines = $invoice?->payableLines ?? collect();
    $marketCode = $batch?->market_code_snapshot ?: ($batch?->market?->code ?? '—');
    $supplierInvoiceUrl = ($batch && $supplierCompany && $invoice)
        ? route('settlements.suppliers.batches.suppliers.show', [$batch, $supplierCompany])
        : null;
    $coversFullInvoice = $invoice !== null
        && $payment->entry_type === \Feeder\Core\Models\SupplierPayment::ENTRY_TYPE_PAYMENT
        && round((float) $payment->amount, 2) === round((float) ($invoice->net_payable ?? $invoice->payable_total), 2);
@endphp

@push('styles')
    @include('pages.settlements.suppliers.partials.styles')
@endpush

@section('content')
    <div class="main-content-container overflow-hidden supplier-settlement-ui" id="adminSupplierSettlementPaymentDetailPage">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-2 mt-1">
            <div>
                <h3 class="mb-1">{{ $payment->payment_number }}</h3>
                <p class="fs-15 fw-semibold mb-1" id="supplierSettlementPaymentDetailSupplierCompanyHeading">
                    Supplier Company: {{ $supplierCompanyName }}
                </p>
                <p class="fs-15 text-body mb-0">Recorded supplier payment batch detail and order breakdown.</p>
            </div>
            <a href="{{ $paymentsIndexUrl ?? route('settlements.suppliers.payments') }}" class="btn btn-light border">Back to payments</a>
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
                    <a href="{{ $paymentsIndexUrl ?? route('settlements.suppliers.payments') }}" class="text-decoration-none">
                        <span class="text-body fs-14 hover">Supplier Payments</span>
                    </a>
                </li>
                <li class="breadcrumb-item active" aria-current="page">
                    <span class="text-secondary">{{ $payment->payment_number }}</span>
                </li>
            </ol>
        </nav>

        <div class="card bg-white rounded-10 border border-white mb-4">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-0">Payment batch</h4>
            </div>
            <div class="p-20">
                <div class="row g-3">
                    <div class="col-md-3">
                        <div class="detail-label">Entry Type</div>
                        <span class="status-badge is-{{ strtolower((string) $payment->entry_type) }}">{{ $payment->entry_type }}</span>
                    </div>
                    <div class="col-md-3">
                        <div class="detail-label">Supplier Company</div>
                        <div class="detail-value" id="supplierSettlementPaymentDetailSupplierCompany">
                            {{ $supplierCompanyName }}
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="detail-label">Market / Currency</div>
                        <div class="detail-value">
                            {{ $marketCode }} / {{ $payment->currency_code_snapshot ?: '—' }}
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="detail-label">Paid amount</div>
                        <div class="detail-value" id="supplierSettlementPaymentPaidTotal">
                            {{ $payment->currency_code_snapshot }} {{ number_format((float) $payment->amount, 2) }}
                        </div>
                    </div>
                    @if ($invoice !== null)
                        <div class="col-md-3">
                            <div class="detail-label">Invoice gross / fee / net</div>
                            <div class="detail-value" id="supplierSettlementPaymentInvoiceFeeBreakdown">
                                {{ number_format((float) $invoice->payable_total, 2) }}
                                /
                                {{ number_format((float) ($invoice->transfer_fee_amount ?? 0), 2) }}
                                /
                                {{ number_format((float) ($invoice->net_payable ?? $invoice->payable_total), 2) }}
                            </div>
                        </div>
                    @endif
                    <div class="col-md-3">
                        <div class="detail-label">Invoice</div>
                        <div class="detail-value">
                            @if ($supplierInvoiceUrl)
                                <a href="{{ $supplierInvoiceUrl }}">{{ $invoice->invoice_number }}</a>
                            @else
                                {{ $invoice?->invoice_number ?? '—' }}
                            @endif
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="detail-label">Payment reference</div>
                        <div class="detail-value">{{ $payment->bank_reference ?: '—' }}</div>
                    </div>
                    <div class="col-md-3">
                        <div class="detail-label">Payment date</div>
                        <div class="detail-value">{{ optional($payment->confirmed_at)->format('Y-m-d H:i') ?? '—' }}</div>
                    </div>
                    <div class="col-md-3">
                        <div class="detail-label">Confirmed By</div>
                        <div class="detail-value">{{ $displayActor($payment->confirmedByUser) }}</div>
                    </div>
                    <div class="col-md-3">
                        <div class="detail-label">Batch</div>
                        <div class="detail-value">
                            @if ($batch)
                                <a href="{{ route('settlements.suppliers.batches.show', $batch) }}">
                                    {{ $batch->batch_number }}
                                </a>
                            @else
                                —
                            @endif
                        </div>
                    </div>
                    @if ($payment->reversal_reason)
                        <div class="col-12">
                            <div class="detail-label">Reversal Reason</div>
                            <div class="detail-value">{{ $payment->reversal_reason }}</div>
                        </div>
                    @endif
                </div>
            </div>
        </div>

        <div class="card bg-white rounded-10 border border-white mb-4" id="supplierSettlementPaymentOrderBreakdown">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-1">Orders included</h4>
                <div class="fs-13 text-body">
                    @if ($coversFullInvoice)
                        Invoice payable lines covered by this recorded payment. Payments are stored at invoice level;
                        line amounts below are the settlement invoice composition for the paid total
                        {{ $payment->currency_code_snapshot }} {{ number_format((float) $payment->amount, 2) }}.
                    @else
                        Invoice payable lines linked to this payment's settlement invoice. Separate per-order payment
                        allocation rows are not stored on the payment ledger.
                    @endif
                </div>
            </div>
            <div class="p-20">
                <div class="default-table-area table-contact-list mb-4">
                    <div class="table-responsive">
                    <table class="table align-middle w-100" id="supplierSettlementPaymentOrdersTable">
                        <thead>
                            <tr>
                                <th scope="col" class="fw-medium">Order</th>
                                <th scope="col" class="fw-medium">Order item</th>
                                <th scope="col" class="fw-medium">Product / Variant</th>
                                <th scope="col" class="fw-medium">Qty</th>
                                <th scope="col" class="fw-medium">Amount</th>
                                <th scope="col" class="fw-medium">Currency</th>
                                <th scope="col" class="fw-medium">Line status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($payableLines as $line)
                                <tr>
                                    <td class="text-body">{{ $line->order_number_snapshot }}</td>
                                    <td class="text-body">#{{ $line->order_item_id }}</td>
                                    <td class="text-body">{{ $line->product_name_snapshot }} / {{ $line->variant_name_snapshot }}</td>
                                    <td class="text-body">{{ number_format((int) $line->quantity) }}</td>
                                    <td class="text-body">{{ number_format((float) $line->line_payable, 2) }}</td>
                                    <td class="text-body">{{ $line->currency_code_snapshot }}</td>
                                    <td>
                                        <span class="status-badge is-{{ strtolower((string) $line->line_payment_status) }}">
                                            {{ $line->line_payment_status }}
                                        </span>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="7" class="text-center text-muted py-4">
                                        No payable order lines are linked to this payment's invoice.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                </div>
                <div class="mt-3 fs-14 fw-semibold">
                    Total paid for supplier batch:
                    {{ $payment->currency_code_snapshot }}
                    {{ number_format((float) $payment->amount, 2) }}
                </div>
            </div>
        </div>

        <div class="card bg-white rounded-10 border border-white mb-4" id="supplierSettlementReversalReview">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-1">Reversal Review</h4>
                <div class="fs-13 text-body">Original payment and related reversal shown clearly when present.</div>
            </div>
            <div class="p-20">
                <div class="row g-3">
                    <div class="col-lg-6">
                        <div class="detail-label mb-2">Original Payment</div>
                        <div class="border rounded-10 p-3 h-100">
                            @if ($original)
                                <div class="detail-value mb-2">{{ $original->payment_number }}</div>
                                <div class="fs-13 text-body mb-1">Type: {{ $original->entry_type }}</div>
                                <div class="fs-13 text-body mb-1">
                                    Amount: {{ $original->currency_code_snapshot }} {{ number_format((float) $original->amount, 2) }}
                                </div>
                                <div class="fs-13 text-body mb-1">Bank reference: {{ $original->bank_reference ?: '—' }}</div>
                                <div class="fs-13 text-body mb-1">Confirmed: {{ optional($original->confirmed_at)->format('Y-m-d H:i') ?? '—' }}</div>
                                <div class="fs-13 text-body">By: {{ $displayActor($original->confirmedByUser) }}</div>
                            @else
                                <div class="text-muted">No original payment linked.</div>
                            @endif
                        </div>
                    </div>
                    <div class="col-lg-6">
                        <div class="detail-label mb-2">Reversal</div>
                        <div class="border rounded-10 p-3 h-100">
                            @if ($reversal)
                                <div class="detail-value mb-2">{{ $reversal->payment_number }}</div>
                                <div class="fs-13 text-body mb-1">Type: {{ $reversal->entry_type }}</div>
                                <div class="fs-13 text-body mb-1">
                                    Amount: {{ $reversal->currency_code_snapshot }} {{ number_format((float) $reversal->amount, 2) }}
                                </div>
                                <div class="fs-13 text-body mb-1">Bank reference: {{ $reversal->bank_reference ?: '—' }}</div>
                                <div class="fs-13 text-body mb-1">Confirmed: {{ optional($reversal->confirmed_at)->format('Y-m-d H:i') ?? '—' }}</div>
                                <div class="fs-13 text-body mb-1">By: {{ $displayActor($reversal->confirmedByUser) }}</div>
                                <div class="fs-13 text-body">Reason: {{ $reversal->reversal_reason ?: '—' }}</div>
                            @else
                                <div class="text-muted">No reversal recorded for this payment.</div>
                            @endif
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
