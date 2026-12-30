@extends('layout_main.app')

@section('title', 'Dashboard Test')

{{--
    UI prototype for owner review. Every figure comes from the fictional dataset in
    public/assets/js/custom/dashboard-test.js. No query, service or API is used here.
--}}
@php
    $actions = [
        [
            'key' => 'bankTransfers',
            'icon' => 'ri-bank-line',
            'title' => 'Bank transfers awaiting review',
            'links' => [['route' => 'orders.payment-reviews.index', 'label' => 'View details']],
        ],
        [
            'key' => 'courierImports',
            'icon' => 'ri-file-upload-line',
            'title' => 'Courier imports awaiting confirmation',
            'unavailable' => 'The current import history lists confirmed imports only, so there is no screen to open yet.',
        ],
        [
            'key' => 'unpaidInvoices',
            'icon' => 'ri-bill-line',
            'title' => 'Unpaid settlement invoices',
            'links' => [
                ['route' => 'settlements.suppliers.batches', 'label' => 'Suppliers'],
                ['route' => 'settlements.resellers.batches', 'label' => 'Resellers'],
            ],
        ],
        [
            'key' => 'noShipment',
            'icon' => 'ri-truck-line',
            'title' => 'Confirmed orders without shipments',
            'links' => [['route' => 'orders.index', 'params' => ['status' => 'CONFIRMED'], 'label' => 'View confirmed orders']],
        ],
        [
            'key' => 'failedBookings',
            'icon' => 'ri-error-warning-line',
            'title' => 'Failed courier bookings',
            'unavailable' => 'Booking failures are saved as order comments today. A list screen does not exist yet.',
        ],
        [
            'key' => 'courierTickets',
            'icon' => 'ri-customer-service-2-line',
            'title' => 'Active courier tickets',
            'links' => [['route' => 'courier-tickets.index', 'label' => 'View details']],
        ],
        [
            'key' => 'approvals',
            'icon' => 'ri-user-follow-line',
            'title' => 'Pending approvals',
            'wide' => true,
            'links' => [
                ['route' => 'resellers.index', 'label' => 'Resellers', 'count' => 'approvalResellers'],
                ['route' => 'suppliers.index', 'label' => 'Suppliers', 'count' => 'approvalSuppliers'],
                ['route' => 'products.approvals.index', 'label' => 'Products', 'count' => 'approvalProducts'],
            ],
        ],
    ];

    $kpis = [
        ['key' => 'created', 'label' => 'Orders Created', 'icon' => 'ri-shopping-bag-3-line', 'help' => 'All orders created in the period, including orders cancelled later.'],
        ['key' => 'delivered', 'label' => 'Successfully Delivered', 'icon' => 'ri-checkbox-circle-line', 'help' => 'Orders marked delivered in the period. The date is when the courier report was processed, not the time at the door.'],
        ['key' => 'returned', 'label' => 'Returned Orders', 'icon' => 'ri-arrow-go-back-line', 'help' => 'Returns from supplier scans and from courier reports.'],
        ['key' => 'successRate', 'label' => 'Delivery Success Rate', 'icon' => 'ri-percent-line', 'help' => 'Delivered ÷ (delivered + returned) in the period.'],
        ['key' => 'value', 'label' => 'Delivered Order Value', 'icon' => 'ri-money-dollar-circle-line', 'help' => 'What customers paid for delivered orders. This is not Feeder revenue: most of it belongs to suppliers, resellers and couriers.', 'note' => 'Customer money, not Feeder revenue'],
        ['key' => 'cash', 'label' => 'Courier Cash Reported', 'icon' => 'ri-hand-coin-line', 'help' => 'Cash that couriers reported collecting. It is not proof of a bank deposit.', 'note' => 'Reported by couriers, not a bank balance'],
        ['key' => 'activeResellers', 'label' => 'Active Resellers', 'icon' => 'ri-team-line', 'help' => 'Resellers with at least one order in the period. This definition needs approval.', 'note' => ''],
    ];

    $jumpLinks = [
        'dbtActions' => 'Action Required',
        'dbtKpis' => 'KPIs',
        'dbtMoney' => 'Money Position',
        'dbtEarnings' => 'Earnings',
        'dbtPipeline' => 'Pipeline',
        'dbtTrends' => 'Trends',
        'dbtCouriers' => 'Couriers',
        'dbtSuppliers' => 'Suppliers',
        'dbtResellers' => 'Resellers',
        'dbtStock' => 'Stock',
        'dbtHealth' => 'Data & Health',
    ];
@endphp

@push('styles')
    <link rel="stylesheet" href="{{ asset('assets/css/dashboard-test.css') }}" />
@endpush

@section('content')
    <div class="main-content-container overflow-hidden" id="dashboardTestPage">
        {{-- A. Header and filters --}}
        <div class="card bg-white p-20 rounded-10 border border-white mb-4">
            <div class="d-flex justify-content-between align-items-start flex-wrap gap-3">
                <div>
                    <div class="d-flex align-items-center flex-wrap gap-2 mb-1">
                        <h2 class="fs-26 fw-medium mb-0">Business Intelligence</h2>
                        <span class="dbt-preview-badge">DEMO / PREVIEW</span>
                    </div>
                    <p class="fs-15 text-body mb-0">Feeder Business Overview</p>
                </div>
                <p class="fs-13 text-body mb-0 dbt-updated">
                    <i class="ri-time-line" aria-hidden="true"></i>
                    Last updated: today, 09:30 (demo)
                </p>
            </div>

            <div class="row g-3 align-items-end mt-1">
                <div class="col-sm-6 col-lg-3">
                    <label for="dbtMarket" class="label fs-14 mb-2">Market</label>
                    <select id="dbtMarket" class="form-select" autocomplete="off">
                        <option value="lk" selected>Sri Lanka (LKR)</option>
                        <option value="my">Malaysia (MYR)</option>
                    </select>
                </div>
                <div class="col-sm-6 col-lg-3">
                    <label for="dbtRange" class="label fs-14 mb-2">Date range</label>
                    <select id="dbtRange" class="form-select" autocomplete="off">
                        <option value="today">Today</option>
                        <option value="7">Last 7 Days</option>
                        <option value="30" selected>Last 30 Days</option>
                        <option value="month">This Month</option>
                        <option value="custom">Custom Range</option>
                    </select>
                </div>
                <div class="col-lg-6" id="dbtCustomRange" hidden>
                    <div class="row g-3">
                        <div class="col-6">
                            <label for="dbtFrom" class="label fs-14 mb-2">From</label>
                            <input type="date" id="dbtFrom" class="form-control" autocomplete="off"
                                aria-describedby="dbtRangeError" />
                        </div>
                        <div class="col-6">
                            <label for="dbtTo" class="label fs-14 mb-2">To</label>
                            <input type="date" id="dbtTo" class="form-control" autocomplete="off"
                                aria-describedby="dbtRangeError" />
                        </div>
                    </div>
                </div>
            </div>
            <p id="dbtRangeError" class="fs-13 text-danger mt-2 mb-0" role="alert" hidden></p>
            <p class="fs-14 text-body mt-3 mb-0" role="status">
                Showing <span class="fw-medium text-secondary" data-dbt="period-dates"></span>,
                compared with the previous period
                <span class="fw-medium text-secondary" data-dbt="previous-dates"></span>.
            </p>
        </div>

        <div class="dbt-notice mb-4">
            <i class="ri-information-line" aria-hidden="true"></i>
            <p class="mb-0">
                <strong>This page is a design preview.</strong> All figures, names and trends are fictional.
                Links open existing live screens, so the numbers there will be different.
            </p>
        </div>

        <noscript>
            <div class="alert alert-warning">JavaScript is needed to show the demo figures.</div>
        </noscript>

        <nav class="dbt-jump mb-4" aria-label="Dashboard sections">
            @foreach ($jumpLinks as $target => $label)
                <a href="#{{ $target }}">{{ $label }}</a>
            @endforeach
        </nav>

        {{-- B. Action required --}}
        <section class="card bg-white p-20 rounded-10 border border-white mb-4 dbt-section" id="dbtActions"
            aria-labelledby="dbtActionsTitle">
            @include('pages.dashboard-test.partials.section-heading', [
                'id' => 'dbtActionsTitle',
                'title' => 'Action Required',
                'summary' => 'What would need a decision first. Severity levels are examples and need approval.',
                'scope' => 'now',
            ])
            <div class="dbt-actions">
                @foreach ($actions as $action)
                    <article @class(['dbt-action', 'dbt-action-wide' => ! empty($action['wide'])]) data-dbt-action="{{ $action['key'] }}">
                        <div class="d-flex justify-content-between align-items-start gap-2">
                            <span class="dbt-icon" aria-hidden="true"><i class="{{ $action['icon'] }}"></i></span>
                            <span class="dbt-badge" data-dbt-severity></span>
                        </div>
                        <div class="dbt-action-count" data-dbt-count></div>
                        <h4 class="fs-15 fw-medium mb-1">{{ $action['title'] }}</h4>
                        <p class="fs-13 text-body mb-0" data-dbt-note></p>
                        <div class="dbt-action-footer">
                            @isset($action['unavailable'])
                                <button type="button" class="dbt-link dbt-link-disabled" aria-disabled="true"
                                    data-bs-toggle="tooltip" title="{{ $action['unavailable'] }}">
                                    View details (preview only)
                                </button>
                            @else
                                @foreach ($action['links'] as $link)
                                    <a href="{{ route($link['route'], $link['params'] ?? []) }}" class="dbt-link">
                                        {{ $link['label'] }}
                                        @isset($link['count'])
                                            <span class="dbt-count" data-dbt="{{ $link['count'] }}"></span>
                                        @endisset
                                        <i class="ri-arrow-right-line" aria-hidden="true"></i>
                                    </a>
                                @endforeach
                            @endisset
                        </div>
                    </article>
                @endforeach
            </div>
        </section>

        {{-- C. Business overview KPIs --}}
        <section class="dbt-section" id="dbtKpis" aria-labelledby="dbtKpisTitle">
            <div class="card bg-white p-20 rounded-10 border border-white mb-4">
                @include('pages.dashboard-test.partials.section-heading', [
                    'id' => 'dbtKpisTitle',
                    'title' => 'Business Overview',
                    'summary' => 'Headline results for the selected market, compared with the previous period of the same length.',
                    'scope' => 'period',
                ])
                <div class="dbt-kpis">
                    @foreach ($kpis as $kpi)
                        <div class="dbt-kpi" data-dbt-kpi="{{ $kpi['key'] }}">
                            <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                                <span class="fs-14 text-body">
                                    {{ $kpi['label'] }}
                                    <button type="button" class="dbt-help" data-bs-toggle="tooltip"
                                        title="{{ $kpi['help'] }}" aria-label="About {{ $kpi['label'] }}">
                                        <i class="ri-information-line" aria-hidden="true"></i>
                                    </button>
                                </span>
                                <i class="{{ $kpi['icon'] }} dbt-kpi-icon" aria-hidden="true"></i>
                            </div>
                            <div class="dbt-kpi-value" data-dbt-value></div>
                            <div class="fs-13" data-dbt-delta></div>
                            @isset($kpi['note'])
                                <div class="fs-13 text-body mt-1" data-dbt-kpi-note>{{ $kpi['note'] }}</div>
                            @endisset
                        </div>
                    @endforeach
                </div>
            </div>
        </section>

        <div class="row">
            {{-- D. Money position --}}
            <div class="col-xxl-7 d-flex flex-column">
                <section class="card bg-white p-20 rounded-10 border border-white mb-4 flex-grow-1 dbt-section" id="dbtMoney"
                    aria-labelledby="dbtMoneyTitle">
                    @include('pages.dashboard-test.partials.section-heading', [
                        'id' => 'dbtMoneyTitle',
                        'title' => 'Money Position',
                        'summary' => 'What Feeder owes and what is owed to Feeder. LKR and MYR are never added together.',
                        'scope' => 'now',
                        'links' => [['route' => 'finance.overview', 'label' => 'Financial Overview']],
                    ])
                    <div class="dbt-notice dbt-notice-strong mb-3">
                        <i class="ri-alert-line" aria-hidden="true"></i>
                        <p class="mb-0">Illustrative figures only — not connected to live financial records.</p>
                    </div>
                    <div class="dbt-currencies" data-dbt="money"></div>
                    <p class="fs-13 text-body mb-0 mt-3">
                        These are amounts to pay or collect. They are not bank balances or available cash.
                    </p>
                </section>
            </div>

            {{-- E. Feeder earnings --}}
            <div class="col-xxl-5 d-flex flex-column">
                <section class="card bg-white p-20 rounded-10 border border-white mb-4 flex-grow-1 dbt-section" id="dbtEarnings"
                    aria-labelledby="dbtEarningsTitle">
                    @include('pages.dashboard-test.partials.section-heading', [
                        'id' => 'dbtEarningsTitle',
                        'title' => 'Feeder Earnings',
                        'summary' => 'What Feeder would keep from delivered orders.',
                        'scope' => 'period',
                    ])
                    <div data-dbt="earnings"></div>
                    <div class="dbt-notice dbt-notice-strong mt-3">
                        <i class="ri-alert-line" aria-hidden="true"></i>
                        <p class="mb-0">
                            The earnings formula needs business-owner approval. These figures are illustrative and are not net profit.
                        </p>
                    </div>
                </section>
            </div>
        </div>

        {{-- F. Order pipeline and ageing --}}
        <section class="card bg-white p-20 rounded-10 border border-white mb-4 dbt-section" id="dbtPipeline"
            aria-labelledby="dbtPipelineTitle">
            @include('pages.dashboard-test.partials.section-heading', [
                'id' => 'dbtPipelineTitle',
                'title' => 'Order Pipeline and Ageing',
                'summary' => 'Where open orders are now, and how long they have been in that status.',
                'scope' => 'now',
                'links' => [['route' => 'orders.index', 'label' => 'All Orders']],
            ])
            <div class="dbt-pipeline" data-dbt="pipeline"></div>
            <div class="row g-4 mt-1">
                <div class="col-lg-6">
                    <h4 class="fs-16 fw-medium mb-3">Age of all open orders</h4>
                    <div data-dbt="ageing"></div>
                    <p class="fs-13 text-body mb-0 mt-3">
                        Age groups are display examples, not approved alert limits.
                    </p>
                </div>
                <div class="col-lg-6">
                    <h4 class="fs-16 fw-medium mb-3">
                        Closed orders
                        <span class="dbt-tag dbt-tag-muted" data-dbt="period-label"></span>
                    </h4>
                    <div class="dbt-closed" data-dbt="closed"></div>
                    <p class="fs-13 text-body mb-0 mt-3">Closed orders are not part of the open order totals.</p>
                </div>
            </div>
        </section>

        {{-- G. Business trends --}}
        <section class="card bg-white p-20 rounded-10 border border-white mb-4 dbt-section" id="dbtTrends"
            aria-labelledby="dbtTrendsTitle">
            <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-20">
                <div class="dbt-heading-text">
                    <div class="d-flex align-items-center flex-wrap gap-2 mb-1">
                        <h3 class="mb-0" id="dbtTrendsTitle">Business Trends</h3>
                        <span class="dbt-tag">Demo</span>
                        <span class="dbt-tag dbt-tag-muted" data-dbt="trend-window"></span>
                    </div>
                    <p class="fs-14 text-body mb-0">
                        Follows the market filter. The time window is set by the view selected here, not by the date range.
                    </p>
                </div>
                <div class="dbt-segment" role="group" aria-label="Trend view">
                    <button type="button" data-dbt-grain="daily" aria-pressed="true">Daily</button>
                    <button type="button" data-dbt-grain="weekly" aria-pressed="false">Weekly</button>
                    <button type="button" data-dbt-grain="monthly" aria-pressed="false">Monthly</button>
                </div>
            </div>
            <div class="row g-4">
                <div class="col-xl-8 dbt-chart-col">
                    <h4 class="fs-16 fw-medium mb-2">Orders</h4>
                    <div id="dbtOrdersChart" class="dbt-chart"></div>
                </div>
                <div class="col-xl-4 dbt-chart-col">
                    <h4 class="fs-16 fw-medium mb-2">Delivered Order Value (<span data-dbt="currency"></span>)</h4>
                    <div id="dbtValueChart" class="dbt-chart"></div>
                </div>
            </div>
        </section>

        {{-- H. Courier performance --}}
        <section class="card bg-white p-20 rounded-10 border border-white mb-4 dbt-section" id="dbtCouriers"
            aria-labelledby="dbtCouriersTitle">
            @include('pages.dashboard-test.partials.section-heading', [
                'id' => 'dbtCouriersTitle',
                'title' => 'Courier Performance',
                'summary' => 'Which courier delivers best. Courier names are fictional.',
                'scope' => 'period',
                'links' => [['route' => 'reports.delivery-services', 'label' => 'View Delivery Services']],
            ])
            <div class="default-table-area mx-minus-1 dbt-table">
                <div class="table-responsive" tabindex="0" role="region" aria-label="Courier performance table">
                    <table class="table align-middle">
                        <thead>
                            <tr>
                                <th scope="col">Courier</th>
                                <th scope="col" class="text-end">Orders Evaluated</th>
                                <th scope="col" class="text-end">Delivered</th>
                                <th scope="col" class="text-end">Returned</th>
                                <th scope="col">Success Rate</th>
                                <th scope="col" class="text-end">Avg. Courier Charge</th>
                                <th scope="col" class="text-end">Active Tickets</th>
                            </tr>
                        </thead>
                        <tbody data-dbt="couriers"></tbody>
                    </table>
                </div>
            </div>
            <p class="fs-13 text-body mb-0 mt-3">
                Orders evaluated = delivered + returned. Couriers with fewer than 30 evaluated orders are marked as a low sample.
                Active tickets show the current position.
            </p>
        </section>

        {{-- I. Supplier performance --}}
        <section class="card bg-white p-20 rounded-10 border border-white mb-4 dbt-section" id="dbtSuppliers"
            aria-labelledby="dbtSuppliersTitle">
            @include('pages.dashboard-test.partials.section-heading', [
                'id' => 'dbtSuppliersTitle',
                'title' => 'Supplier Performance',
                'summary' => 'Which suppliers keep orders waiting. Supplier names are fictional.',
                'scope' => 'period',
                'links' => [['route' => 'suppliers.index', 'label' => 'Suppliers']],
            ])
            <div class="default-table-area mx-minus-1 dbt-table">
                <div class="table-responsive" tabindex="0" role="region" aria-label="Supplier performance table">
                    <table class="table align-middle">
                        <thead>
                            <tr>
                                <th scope="col">Supplier</th>
                                @foreach ([
                                    ['Order Volume', 'Orders created in the period for this supplier.'],
                                    ['Pending Orders', 'Orders in Confirmed, Print, Printed or Packing now. Call centre orders are not included.'],
                                    ['Median Fulfillment', 'Middle value of the time from confirmed to dispatched. Half of the orders were faster and half were slower.'],
                                    ['Out-of-Stock Orders', 'Confirmed orders the supplier has marked out of stock now. They are included in pending orders.'],
                                    ['Damaged Returns', 'Returns marked damaged in the period. This does not mean the supplier caused the damage.'],
                                ] as [$heading, $help])
                                    <th scope="col" class="text-end">
                                        {{ $heading }}
                                        <button type="button" class="dbt-help" data-bs-toggle="tooltip"
                                            title="{{ $help }}" aria-label="About {{ $heading }}">
                                            <i class="ri-information-line" aria-hidden="true"></i>
                                        </button>
                                    </th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody data-dbt="suppliers"></tbody>
                    </table>
                </div>
            </div>
        </section>

        {{-- J. Reseller performance --}}
        <section class="card bg-white p-20 rounded-10 border border-white mb-4 dbt-section" id="dbtResellers"
            aria-labelledby="dbtResellersTitle">
            @include('pages.dashboard-test.partials.section-heading', [
                'id' => 'dbtResellersTitle',
                'title' => 'Reseller Performance',
                'summary' => 'Who is growing, slowing or not selling. Reseller names are fictional.',
                'scope' => 'period',
                'links' => [['route' => 'resellers.index', 'label' => 'Resellers']],
            ])
            <div class="dbt-segment mb-3" role="group" aria-label="Reseller filter">
                <button type="button" data-dbt-resellers="all" aria-pressed="true">All sample resellers</button>
                <button type="button" data-dbt-resellers="attention" aria-pressed="false">Declining or no sales</button>
            </div>
            <div class="default-table-area mx-minus-1 dbt-table">
                <div class="table-responsive" tabindex="0" role="region" aria-label="Reseller performance table">
                    <table class="table align-middle">
                        <thead>
                            <tr>
                                <th scope="col">Reseller / Company</th>
                                <th scope="col" class="text-end">Delivered Value (<span data-dbt="currency"></span>)</th>
                                <th scope="col" class="text-end">Delivered Orders</th>
                                <th scope="col" class="text-end">Change in Value</th>
                                <th scope="col" class="text-end">Return Rate</th>
                                <th scope="col" class="text-end">Outstanding Fines (<span data-dbt="currency"></span>)</th>
                                <th scope="col">Performance</th>
                            </tr>
                        </thead>
                        <tbody data-dbt="resellers"></tbody>
                    </table>
                </div>
            </div>
            <p class="fs-13 text-body mb-0 mt-3">
                Growing means up more than 5% and declining means down more than 5%. These limits are examples and need approval.
                Outstanding fines show the current position.
            </p>
        </section>

        {{-- K. Product and stock risk --}}
        <section class="card bg-white p-20 rounded-10 border border-white mb-4 dbt-section" id="dbtStock"
            aria-labelledby="dbtStockTitle">
            @include('pages.dashboard-test.partials.section-heading', [
                'id' => 'dbtStockTitle',
                'title' => 'Product and Stock Risk',
                'summary' => 'Products that could cost sales. Product names are fictional.',
                'scope' => 'now',
                'links' => [['route' => 'stock.index', 'label' => 'Stock']],
            ])
            <div class="dbt-stock-cards mb-3" data-dbt="stock-cards"></div>
            <div class="default-table-area mx-minus-1 dbt-table">
                <div class="table-responsive" tabindex="0" role="region" aria-label="Product stock table">
                    <table class="table align-middle">
                        <thead>
                            <tr>
                                <th scope="col">Product / Variant</th>
                                <th scope="col">Supplier</th>
                                <th scope="col" class="text-end">Units Sold (30 days)</th>
                                <th scope="col" class="text-end">Available Stock</th>
                                <th scope="col" class="text-end">Orders Waiting</th>
                                <th scope="col">Status</th>
                            </tr>
                        </thead>
                        <tbody data-dbt="stock"></tbody>
                    </table>
                </div>
            </div>
            <p class="fs-13 text-body mb-0 mt-3">
                <strong class="text-secondary">Out of stock</strong> could use the stock calculation Feeder already has.
                <strong class="text-secondary">Low stock example</strong> is only an idea: no low-stock limit has been approved.
            </p>
        </section>

        {{-- L. Data quality and ERP health --}}
        <section class="card bg-white p-20 rounded-10 border border-white mb-4 dbt-section" id="dbtHealth"
            aria-labelledby="dbtHealthTitle">
            @include('pages.dashboard-test.partials.section-heading', [
                'id' => 'dbtHealthTitle',
                'title' => 'Data Quality and ERP Health',
                'summary' => 'Whether the numbers above could be trusted. No monitoring is running behind this section.',
                'scope' => 'now',
            ])
            <div class="row g-4">
                <div class="col-lg-6">
                    <h4 class="fs-16 fw-medium mb-2">Business data quality</h4>
                    <ul class="dbt-health" data-dbt="quality"></ul>
                </div>
                <div class="col-lg-6">
                    <h4 class="fs-16 fw-medium mb-2">System health</h4>
                    <ul class="dbt-health" data-dbt="system"></ul>
                </div>
            </div>
        </section>
    </div>

    <div class="flex-grow-1"></div>
@endsection

@push('scripts')
    <script src="{{ asset('assets/js/custom/dashboard-test.js') }}"></script>
@endpush
