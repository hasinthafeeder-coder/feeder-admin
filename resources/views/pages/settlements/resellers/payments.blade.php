@extends('layout_main.app')

@php
    $payments = $payments ?? null;
    $displayActor = $displayActor ?? static fn (?object $user): string => '—';
@endphp

@push('styles')
    @include('pages.settlements.resellers.partials.styles')
@endpush

@section('content')
    <div class="main-content-container overflow-hidden reseller-settlement-ui" id="adminResellerSettlementPaymentsPage">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-2 mt-1">
            <div>
                <h3 class="mb-1">Reseller Payments</h3>
                <p class="fs-15 text-body mb-0">
                    Recorded reseller payments from the append-only payment ledger.
                    Record actual payments from the settlement invoice detail page. Reversal actions are not enabled here.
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
                    <span class="text-secondary">Reseller Payments</span>
                </li>
            </ol>
        </nav>

        <div class="alert alert-light border mb-3" role="note">
            <div class="fw-semibold fs-14 mb-1">Ledger safety</div>
            <p class="fs-13 text-body mb-0">
                Payments appear here only after explicit confirmation that a transfer was completed outside the system.
                Unpaid settlement batches and print/PDF views are never counted as completed payments.
            </p>
        </div>

        <div class="card bg-white rounded-10 border border-white mb-4" id="resellerSettlementPaymentsCard">
            <div class="p-20 border-bottom d-flex justify-content-between align-items-start flex-wrap gap-2">
                <div>
                    <h4 class="fs-18 mb-1">Recorded payments</h4>
                    <div class="fs-13 text-body">
                        Confirmed payment ledger entries only. Reversals are not listed on this index.
                    </div>
                </div>
            </div>
            <div class="p-20">
                @if ($payments && $payments->total() > 0)
                    <div class="default-table-area table-contact-list mb-4">
                        <div class="table-responsive">
                        <table class="table align-middle w-100" id="resellerSettlementPaymentsTable">
                            <thead>
                                <tr>
                                    <th scope="col" class="fw-medium">Payment</th>
                                    <th scope="col" class="fw-medium">Reseller</th>
                                    <th scope="col" class="fw-medium">Invoice</th>
                                    <th scope="col" class="fw-medium">Batch</th>
                                    <th scope="col" class="fw-medium">Amount</th>
                                    <th scope="col" class="fw-medium">Reference</th>
                                    <th scope="col" class="fw-medium">Confirmed</th>
                                    <th scope="col" class="fw-medium">By</th>
                                    <th scope="col" class="fw-medium text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($payments as $payment)
                                    @php
                                        $invoice = $payment->invoice;
                                        $batch = $invoice?->batch;
                                        $resellerName = $payment->reseller?->name
                                            ?: ($invoice?->reseller_name_snapshot ?? '—');
                                    @endphp
                                    <tr>
                                        <td class="text-body">{{ $payment->payment_number }}</td>
                                        <td class="text-body">{{ $resellerName }}</td>
                                        <td class="text-body">
                                            @if ($batch && $invoice)
                                                <a href="{{ route('settlements.resellers.batches.invoices.show', [$batch, $invoice]) }}">
                                                    {{ $invoice->invoice_number }}
                                                </a>
                                            @else
                                                {{ $invoice?->invoice_number ?? '—' }}
                                            @endif
                                        </td>
                                        <td class="text-body">
                                            @if ($batch)
                                                <a href="{{ route('settlements.resellers.batches.show', $batch) }}">
                                                    {{ $batch->batch_number }}
                                                </a>
                                            @else
                                                —
                                            @endif
                                        </td>
                                        <td class="text-body">
                                            {{ $payment->currency_code_snapshot }}
                                            {{ number_format((float) $payment->amount, 2) }}
                                        </td>
                                        <td class="text-body">{{ $payment->payment_reference ?: '—' }}</td>
                                        <td class="text-body">{{ optional($payment->confirmed_at)->format('Y-m-d H:i') ?? '—' }}</td>
                                        <td class="text-body">{{ $displayActor($payment->confirmedByUser) }}</td>
                                        <td class="text-end">
                                            <a
                                                href="{{ route('settlements.resellers.payments.show', $payment) }}"
                                                class="btn btn-sm btn-light border"
                                            >
                                                View
                                            </a>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    </div>
                    @include('partials.system-list-pagination', [
                        'paginator' => $payments,
                        'ariaLabel' => 'Reseller settlement payment pages',
                    ])
                @else
                    <div class="text-center text-muted py-4" id="resellerSettlementPaymentsEmpty">
                        No reseller payment records have been confirmed yet.
                    </div>
                @endif
            </div>
        </div>
    </div>
@endsection
