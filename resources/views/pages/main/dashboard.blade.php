@extends('layout_main.app')

@section('content')
    <div class="main-content-container overflow-hidden">
        <div class="row">
            @php
                $totalSalesChart = $totalSalesChart ?? [
                    'period' => 'all_time',
                    'period_label' => 'All Time',
                    'labels' => [],
                    'completed_orders' => [],
                    'incomplete_orders' => [],
                    'completed_sales' => [],
                    'incomplete_sales' => [],
                    'currency_code' => null,
                    'mixed_currencies' => false,
                    'sales_available' => true,
                    'has_data' => false,
                ];
                $totalSalesPeriods = $totalSalesPeriods ?? [
                    'today' => 'Today',
                    'this_week' => 'This Week',
                    'this_month' => 'This Month',
                    'all_time' => 'All Time',
                ];
            @endphp
            <div class="col-12">
                @include('pages.main.partials.orders-overview-metrics')
            </div>

            <div class="col-lg-6 d-flex flex-column">
                <div class="card bg-white p-20 rounded-10 border border-white mb-4 flex-grow-1"
                    id="adminTotalSalesCard"
                    data-total-sales-url="{{ route('dashboard.total-sales') }}">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
                        <h3>Total Sales</h3>

                        <div class="dropdown select-dropdown without-border">
                            <button class="dropdown-toggle bg-transparent text-secondary fs-15" data-bs-toggle="dropdown"
                                aria-expanded="false" id="totalSalesPeriodToggle">
                                {{ $totalSalesChart['period_label'] ?? 'All Time' }}
                            </button>

                            <ul class="dropdown-menu dropdown-menu-end bg-white border-0 box-shadow rounded-10"
                                data-simplebar>
                                @foreach ($totalSalesPeriods as $periodValue => $periodLabel)
                                    <li>
                                        <button type="button"
                                            class="dropdown-item text-secondary total-sales-period-option"
                                            data-period="{{ $periodValue }}">
                                            {{ $periodLabel }}
                                        </button>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    </div>

                    <div id="totalSalesChartStatus" class="fs-13 text-secondary mt-2" hidden></div>
                    <button id="totalSalesChartRetry" type="button" class="btn btn-sm btn-outline-secondary mt-2" hidden>
                        Retry
                    </button>
                    <div id="total_sales_chart"
                        data-live-total-sales="1"
                        style="margin-bottom: -16px; margin-top: -1.5px"></div>
                    <script type="application/json" id="adminTotalSalesChartData">@json($totalSalesChart)</script>
                </div>
            </div>

            <div class="col-lg-6 d-flex flex-column">
                <div class="card bg-white p-20 rounded-10 border border-white mb-4 flex-grow-1" id="adminProfitCard"
                    data-profit-url="{{ route('dashboard.profit') }}">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-20">
                        <h3>Profit</h3>

                        @if ($profitChart !== null)
                            <div class="dropdown select-dropdown without-border">
                                <button class="dropdown-toggle bg-transparent text-secondary fs-15"
                                    data-bs-toggle="dropdown" aria-expanded="false" id="profitPeriodToggle">
                                    {{ $profitChart['period_label'] }}
                                </button>

                                <ul class="dropdown-menu dropdown-menu-end bg-white border-0 box-shadow rounded-10"
                                    data-simplebar>
                                    @foreach ($profitPeriods as $periodValue => $periodLabel)
                                        <li>
                                            <button type="button"
                                                class="dropdown-item text-secondary profit-period-option"
                                                data-period="{{ $periodValue }}">
                                                {{ $periodLabel }}
                                            </button>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                    </div>

                    @if ($profitChart !== null)
                        <h2 class="lh-1 fs-26 fw-medium" id="profitTotal">
                            {{ implode(' | ', array_column($profitChart['series'], 'total_label')) ?: '0.00' }}
                        </h2>
                        <span class="fs-13 text-body d-block">
                            Income after courier charges, less reseller, supplier and introducer payments made
                        </span>

                        <div id="profitChartStatus" class="fs-13 text-secondary mt-2" role="status" hidden></div>
                        <button id="profitChartRetry" type="button"
                            class="btn btn-sm btn-outline-secondary mt-2" hidden>
                            Retry
                        </button>
                        <div id="profit_chart" data-live-profit="1" style="margin-bottom: -17px"></div>
                        <script type="application/json" id="adminProfitChartData">@json($profitChart)</script>
                    @else
                        <p class="fs-14 text-body mb-0">
                            You need the View Financial Overview permission to see company profit.
                        </p>
                    @endif
                </div>
            </div>

            <div class="col-md-6 d-flex flex-column">
                <div class="p-20 border rounded-10 mb-4 theme-basic flex-grow-1">
                    <h3 class="text-white mb-12">Orders Overview</h3>
                    <div class="d-flex flex-wrap gap-2 justify-content-between mb-14">
                        <div>
                            <span class="fs-14 text-white mb-1 d-block">Pending</span>
                            <h2 class="fs-20 fw-medium lh-1 text-white mb-0">
                                {{ number_format($ordersOverview['pending']) }}
                            </h2>
                        </div>
                        <div>
                            <span class="fs-14 text-white mb-1 d-block">Confirmed</span>
                            <h2 class="fs-20 fw-medium lh-1 text-white mb-0">
                                {{ number_format($ordersOverview['confirmed']) }}
                            </h2>
                        </div>
                        <div>
                            <span class="fs-14 text-white mb-1 d-block">Dispatched</span>
                            <h2 class="fs-20 fw-medium lh-1 text-white mb-0">
                                {{ number_format($ordersOverview['dispatched']) }}
                            </h2>
                        </div>
                    </div>
                    <div class="progress rounded-0 mb-6 sales-overview-progress" role="progressbar"
                        aria-label="Orders this month compared with last month"
                        aria-valuenow="{{ $ordersOverview['progress'] }}" aria-valuemin="0" aria-valuemax="100">
                        <div class="progress-bar rounded-0 bg-white sales-overview-progress-bar"
                            style="width: {{ $ordersOverview['progress'] }}%">
                        </div>
                    </div>
                    <span class="fs-14 text-white d-block" style="margin-bottom: -6px">{{ $ordersOverview['growth_text'] }}</span>
                </div>
            </div>

            <div class="col-md-6 d-flex flex-column">
                <div class="card bg-white p-20 rounded-10 border border-white mb-4 flex-grow-1">
                    <div class="d-flex">
                        <div class="flex-grow-1">
                            <h3 class="mb-10">Today Total Sale</h3>
                            <h2 class="fs-26 fw-medium mb-0 lh-1">{{ $dailyMetrics['today_sales']['value'] ?? 'Unavailable' }}</h2>
                        </div>
                        <div class="flex-shrink-0 ms-3">
                            <div class="text-white text-center rounded-circle d-block theme-basic theme-basic-icon">
                                <i class="material-symbols-outlined fs-40">point_of_sale</i>
                            </div>
                        </div>
                    </div>
                    <div class="d-flex justify-content-between align-items-center" style="margin-top: 21px">
                        <p class="mb-0 fs-14">
                            @if ($dailyMetrics['today_orders']['value'] === null)
                                {{ $dailyMetrics['today_orders']['note'] }}
                            @else
                                {{ $dailyMetrics['today_orders']['value'] }} {{ $dailyMetrics['today_orders']['value'] === '1' ? 'order' : 'orders' }} created today
                            @endif
                        </p>
                    </div>
                </div>
            </div>
        </div>
        <div class="row">
            <div class="col-12">
                <div class="row">
                    {{-- Best Seller Card --}}
                    <div class="col-md-6">
                        <div class="card p-20 bg-light-40 rounded-10 border-light-40 mb-4 best-seller-card dashboard-seller-card">
                            <div class="d-flex align-items-start justify-content-between gap-3 mb-18">
                                <div style="min-width: 0">
                                    <h3 class="mb-12">Best Seller Of The Month</h3>
                                    @if ($bestSeller !== null)
                                        <h2 class="mt-3 best-seller-name text-truncate" title="{{ $bestSeller['name'] }}">{{ $bestSeller['name'] }}</h2>
                                        @if ($bestSeller['company_name'] !== null)
                                            <span class="fs-14 text-body d-block text-truncate mb-1" title="{{ $bestSeller['company_name'] }}">{{ $bestSeller['company_name'] }}</span>
                                        @endif
                                        <span class="best-seller-role">Top Performer</span>
                                    @else
                                        <p class="fs-14 text-body mt-3 mb-0">No completed sales in the last 30 days.</p>
                                    @endif
                                </div>
                                @if ($bestSeller !== null)
                                    <div class="pe-3 pt-3">
                                        <div class="best-seller-avatar-wrap">
                                            <img src="{{ $bestSeller['photo_uuid'] !== null ? route('files.thumbnail', ['uuid' => $bestSeller['photo_uuid'], 'size' => 'md']) : asset('assets/images/profile.jpg') }}"
                                                class="best-seller-avatar" alt="Best seller {{ $bestSeller['name'] }}"
                                                onerror="this.onerror=null;this.src='{{ asset('assets/images/profile.jpg') }}'" />
                                        </div>
                                    </div>
                                @endif
                            </div>

                            @if ($bestSeller !== null)
                                <h2 class="lh-1 fs-26 fw-medium mt-3 mb-10">
                                    {{ $bestSeller['sales_label'] }} <span class="fs-16 text-body">Sales</span>
                                </h2>

                                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                                    <span class="fs-14 text-body">{{ number_format($bestSeller['completed_orders']) }} successful {{ $bestSeller['completed_orders'] === 1 ? 'order' : 'orders' }} in the last 30 days</span>
                                    @can('resellers.view')
                                        <a href="{{ route('resellers.show', $bestSeller['uuid']) }}"
                                            class="fw-medium fs-16 text-secondary hover-text d-inline-block">
                                            Details View
                                        </a>
                                    @endcan
                                </div>
                            @endif
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="card p-20 bg-white rounded-10 border border-white mb-4 position-relative z-1 dashboard-seller-card">
                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-20">
                                <h3>Pending Sellers</h3>

                                @if ($pendingSellers['new_this_week'] > 0)
                                    <span
                                        class="d-flex align-content-center gap-1 bg-success bg-opacity-10 border border-success"
                                        style="padding: 3px 5px">
                                        <i class="material-symbols-outlined fs-14 text-success">trending_up</i>
                                        <span class="lh-1 fs-14 text-success">{{ number_format($pendingSellers['new_this_week']) }} new this week</span>
                                    </span>
                                @endif
                            </div>
                            <h2 class="lh-1 fs-26 fw-medium">{{ number_format($pendingSellers['total']) }}</h2>
                            <div style="margin-top: 55px">
                                @if ($pendingSellers['sellers'] !== [])
                                    <ul class="p-0 mb-0 list-unstyled d-flex last-child-none global-right-list">
                                        @foreach ($pendingSellers['sellers'] as $seller)
                                            <li style="margin-right: -20px">
                                                <img src="{{ $seller['photo_uuid'] !== null ? route('files.thumbnail', ['uuid' => $seller['photo_uuid'], 'size' => 'md']) : asset('assets/images/profile.jpg') }}"
                                                    class="border border-3 border-white rounded-circle"
                                                    style="width: 52px; height: 52px" alt="{{ $seller['name'] }}"
                                                    title="{{ implode(' - ', array_filter([$seller['name'], $seller['company_name']])) }}"
                                                    onerror="this.onerror=null;this.src='{{ asset('assets/images/profile.jpg') }}'" />
                                            </li>
                                        @endforeach
                                        @if ($pendingSellers['total'] > count($pendingSellers['sellers']))
                                            <li class="border border-3 border-white rounded-circle bg-primary text-center"
                                                style="margin-right: -20px;width: 52px;height: 52px;line-height: 49px; ">
                                                <span class="text-white fs-16 fw-medium">+{{ $pendingSellers['total'] - count($pendingSellers['sellers']) }}</span>
                                            </li>
                                        @endif
                                    </ul>
                                @else
                                    <p class="fs-14 text-body mb-0" style="min-height: 52px">No sellers are waiting for approval.</p>
                                @endif
                                @can('resellers.view')
                                    <a href="{{ route('resellers.index') }}"><span class="fs-16 text-body d-block mb-10">Review
                                            Requests</span></a>
                                @endcan
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="row">
            <div class="col-xxl-12 col-xxxl-12 col-lg-12">
                <div class="card bg-white p-20 rounded-10 border border-white mb-4"
                    data-dashboard-table="{{ route('dashboard.top-products') }}">
                    <div class="d-flex justify-content-between align-items-center flex-wrap flex-md-nowrap gap-3 mb-20">
                        <h3 class="text-nowrap">Top Selling Products</h3>

                        <form data-table-filter class="d-flex flex-column flex-md-row align-items-stretch align-items-md-center gap-2 justify-content-start justify-content-md-end top-products-filter-controls"
                            style="width: 100%; flex: 1 1 auto;">
                            <style>
                                @media (max-width: 767px) {
                                    input[type="date"].form-control {
                                        width: 100% !important;
                                    }
                                }

                                @media (min-width: 768px) {
                                    input[type="date"].form-control {
                                        width: 160px;
                                    }
                                }
                            </style>
                            <input type="date" name="date_from" class="form-control form-control-sm"
                                aria-label="Top selling products start date" style="min-width: 140px;" />
                            <input type="date" name="date_to" class="form-control form-control-sm"
                                aria-label="Top selling products end date" style="min-width: 140px;" />
                            <button type="submit" class="btn btn-primary text-white btn-sm top-products-filter-btn"
                                style="min-width: 88px;">Filter</button>
                            <button type="reset" class="btn btn-outline-secondary btn-sm top-products-reset-btn"
                                style="min-width: 88px;">Reset</button>
                        </form>
                    </div>

                    @include('pages.main.partials.table-status')
                    <div class="default-table-area without-header table-top-selling-products" data-table-results>
                        @include('pages.main.partials.top-products', ['products' => $topProducts])
                    </div>
                </div>
            </div>
        </div>
        <div class="row">
            @foreach (['top' => 'Top Sellers', 'bottom' => 'Bottom Sellers'] as $ranking => $title)
                <div class="col-lg-6">
                    <div class="card bg-white p-20 rounded-10 border border-white mb-4"
                        data-dashboard-table="{{ route('dashboard.seller-ranking', ['ranking' => $ranking]) }}">
                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-20">
                            <h3>{{ $title }}</h3>

                            @include('pages.main.partials.period-dropdown')
                        </div>

                        @include('pages.main.partials.table-status')
                        <div class="default-table-area without-header table-top-sellers" data-table-results>
                            @include('pages.main.partials.seller-ranking', ['sellers' => $sellerRankings[$ranking]])
                        </div>
                    </div>
                </div>
            @endforeach

            <div class="col-lg-12">
                <div class="card bg-white p-20 rounded-10 border border-white mb-4"
                    data-dashboard-table="{{ route('dashboard.supplier-details') }}">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-20">
                        <h3>Supplier Details</h3>

                        @include('pages.main.partials.period-dropdown')
                    </div>

                    @include('pages.main.partials.table-status')
                    <div class="default-table-area mx-minus-1 table-top-sellers" data-table-results>
                        @include('pages.main.partials.supplier-details', ['suppliers' => $supplierDetails])
                    </div>
                </div>
            </div>
        </div>
    </div>

        <div class="flex-grow-1"></div>
@endsection

@push('scripts')
    <script src="{{ asset('assets/js/custom/admin-dashboard-total-sales.js') }}"></script>
    <script src="{{ asset('assets/js/custom/admin-dashboard-profit.js') }}"></script>
    <script src="{{ asset('assets/js/custom/admin-dashboard-tables.js') }}"></script>
@endpush
