@extends('layout_main.app')

@php
    $filters = $filters ?? [
        'reseller_id' => '',
        'market_id' => '',
        'currency_id' => '',
        'date_from' => '',
        'date_to' => '',
        'outstanding_only' => false,
    ];
    $obligations = $obligations ?? null;
    $totalsByCurrency = $totalsByCurrency ?? [];
    $balanceBuckets = $balanceBuckets ?? [];
    $filterResellers = $filterResellers ?? collect();
    $filterMarkets = $filterMarkets ?? collect();
    $filterCurrencies = $filterCurrencies ?? collect();
    $dateRangeInvalid = (bool) ($dateRangeInvalid ?? false);
    $displayReseller = $displayReseller ?? static fn ($user) => $user?->email ?? '—';
@endphp

@push('styles')
    @include('pages.settlements.suppliers.partials.styles')
@endpush

@section('content')
    <div class="main-content-container overflow-hidden supplier-settlement-ui" id="adminResellerMinusReportPage">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-2 mt-1">
            <div>
                <h3 class="mb-1">Reseller Minus Report</h3>
                <p class="fs-15 text-body mb-0">
                    Read-only view of reseller debt obligations (return fines). Opening or filtering this report never mutates outstanding balances or records payments.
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
                    <a href="{{ route('settlements.resellers') }}" class="text-decoration-none">
                        <span class="text-body fs-14 hover">Reseller Settlement</span>
                    </a>
                </li>
                <li class="breadcrumb-item active" aria-current="page">
                    <span class="text-secondary">Minus Report</span>
                </li>
            </ol>
        </nav>

        <div class="alert alert-light border mb-3" role="note">
            <div class="fw-semibold fs-14 mb-1">Debt visibility (read-only)</div>
            <p class="fs-13 text-body mb-0">
                Totals are grouped by currency and never combined across currencies.
                Outstanding debt remains until an explicit settlement allocation reduces it.
                Carried-forward debt from earlier periods stays in the open balance and is not recorded again as a new fine.
                Allocated is original fine minus the remaining outstanding on that fine. A date filter lists fines incurred in the range and does not repeat earlier fines.
                Outstanding invoice balances, internal invoice offsets, and cash payments are separate and an offset is not a bank payment.
                This page does not generate Plus Reports, payments, or batch offsets.
            </p>
        </div>

        @if ($dateRangeInvalid)
            <div class="alert alert-warning border mb-3" role="alert">
                Date From must be on or before Date To.
            </div>
        @endif

        <div class="card bg-white rounded-10 border border-white mb-4" id="resellerMinusReportFilters">
            <div class="p-20">
                <form method="GET" action="{{ route('settlements.resellers.minus-report') }}" class="row g-3 align-items-end">
                    <div class="col-md-4 col-lg-3">
                        <label for="minusReportResellerFilter" class="label fs-14 mb-2">Reseller</label>
                        <select class="form-select form-control" id="minusReportResellerFilter" name="reseller_id">
                            <option value="">All Resellers</option>
                            @foreach ($filterResellers as $reseller)
                                <option value="{{ $reseller->id }}" @selected((string) $filters['reseller_id'] === (string) $reseller->id)>
                                    {{ $displayReseller($reseller) }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4 col-lg-2">
                        <label for="minusReportMarketFilter" class="label fs-14 mb-2">Market</label>
                        <select class="form-select form-control" id="minusReportMarketFilter" name="market_id">
                            <option value="">All Markets</option>
                            @foreach ($filterMarkets as $market)
                                <option value="{{ $market->id }}" @selected((string) $filters['market_id'] === (string) $market->id)>
                                    {{ $market->name }} ({{ $market->code }})
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4 col-lg-2">
                        <label for="minusReportCurrencyFilter" class="label fs-14 mb-2">Currency</label>
                        <select class="form-select form-control" id="minusReportCurrencyFilter" name="currency_id">
                            <option value="">All Currencies</option>
                            @foreach ($filterCurrencies as $currency)
                                <option value="{{ $currency->id }}" @selected((string) $filters['currency_id'] === (string) $currency->id)>
                                    {{ $currency->iso_code }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4 col-lg-2">
                        <label for="minusReportDateFrom" class="label fs-14 mb-2">Effective From</label>
                        <input type="date" class="form-control" id="minusReportDateFrom" name="date_from" value="{{ $filters['date_from'] }}">
                    </div>
                    <div class="col-md-4 col-lg-2">
                        <label for="minusReportDateTo" class="label fs-14 mb-2">Effective To</label>
                        <input type="date" class="form-control" id="minusReportDateTo" name="date_to" value="{{ $filters['date_to'] }}">
                    </div>
                    <div class="col-md-4 col-lg-3">
                        <div class="form-check mt-4">
                            <input
                                class="form-check-input"
                                type="checkbox"
                                value="1"
                                id="minusReportOutstandingOnly"
                                name="outstanding_only"
                                @checked(!empty($filters['outstanding_only']))
                            >
                            <label class="form-check-label fs-14" for="minusReportOutstandingOnly">
                                Outstanding only
                            </label>
                        </div>
                    </div>
                    <div class="col-auto d-flex flex-wrap gap-2">
                        <button type="submit" class="btn btn-primary">Apply filters</button>
                        <a href="{{ route('settlements.resellers.minus-report') }}" class="btn btn-outline-secondary">Reset</a>
                    </div>
                </form>
            </div>
        </div>

        <div class="row g-3 mb-4" id="resellerMinusReportTotals">
            @forelse ($totalsByCurrency as $total)
                <div class="col-md-4 col-lg-3">
                    <div class="card bg-white rounded-10 border border-white h-100">
                        <div class="p-20">
                            <div class="fs-13 text-body mb-1">{{ $total['currency'] }} totals</div>
                            <div class="fw-semibold fs-16">Outstanding {{ $total['currency'] }} {{ number_format((float) $total['outstanding_total'], 2) }}</div>
                            <div class="fs-13 text-muted mt-1">
                                Original {{ number_format((float) $total['original_total'], 2) }}
                                · Allocated {{ number_format((float) $total['original_total'] - (float) $total['outstanding_total'], 2) }}
                                · {{ number_format((int) $total['obligation_count']) }} obligation(s)
                            </div>
                        </div>
                    </div>
                </div>
            @empty
                <div class="col-12">
                    <div class="alert alert-light border mb-0">No debt obligations match the current filters.</div>
                </div>
            @endforelse
        </div>

        @if (count($balanceBuckets) > 0)
            <div class="card bg-white rounded-10 border border-white mb-4" id="resellerMinusReportBalanceBuckets">
                <div class="p-20 border-bottom">
                    <h4 class="fs-18 mb-1">Open balances by currency</h4>
                    <p class="fs-13 text-body mb-0">
                        Debt awaiting allocation includes carried-forward balances from earlier effective dates, even when the table below is limited to a date range.
                        Original fines are not repeated. Internal invoice offsets are not cash payments.
                    </p>
                </div>
                <div class="p-20">
                    <div class="default-table-area table-contact-list mb-4">
                        <div class="table-responsive">
                    <table class="table align-middle w-100" id="resellerMinusReportBalanceTable">
                        <thead>
                            <tr>
                                <th scope="col" class="fw-medium">Currency</th>
                                <th scope="col" class="fw-medium">Outstanding invoice balance</th>
                                <th scope="col" class="fw-medium">Debt awaiting allocation</th>
                                <th scope="col" class="fw-medium">Internal invoice offsets</th>
                                <th scope="col" class="fw-medium">Cash payments</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($balanceBuckets as $bucket)
                                <tr>
                                    <td>{{ $bucket['currency'] }}</td>
                                    <td>{{ number_format((float) $bucket['outstanding_invoice_balance'], 2) }}</td>
                                    <td>{{ number_format((float) $bucket['debt_awaiting_allocation'], 2) }}</td>
                                    <td>{{ number_format((float) $bucket['internal_invoice_offset_total'], 2) }}</td>
                                    <td>{{ number_format((float) $bucket['cash_payment_total'], 2) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                </div>
                </div>
            </div>
        @endif

        <div class="card bg-white rounded-10 border border-white mb-4">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-0">Debt obligations</h4>
            </div>
            <div class="p-20">
                <div class="default-table-area table-contact-list mb-4">
                    <div class="table-responsive">
                <table class="table align-middle w-100" id="resellerMinusReportTable">
                    <thead>
                        <tr>
                            <th scope="col" class="fw-medium">Obligation</th>
                            <th scope="col" class="fw-medium">Order</th>
                            <th scope="col" class="fw-medium">Reseller</th>
                            <th scope="col" class="fw-medium">Return reason</th>
                            <th scope="col" class="fw-medium">Original</th>
                            <th scope="col" class="fw-medium">Allocated</th>
                            <th scope="col" class="fw-medium">Outstanding</th>
                            <th scope="col" class="fw-medium">Effective date</th>
                            <th scope="col" class="fw-medium">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse (($obligations ?? collect()) as $obligation)
                            @php
                                $reason = $obligation->return_reason;
                                $reasonLabel = is_object($reason) && method_exists($reason, 'label')
                                    ? $reason->label()
                                    : (string) ($reason ?? '—');
                                $hasOutstanding = (float) $obligation->outstanding_amount > 0;
                            @endphp
                            <tr>
                                <td>
                                    <div class="fw-semibold">{{ $obligation->obligation_number }}</div>
                                    <div class="fs-12 text-muted">{{ $obligation->uuid }}</div>
                                </td>
                                <td>{{ $obligation->order?->order_number ?? ('#'.$obligation->order_id) }}</td>
                                <td>{{ $displayReseller($obligation->reseller) }}</td>
                                <td>{{ $reasonLabel }}</td>
                                <td>{{ $obligation->currency_code_snapshot }} {{ number_format((float) $obligation->original_amount, 2) }}</td>
                                <td>{{ $obligation->currency_code_snapshot }} {{ number_format(max(0, (float) $obligation->original_amount - (float) $obligation->outstanding_amount), 2) }}</td>
                                <td>{{ $obligation->currency_code_snapshot }} {{ number_format((float) $obligation->outstanding_amount, 2) }}</td>
                                <td>{{ optional($obligation->effective_date)->toDateString() }}</td>
                                <td>
                                    @if ($hasOutstanding)
                                        <span class="badge bg-warning-subtle text-warning-emphasis">Outstanding</span>
                                    @else
                                        <span class="badge bg-success-subtle text-success-emphasis">No remaining balance</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="text-center text-muted py-4">No obligations found.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            </div>
            </div>
            @if ($obligations && method_exists($obligations, 'links'))
                <div class="p-20 border-top">
                    @include('partials.system-list-pagination', [
                        'paginator' => $obligations,
                        'ariaLabel' => 'Reseller obligation pages',
                    ])
                </div>
            @endif
        </div>
    </div>
@endsection
