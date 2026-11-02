@extends('layout_main.app')

@php
    $payment = $payment;
    $displayActor = $displayActor ?? static fn (?object $user): string => '—';
    $invoice = $payment->invoice;
    $batch = $invoice?->batch;
    $resellerName = $payment->reseller?->name
        ?: ($payment->resellerCompany?->name
            ?: ($invoice?->reseller_name_snapshot ?? '—'));
    $earningLines = $invoice?->earningLines ?? collect();
    $marketCode = $batch?->market_code_snapshot ?: ($batch?->market?->code ?? '—');
    $invoiceUrl = ($batch && $invoice)
        ? route('settlements.resellers.batches.invoices.show', [$batch, $invoice])
        : null;
@endphp

@push('styles')
    @include('pages.settlements.resellers.partials.styles')
@endpush

@section('content')
    <div class="main-content-container overflow-hidden reseller-settlement-ui" id="adminResellerSettlementPaymentDetailPage">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-2 mt-1">
            <div>
                <h3 class="mb-1">{{ $payment->payment_number }}</h3>
                <p class="fs-15 fw-semibold mb-1" id="resellerSettlementPaymentDetailResellerHeading">
                    Reseller: {{ $resellerName }}
                </p>
                <p class="fs-15 text-body mb-0">Recorded reseller payment detail and linked invoice composition.</p>
            </div>
            <a href="{{ route('settlements.resellers.payments') }}" class="btn btn-light border">Back to payments</a>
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
                    <a href="{{ route('settlements.resellers.payments') }}" class="text-decoration-none">
                        <span class="text-body fs-14 hover">Reseller Payments</span>
                    </a>
                </li>
                <li class="breadcrumb-item active" aria-current="page">
                    <span class="text-secondary">{{ $payment->payment_number }}</span>
                </li>
            </ol>
        </nav>

        <div class="card bg-white rounded-10 border border-white mb-4">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-0">Payment detail</h4>
            </div>
            <div class="p-20">
                <div class="row g-3">
                    <div class="col-md-3">
                        <div class="detail-label">Entry Type</div>
                        <span class="status-badge is-{{ strtolower((string) $payment->entry_type) }}">{{ $payment->entry_type }}</span>
                    </div>
                    <div class="col-md-3">
                        <div class="detail-label">Reseller</div>
                        <div class="detail-value" id="resellerSettlementPaymentDetailReseller">
                            {{ $resellerName }}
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
                        <div class="detail-value" id="resellerSettlementPaymentPaidTotal">
                            {{ $payment->currency_code_snapshot }} {{ number_format((float) $payment->amount, 2) }}
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="detail-label">Invoice</div>
                        <div class="detail-value">
                            @if ($invoiceUrl)
                                <a href="{{ $invoiceUrl }}">{{ $invoice->invoice_number }}</a>
                            @else
                                {{ $invoice?->invoice_number ?? '—' }}
                            @endif
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="detail-label">Payment reference</div>
                        <div class="detail-value">{{ $payment->payment_reference ?: '—' }}</div>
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
                                <a href="{{ route('settlements.resellers.batches.show', $batch) }}">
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

        @if ($invoice)
            <div class="card bg-white rounded-10 border border-white mb-4">
                <div class="p-20 border-bottom">
                    <h4 class="fs-18 mb-1">Linked invoice totals</h4>
                    <div class="fs-13 text-body">Persisted invoice balances at the time of viewing.</div>
                </div>
                <div class="p-20">
                    <div class="row g-3">
                        <div class="col-md-3">
                            <div class="detail-label">Gross</div>
                            <div class="detail-value">{{ number_format((float) $invoice->gross_earnings_total, 2) }}</div>
                        </div>
                        <div class="col-md-3">
                            <div class="detail-label">Debt</div>
                            <div class="detail-value">{{ number_format((float) $invoice->debt_deduction_total, 2) }}</div>
                        </div>
                        <div class="col-md-3">
                            <div class="detail-label">Net payable</div>
                            <div class="detail-value">{{ number_format((float) $invoice->net_payable, 2) }}</div>
                        </div>
                        <div class="col-md-3">
                            <div class="detail-label">Outstanding</div>
                            <div class="detail-value">{{ number_format((float) $invoice->outstanding_balance, 2) }}</div>
                        </div>
                    </div>
                </div>
            </div>
        @endif

        <div class="card bg-white rounded-10 border border-white mb-4" id="resellerSettlementPaymentEarningBreakdown">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-1">Earning lines on linked invoice</h4>
                <div class="fs-13 text-body">
                    Invoice earning lines linked to this payment's settlement invoice. Separate per-earning payment
                    allocation rows are not stored on the payment ledger.
                </div>
            </div>
            <div class="p-20">
                <div class="default-table-area table-contact-list mb-4">
                    <div class="table-responsive">
                    <table class="table align-middle w-100" id="resellerSettlementPaymentEarningsTable">
                        <thead>
                            <tr>
                                <th scope="col" class="fw-medium">Order</th>
                                <th scope="col" class="fw-medium">Obligation</th>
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
                                    <td class="text-body">{{ number_format((float) $line->gross_reseller_profit, 2) }}</td>
                                    <td class="text-body">{{ $line->currency_code_snapshot ?: '—' }}</td>
                                    <td>
                                        <span class="status-badge is-{{ strtolower((string) $line->line_payment_status) }}">
                                            {{ $line->line_payment_status ?: '—' }}
                                        </span>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="text-center text-muted py-4">
                                        No earning lines are linked to this payment's invoice.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                </div>
                <div class="mt-3 fs-14 fw-semibold">
                    Total paid for this payment:
                    {{ $payment->currency_code_snapshot }}
                    {{ number_format((float) $payment->amount, 2) }}
                </div>
            </div>
        </div>
    </div>
@endsection
