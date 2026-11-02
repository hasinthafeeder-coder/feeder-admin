@extends('layout_main.app')

@php
    $supplierName = $supplierCompany->name
        ?? ($invoices->first()?->supplier_company_name_snapshot ?? 'Supplier');
    $canRecordPayment = (bool) ($canRecordPayment ?? false);
    $invoiceEligibleForPayment = $invoiceEligibleForPayment
        ?? static fn (): bool => false;
    $displayActor = $displayActor ?? static fn (?object $user): string => '—';
@endphp

@push('styles')
    @include('pages.settlements.suppliers.partials.styles')
@endpush

@section('content')
    <div class="main-content-container overflow-hidden supplier-settlement-ui" id="adminSupplierSettlementBatchSupplierPage">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-2 mt-1">
            <div>
                <h3 class="mb-1">{{ $supplierName }}</h3>
                <p class="fs-15 text-body mb-0">
                    Order-level payable breakdown for batch {{ $batch->batch_number }}.
                </p>
            </div>
            <a href="{{ route('settlements.suppliers.batches.show', $batch) }}" class="btn btn-light border">Back to batch</a>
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
                <li class="breadcrumb-item">
                    <a href="{{ route('settlements.suppliers.batches.show', $batch) }}" class="text-decoration-none">
                        <span class="text-body fs-14 hover">{{ $batch->batch_number }}</span>
                    </a>
                </li>
                <li class="breadcrumb-item active" aria-current="page">
                    <span class="text-secondary">{{ $supplierName }}</span>
                </li>
            </ol>
        </nav>

        @if (session('success'))
            <div class="alert alert-success" role="alert" id="supplierSettlementPaymentSuccess">{{ session('success') }}</div>
        @endif

        @if (session('error'))
            <div class="alert alert-danger" role="alert" id="supplierSettlementPaymentError">{{ session('error') }}</div>
        @endif

        @if ($errors->any())
            <div class="alert alert-danger" role="alert" id="supplierSettlementPaymentValidationErrors">
                <ul class="mb-0 ps-3">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="alert alert-light border mb-3" role="note">
            <div class="fw-semibold fs-14 mb-1">Batch + supplier scoped</div>
            <p class="fs-13 text-body mb-0">
                Lines below are loaded only for batch {{ $batch->batch_number }} and this supplier.
                Separate deduction and adjustment ledgers are not stored on invoice lines.
                Preparing or downloading a settlement workbook is not payment confirmation;
                Feeder does not transfer funds — record payment only after the manual bank transaction outside the system.
            </p>
        </div>

        @foreach ($invoices as $invoice)
            @php
                $showPaymentForm = $invoiceEligibleForPayment($invoice);
                $effectivePayment = $invoice->effectivePayment;
                $isPaid = $invoice->payment_status === \Feeder\Core\Models\SupplierSettlementInvoice::PAYMENT_STATUS_PAID
                    && $effectivePayment !== null;
            @endphp
            <div class="card bg-white rounded-10 border border-white mb-4" id="supplierSettlementInvoiceCard-{{ $invoice->uuid }}">
                <div class="p-20 border-bottom d-flex justify-content-between align-items-start flex-wrap gap-2">
                    <div>
                        <h4 class="fs-18 mb-1">Invoice {{ $invoice->invoice_number }}</h4>
                        @php
                            $transferFeeAmount = (float) ($invoice->transfer_fee_amount ?? 0);
                            $transferFeeStatus = (string) ($invoice->transfer_fee_status ?? '');
                            $netPayable = (float) ($invoice->net_payable ?? $invoice->payable_total);
                        @endphp
                        <div class="fs-13 text-body">
                            Gross {{ number_format((float) $invoice->payable_total, 2) }}
                            · Transfer fee {{ number_format($transferFeeAmount, 2) }}
                            · Net {{ number_format($netPayable, 2) }}
                            {{ $invoice->currency_code_snapshot }}
                            ·
                            <span class="status-badge is-{{ strtolower((string) $invoice->payment_status) }}">
                                {{ $invoice->payment_status }}
                            </span>
                            @if (filled($invoice->instruction_status))
                                <span class="ms-1">Instruction: {{ $invoice->instruction_status }}</span>
                            @endif
                            @if ($transferFeeStatus === \Feeder\Core\Models\SupplierSettlementInvoice::TRANSFER_FEE_STATUS_NOT_CONFIGURED)
                                <div class="fs-12 text-warning mt-1">transfer_fee_not_configured</div>
                            @endif
                        </div>
                    </div>
                    <div class="d-flex flex-wrap gap-1">
                        <a
                            href="{{ route('settlements.suppliers.batches.suppliers.invoices.print', [$batch, $supplierCompany, $invoice]) }}"
                            class="btn btn-sm btn-light border"
                            target="_blank"
                            rel="noopener"
                        >
                            Print Invoice
                        </a>
                        <a
                            href="{{ route('settlements.suppliers.batches.suppliers.invoices.pdf', [$batch, $supplierCompany, $invoice]) }}"
                            class="btn btn-sm btn-light border"
                        >
                            Download PDF
                        </a>
                    </div>
                </div>
                <div class="p-20">
                    <div class="default-table-area table-contact-list mb-4">
                        <div class="table-responsive">
                        <table class="table align-middle w-100">
                            <thead>
                                <tr>
                                    <th scope="col" class="fw-medium">Order</th>
                                    <th scope="col" class="fw-medium">Order Item</th>
                                    <th scope="col" class="fw-medium">Product / Variant</th>
                                    <th scope="col" class="fw-medium">Qty</th>
                                    <th scope="col" class="fw-medium">Unit Cost</th>
                                    <th scope="col" class="fw-medium">Line Amount</th>
                                    <th scope="col" class="fw-medium">Currency</th>
                                    <th scope="col" class="fw-medium">Line Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($invoice->payableLines as $line)
                                    <tr>
                                        <td class="text-body">{{ $line->order_number_snapshot }}</td>
                                        <td class="text-body">#{{ $line->order_item_id }}</td>
                                        <td class="text-body">{{ $line->product_name_snapshot }} / {{ $line->variant_name_snapshot }}</td>
                                        <td class="text-body">{{ number_format((int) $line->quantity) }}</td>
                                        <td class="text-body">{{ number_format((float) $line->unit_cost, 2) }}</td>
                                        <td class="text-body">{{ number_format((float) $line->line_payable, 2) }}</td>
                                        <td class="text-body">{{ $line->currency_code_snapshot }}</td>
                                        <td><span class="status-badge is-{{ strtolower((string) $line->line_payment_status) }}">{{ $line->line_payment_status }}</span></td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="8" class="text-center text-muted py-4">No payable lines on this invoice.</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    </div>

                    @if ($isPaid)
                        <div class="mt-4 p-3 border rounded-3 bg-light" id="supplierSettlementRecordedPayment-{{ $invoice->uuid }}">
                            <div class="fw-semibold fs-14 mb-2">Recorded payment</div>
                            <div class="row g-3">
                                <div class="col-md-3">
                                    <div class="detail-label">Payment number</div>
                                    <div class="detail-value">
                                        <a href="{{ route('settlements.suppliers.payments.show', $effectivePayment) }}">
                                            {{ $effectivePayment->payment_number }}
                                        </a>
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <div class="detail-label">Amount</div>
                                    <div class="detail-value">
                                        {{ $effectivePayment->currency_code_snapshot }}
                                        {{ number_format((float) $effectivePayment->amount, 2) }}
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <div class="detail-label">Bank reference</div>
                                    <div class="detail-value">{{ $effectivePayment->bank_reference ?: '—' }}</div>
                                </div>
                                <div class="col-md-3">
                                    <div class="detail-label">Confirmed</div>
                                    <div class="detail-value">
                                        {{ optional($effectivePayment->confirmed_at)->format('Y-m-d H:i') ?? '—' }}
                                        <div class="fs-12 text-body">{{ $displayActor($effectivePayment->confirmedByUser) }}</div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    @elseif ($showPaymentForm)
                        <div class="mt-4 p-3 border rounded-3" id="supplierSettlementRecordPaymentPanel-{{ $invoice->uuid }}">
                            <div class="fw-semibold fs-14 mb-1">Record actual payment</div>
                            <p class="fs-13 text-body mb-3">
                                Records a full payment equal to the invoice net payable (gross minus bank transfer fee).
                                Partial payments are not supported. Bank export preparation is separate and does not mark this invoice paid.
                            </p>
                            <form
                                method="POST"
                                action="{{ route('settlements.suppliers.batches.suppliers.invoices.payments.record', [$batch, $supplierCompany, $invoice]) }}"
                                id="supplierSettlementRecordPaymentForm-{{ $invoice->uuid }}"
                                onsubmit="return confirm('Confirm that the bank transfer for this invoice has already occurred. This will mark the invoice as PAID.');"
                            >
                                @csrf
                                <input type="hidden" name="amount" value="{{ $invoice->net_payable ?? $invoice->payable_total }}">
                                <input type="hidden" name="currency_id" value="{{ $invoice->currency_id }}">
                                <input type="hidden" name="idempotency_key" value="{{ \Illuminate\Support\Str::lower(\Illuminate\Support\Str::ulid()) }}">

                                <div class="mb-3">
                                    <label class="form-label fs-13" for="bankReference-{{ $invoice->uuid }}">Bank reference (optional)</label>
                                    <input
                                        type="text"
                                        class="form-control"
                                        name="bank_reference"
                                        id="bankReference-{{ $invoice->uuid }}"
                                        maxlength="100"
                                        value="{{ old('bank_reference') }}"
                                    >
                                </div>

                                <div class="form-check mb-3">
                                    <input
                                        class="form-check-input"
                                        type="checkbox"
                                        value="1"
                                        name="bank_transfer_confirmed"
                                        id="bankTransferConfirmed-{{ $invoice->uuid }}"
                                        @checked(old('bank_transfer_confirmed'))
                                        required
                                    >
                                    <label class="form-check-label fs-13" for="bankTransferConfirmed-{{ $invoice->uuid }}">
                                        I confirm the bank transfer of
                                        {{ number_format((float) ($invoice->net_payable ?? $invoice->payable_total), 2) }}
                                        {{ $invoice->currency_code_snapshot }}
                                        has been completed outside the system. Preparing or downloading a settlement workbook is not confirmation.
                                    </label>
                                </div>

                                <button
                                    type="submit"
                                    class="btn btn-primary"
                                    id="supplierSettlementRecordPaymentButton-{{ $invoice->uuid }}"
                                >
                                    Record payment
                                </button>
                            </form>
                        </div>
                    @elseif ($canRecordPayment)
                        <div class="mt-3 fs-13 text-body" id="supplierSettlementPaymentUnavailable-{{ $invoice->uuid }}">
                            Payment recording is unavailable for this invoice in its current batch or payment state.
                        </div>
                    @endif
                </div>
            </div>
        @endforeach
    </div>
@endsection
