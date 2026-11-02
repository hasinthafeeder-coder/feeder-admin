@extends('layout_main.app')

@php
    $filters = $filters ?? [
        'reseller_id' => '',
        'market_id' => '',
        'currency_id' => '',
        'date_from' => '',
        'date_to' => '',
    ];
    $earnings = $earnings ?? null;
    $exclusions = $exclusions ?? [];
    $calculatedButNotRecorded = $calculatedButNotRecorded ?? [];
    $offsetSummaries = $offsetSummaries ?? [];
    $totalsByCurrency = $totalsByCurrency ?? [];
    $balanceBuckets = $balanceBuckets ?? [];
    $offsetPeriod = $offsetPeriod ?? [
        'date_filtered' => false,
        'label' => 'Earnings versus all outstanding debt',
        'explanation' => '',
    ];
    $filterResellers = $filterResellers ?? collect();
    $filterMarkets = $filterMarkets ?? collect();
    $filterCurrencies = $filterCurrencies ?? collect();
    $dateRangeInvalid = (bool) ($dateRangeInvalid ?? false);
    $resellerLabels = $resellerLabels ?? [];
    $displayReseller = $displayReseller ?? static fn ($user) => $user?->email ?? '—';
@endphp

@push('styles')
    @include('pages.settlements.suppliers.partials.styles')
@endpush

@section('content')
    <div class="main-content-container overflow-hidden supplier-settlement-ui" id="adminResellerPlusReportPage">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-2 mt-1">
            <div>
                <h3 class="mb-1">Reseller Plus Report</h3>
                <p class="fs-15 text-body mb-0">
                    Read-only view of delivered-order reseller earnings and hypothetical debt offset.
                    Opening or filtering this report never creates earning obligations, mutates outstanding debt, or records payments.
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
                    <span class="text-secondary">Plus Report</span>
                </li>
            </ol>
        </nav>

        @if ($dateRangeInvalid)
            <div class="alert alert-warning border mb-3" role="alert">
                Date From must be on or before Date To.
            </div>
        @endif

        <div class="card bg-white rounded-10 border border-white mb-4" id="resellerPlusReportFilters">
            <div class="p-20">
                <form method="GET" action="{{ route('settlements.resellers.plus-report') }}" class="row g-3 align-items-end">
                    <div class="col-md-4 col-lg-3">
                        <label for="plusReportResellerFilter" class="label fs-14 mb-2">Reseller</label>
                        <select class="form-select form-control" id="plusReportResellerFilter" name="reseller_id">
                            <option value="">All Resellers</option>
                            @foreach ($filterResellers as $reseller)
                                <option value="{{ $reseller->id }}" @selected((string) $filters['reseller_id'] === (string) $reseller->id)>
                                    {{ $displayReseller($reseller) }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4 col-lg-2">
                        <label for="plusReportMarketFilter" class="label fs-14 mb-2">Market</label>
                        <select class="form-select form-control" id="plusReportMarketFilter" name="market_id">
                            <option value="">All Markets</option>
                            @foreach ($filterMarkets as $market)
                                <option value="{{ $market->id }}" @selected((string) $filters['market_id'] === (string) $market->id)>
                                    {{ $market->name }} ({{ $market->code }})
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4 col-lg-2">
                        <label for="plusReportCurrencyFilter" class="label fs-14 mb-2">Currency</label>
                        <select class="form-select form-control" id="plusReportCurrencyFilter" name="currency_id">
                            <option value="">All Currencies</option>
                            @foreach ($filterCurrencies as $currency)
                                <option value="{{ $currency->id }}" @selected((string) $filters['currency_id'] === (string) $currency->id)>
                                    {{ $currency->iso_code }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4 col-lg-2">
                        <label for="plusReportDateFrom" class="label fs-14 mb-2">Business From</label>
                        <input type="date" class="form-control" id="plusReportDateFrom" name="date_from" value="{{ $filters['date_from'] }}">
                    </div>
                    <div class="col-md-4 col-lg-2">
                        <label for="plusReportDateTo" class="label fs-14 mb-2">Business To</label>
                        <input type="date" class="form-control" id="plusReportDateTo" name="date_to" value="{{ $filters['date_to'] }}">
                    </div>
                    <div class="col-auto d-flex flex-wrap gap-2">
                        <button type="submit" class="btn btn-primary">Apply filters</button>
                        <a href="{{ route('settlements.resellers.plus-report') }}" class="btn btn-outline-secondary">Reset</a>
                    </div>
                </form>
            </div>
        </div>

        <div class="row g-3 mb-4" id="resellerPlusReportTotals">
            @forelse ($totalsByCurrency as $total)
                <div class="col-md-4 col-lg-3">
                    <div class="card bg-white rounded-10 border border-white h-100">
                        <div class="p-20">
                            <div class="fs-13 text-body mb-1">{{ $total['currency'] }} totals (persisted only)</div>
                            <div class="fw-semibold fs-16">Gross {{ $total['currency'] }} {{ number_format((float) $total['gross_earnings_total'], 2) }}</div>
                            <div class="fs-13 text-muted mt-1">
                                New payable {{ number_format((float) $total['payable_earnings_total'], 2) }}
                                · On an invoice {{ number_format((float) ($total['settled_earnings_excluded_total'] ?? 0), 2) }}
                                · Debt awaiting allocation {{ number_format((float) $total['outstanding_debt_total'], 2) }}
                                · Remaining debt {{ number_format((float) $total['remaining_debt_total'], 2) }}
                            </div>
                            <div class="fs-12 text-muted mt-1">{{ number_format((int) $total['earning_count']) }} earning obligation(s)</div>
                        </div>
                    </div>
                </div>
            @empty
                <div class="col-12">
                    <div class="alert alert-light border mb-0">No persisted earning obligations match the current filters.</div>
                </div>
            @endforelse
        </div>

        @if (count($offsetSummaries) > 0)
            <div class="card bg-white rounded-10 border border-white mb-4">
                <div class="p-20 border-bottom">
                    <h4 class="fs-18 mb-1">Debt offset by reseller / currency (hypothetical)</h4>
                    <p class="fs-13 text-body mb-0">
                        <span class="fw-semibold">{{ $offsetPeriod['label'] }}.</span>
                        {{ $offsetPeriod['explanation'] }}
                    </p>
                </div>
                <div class="p-20">
                    <div class="default-table-area table-contact-list mb-4">
                        <div class="table-responsive">
                    <table class="table align-middle w-100" id="resellerPlusReportOffsetTable">
                        <thead>
                            <tr>
                                <th scope="col" class="fw-medium">Reseller</th>
                                <th scope="col" class="fw-medium">Currency</th>
                                <th scope="col" class="fw-medium">Eligible new earnings</th>
                                <th scope="col" class="fw-medium">On an invoice (excluded)</th>
                                <th scope="col" class="fw-medium">Outstanding debt (all open)</th>
                                <th scope="col" class="fw-medium">Payable after offset</th>
                                <th scope="col" class="fw-medium">Remaining debt</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($offsetSummaries as $summary)
                                <tr>
                                    <td>{{ $resellerLabels[$summary['reseller_id']] ?? ('User #'.$summary['reseller_id']) }}</td>
                                    <td>{{ $summary['currency'] }}</td>
                                    <td>{{ number_format((float) $summary['eligible_earnings'], 2) }}</td>
                                    <td>{{ number_format((float) ($summary['settled_earnings_excluded'] ?? 0), 2) }}</td>
                                    <td>{{ number_format((float) $summary['outstanding_debt'], 2) }}</td>
                                    <td>{{ number_format((float) $summary['payable_earnings'], 2) }}</td>
                                    <td>{{ number_format((float) $summary['remaining_debt'], 2) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                </div>
                </div>
            </div>
        @endif

        @if (count($balanceBuckets) > 0)
            <div class="card bg-white rounded-10 border border-white mb-4" id="resellerPlusReportBalanceBuckets">
                <div class="p-20 border-bottom">
                    <h4 class="fs-18 mb-1">Current balances (not new earnings)</h4>
                    <p class="fs-13 text-body mb-0">
                        These figures are current persisted balances. An internal invoice offset is not a bank payment.
                        Debt awaiting allocation is the open fine balance, including amounts carried from earlier periods, and is not a second copy of the original fine.
                    </p>
                </div>
                <div class="p-20">
                    <div class="default-table-area table-contact-list mb-4">
                        <div class="table-responsive">
                    <table class="table align-middle w-100">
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
                <h4 class="fs-18 mb-0">Persisted earning obligations</h4>
            </div>
            <div class="p-20">
                <div class="default-table-area table-contact-list mb-4">
                    <div class="table-responsive">
                <table class="table align-middle w-100" id="resellerPlusReportTable">
                    <thead>
                        <tr>
                            <th scope="col" class="fw-medium">Order</th>
                            <th scope="col" class="fw-medium">Reseller</th>
                            <th scope="col" class="fw-medium">Business date</th>
                            <th scope="col" class="fw-medium">COD</th>
                            <th scope="col" class="fw-medium">Supplier cost</th>
                            <th scope="col" class="fw-medium">Service charge</th>
                            <th scope="col" class="fw-medium">Fixed courier</th>
                            <th scope="col" class="fw-medium">Company commission</th>
                            <th scope="col" class="fw-medium">Gross profit</th>
                            <th scope="col" class="fw-medium">Obligation</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse (($earnings ?? collect()) as $row)
                            <tr>
                                <td>{{ $row['order_number'] }}</td>
                                <td>{{ $resellerLabels[$row['reseller_id']] ?? ('User #'.$row['reseller_id']) }}</td>
                                <td>{{ $row['business_date'] }}</td>
                                <td>{{ $row['currency_code'] }} {{ number_format((float) $row['cod_amount'], 2) }}</td>
                                <td>
                                    @if ($row['supplier_cost'] === null || $row['supplier_cost'] === '')
                                        <span class="text-muted" title="Not captured on this obligation">—</span>
                                    @else
                                        {{ number_format((float) $row['supplier_cost'], 2) }}
                                    @endif
                                </td>
                                <td>{{ number_format((float) $row['service_charge'], 2) }}</td>
                                <td>{{ number_format((float) $row['courier_charge'], 2) }}</td>
                                <td>{{ number_format((float) $row['company_commission'], 2) }}</td>
                                <td class="fw-semibold">{{ $row['currency_code'] }} {{ number_format((float) $row['gross_reseller_profit'], 2) }}</td>
                                <td>
                                    <span class="badge bg-success-subtle text-success-emphasis">{{ $row['obligation_number'] }}</span>
                                    @if (! empty($row['settled_on_invoice']))
                                        <div class="fs-12 text-muted mt-1">{{ $row['settlement_label'] ?? 'On a settlement invoice. Excluded from new payable earnings.' }}</div>
                                    @endif
                                    @if (empty($row['evidence_valid']))
                                        <div class="fs-12 text-warning mt-1">Remittance evidence no longer validates</div>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="10" class="text-center text-muted py-4">No persisted earning obligations found.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            </div>
            </div>
            @if ($earnings && method_exists($earnings, 'links'))
                <div class="p-20 border-top">
                    @include('partials.system-list-pagination', [
                        'paginator' => $earnings,
                        'ariaLabel' => 'Reseller earning pages',
                    ])
                </div>
            @endif
        </div>

        <div class="card bg-white rounded-10 border border-white mb-4">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-1">Calculated but not recorded</h4>
                <p class="fs-13 text-body mb-0">
                    Remittance-confirmed and calculable, but no earning obligation was persisted.
                    These amounts are excluded from payable totals and debt-offset projections.
                </p>
            </div>
            <div class="p-20">
                <div class="default-table-area table-contact-list mb-4">
                    <div class="table-responsive">
                <table class="table align-middle w-100" id="resellerPlusReportCalculatedNotRecordedTable">
                    <thead>
                        <tr>
                            <th scope="col" class="fw-medium">Order</th>
                            <th scope="col" class="fw-medium">Reseller</th>
                            <th scope="col" class="fw-medium">Business date</th>
                            <th scope="col" class="fw-medium">Calculated gross</th>
                            <th scope="col" class="fw-medium">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($calculatedButNotRecorded as $row)
                            <tr>
                                <td>{{ $row['order_number'] }}</td>
                                <td>{{ $resellerLabels[$row['reseller_id']] ?? ('User #'.$row['reseller_id']) }}</td>
                                <td>{{ $row['business_date'] }}</td>
                                <td>{{ $row['currency_code'] }} {{ number_format((float) $row['gross_reseller_profit'], 2) }}</td>
                                <td>
                                    <span class="badge bg-warning-subtle text-warning-emphasis">Not recorded</span>
                                    <div class="fs-12 text-muted mt-1">{{ $row['explanation'] }}</div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="text-center text-muted py-4">No calculated-but-not-recorded orders for the current filters.</td>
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
                <h4 class="fs-18 mb-1">Excluded orders</h4>
                <p class="fs-13 text-body mb-0">
                    Remittance-confirmed delivered orders that were evaluated and excluded for a specific reason
                    (distinct from never having an earning record).
                </p>
            </div>
            <div class="p-20">
                <div class="default-table-area table-contact-list mb-4">
                    <div class="table-responsive">
                <table class="table align-middle w-100" id="resellerPlusReportExclusionsTable">
                    <thead>
                        <tr>
                            <th scope="col" class="fw-medium">Order</th>
                            <th scope="col" class="fw-medium">Code</th>
                            <th scope="col" class="fw-medium">Business date</th>
                            <th scope="col" class="fw-medium">Reason</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($exclusions as $exclusion)
                            <tr>
                                <td>{{ $exclusion['order_number'] }}</td>
                                <td><code>{{ $exclusion['exclusion_code'] }}</code></td>
                                <td>{{ $exclusion['business_date'] ?? '—' }}</td>
                                <td>{{ $exclusion['exclusion_reason'] }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="text-center text-muted py-4">No excluded orders for the current filters.</td>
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
