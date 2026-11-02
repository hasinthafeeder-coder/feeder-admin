@extends('layout_main.app')

@php
    $supplierBreakdown = $supplierBreakdown ?? null;
    $filterSuppliers = $filterSuppliers ?? collect();
    $selectedSupplierCompany = $selectedSupplierCompany ?? null;
    $hasActiveFilters = (bool) ($hasActiveFilters ?? false);
    $dateRangeInvalid = (bool) ($dateRangeInvalid ?? false);
    $filters = $filters ?? [
        'supplier_company_id' => '',
        'payment_date_from' => '',
        'payment_date_to' => '',
    ];
@endphp

@push('styles')
    @include('pages.settlements.suppliers.partials.styles')
@endpush

@section('content')
    <div class="main-content-container overflow-hidden supplier-settlement-ui" id="adminSupplierSettlementPaymentsPage">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-2 mt-1">
            <div>
                <h3 class="mb-1">Supplier Payments</h3>
                <p class="fs-15 text-body mb-0">
                    Recorded supplier payments from the append-only payment ledger, grouped by supplier company and currency.
                    Record actual payments from the batch supplier invoice page. Reversal actions are not enabled here.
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
                    <span class="text-secondary">Supplier Payments</span>
                </li>
            </ol>
        </nav>

        <div class="alert alert-light border mb-3" role="note">
            <div class="fw-semibold fs-14 mb-1">Ledger safety</div>
            <p class="fs-13 text-body mb-0">
                A settlement workbook never implies a transfer succeeded. Payments appear here only after explicit confirmation
                that a manual bank transaction was completed outside the system.
                Unverified reversals are not available from this UI.
                READY exports and unpaid settlement batches are never counted as completed payments.
            </p>
        </div>

        <div class="card bg-white rounded-10 border border-white mb-4" id="supplierSettlementPaymentFilters">
            <div class="p-20">
                <form method="GET" action="{{ route('settlements.suppliers.payments') }}" class="row g-3 align-items-end" id="supplierSettlementPaymentFilterForm">
                    <div class="col-md-4 col-lg-3">
                        <label for="supplierPaymentSupplierFilter" class="label fs-14 mb-2">Supplier Company</label>
                        <select
                            class="form-select form-control"
                            id="supplierPaymentSupplierFilter"
                            name="supplier_company_id"
                        >
                            <option value="">All Suppliers</option>
                            @foreach ($filterSuppliers as $supplier)
                                <option
                                    value="{{ $supplier->id }}"
                                    @selected((string) ($filters['supplier_company_id'] ?? '') === (string) $supplier->id)
                                >
                                    {{ $supplier->name }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4 col-lg-3">
                        <label for="supplierPaymentDateFromFilter" class="label fs-14 mb-2">Payment Date From</label>
                        <input
                            type="date"
                            class="form-control"
                            id="supplierPaymentDateFromFilter"
                            name="payment_date_from"
                            value="{{ $filters['payment_date_from'] ?? '' }}"
                        >
                    </div>
                    <div class="col-md-4 col-lg-3">
                        <label for="supplierPaymentDateToFilter" class="label fs-14 mb-2">Payment Date To</label>
                        <input
                            type="date"
                            class="form-control"
                            id="supplierPaymentDateToFilter"
                            name="payment_date_to"
                            value="{{ $filters['payment_date_to'] ?? '' }}"
                        >
                    </div>
                    <div class="col-auto d-flex flex-wrap gap-2">
                        <button type="submit" class="btn btn-primary text-white" id="supplierSettlementPaymentFilterApply">
                            Filter
                        </button>
                        <a
                            href="{{ route('settlements.suppliers.payments') }}"
                            class="btn btn-light border"
                            id="supplierSettlementPaymentFilterClear"
                        >
                            Clear Filters
                        </a>
                    </div>
                </form>
                @if ($dateRangeInvalid)
                    <div class="alert alert-warning border mt-3 mb-0" id="supplierSettlementPaymentDateRangeInvalid" role="alert">
                        Payment Date From cannot be later than Payment Date To. No payments are shown for this range.
                    </div>
                @endif
            </div>
        </div>

        <div class="card bg-white rounded-10 border border-white mb-4" id="supplierSettlementSupplierBreakdown">
            <div class="p-20 border-bottom d-flex justify-content-between align-items-start flex-wrap gap-2">
                <div>
                    <h4 class="fs-18 mb-1">Supplier-wise Payments</h4>
                    <div class="fs-13 text-body">
                        Recorded payment ledger totals grouped by supplier company and currency. Unpaid settlement invoices without payments are excluded.
                    </div>
                </div>
            </div>
            <div class="p-20">
                @if ($supplierBreakdown && $supplierBreakdown->total() > 0)
                    <div class="default-table-area table-contact-list mb-4">
                        <div class="table-responsive">
                        <table class="table align-middle w-100" id="supplierSettlementSupplierBreakdownTable">
                            <thead>
                                <tr>
                                    <th scope="col" class="fw-medium">Supplier Company</th>
                                    <th scope="col" class="fw-medium">Currency</th>
                                    <th scope="col" class="fw-medium">Number of recorded payments</th>
                                    <th scope="col" class="fw-medium">Total Paid</th>
                                    <th scope="col" class="fw-medium text-end">View</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($supplierBreakdown as $row)
                                    <tr>
                                        <td class="text-body">{{ $row['supplier_company_name'] ?? $row['supplier_name'] }}</td>
                                        <td class="text-body">{{ $row['currency'] }}</td>
                                        <td class="text-body">{{ number_format((int) ($row['payment_count'] ?? 0)) }}</td>
                                        <td class="text-body">{{ number_format((float) ($row['total_paid'] ?? 0), 2) }}</td>
                                        <td class="text-end">
                                            @if (! empty($row['primary_payment_uuid']))
                                                <a
                                                    href="{{ route('settlements.suppliers.payments.show', $row['primary_payment_uuid']) }}"
                                                    class="btn btn-sm btn-light border"
                                                >
                                                    View
                                                </a>
                                            @else
                                                <span class="text-muted">—</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    </div>
                    <div id="supplierSettlementSupplierBreakdownPagination">
                        @include('partials.system-list-pagination', [
                            'paginator' => $supplierBreakdown,
                            'ariaLabel' => 'Supplier breakdown pages',
                        ])
                    </div>
                @else
                    <div class="text-center text-muted py-4" id="supplierSettlementSupplierBreakdownEmpty">
                        @if ($hasActiveFilters)
                            No recorded payments match the selected filters.
                        @else
                            No supplier payment records have been confirmed yet.
                        @endif
                    </div>
                @endif
            </div>
        </div>
    </div>
@endsection
