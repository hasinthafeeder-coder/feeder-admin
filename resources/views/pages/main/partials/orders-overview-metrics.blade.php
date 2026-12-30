{{--
    Orders Overview, matching the Supplier dashboard component.
    Figures come from AdminDashboardDailyMetricsService as $dailyMetrics.
--}}
@php
    $metrics = [
        ['key' => 'paid_orders_value', 'label' => 'Paid Orders Value', 'icon' => 'ri-wallet-3-line'],
        ['key' => 'paid_orders_count', 'label' => 'Paid Orders (Count)', 'icon' => 'ri-shopping-bag-3-line'],
        ['key' => 'money_received_orders', 'label' => 'Money Received Orders', 'icon' => 'ri-hand-coin-line'],
        ['key' => 'return_orders', 'label' => 'Return Orders', 'icon' => 'ri-truck-line'],
        ['key' => 'company_bonus', 'label' => 'Today Company Bonus', 'icon' => 'ri-award-line'],
        ['key' => 'collected_service_charge', 'label' => 'Collected Service Charge', 'icon' => 'ri-bill-line'],
    ];
@endphp
<div class="card bg-white p-40 rounded-10 border-0 mb-4 position-relative z-1 quick-view-bg orders-overview-card"
    style="padding-top: 29px;">
    <h3 class="text-white fs-26 mb-20">Orders Overview</h3>
    <div class="card bg-white rounded-10 border-0 overflow-hidden"
        style="box-shadow: 0px 0px 10px 3px rgba(195, 195, 195, 0.5);">
        <div class="orders-overview-metrics">
            @foreach ($metrics as $metric)
                <div class="orders-overview-metric d-flex align-items-center justify-content-between border border-border-color-90"
                    @if ($dailyMetrics[$metric['key']]['note']) title="{{ $dailyMetrics[$metric['key']]['note'] }}" @endif>
                    <div class="orders-overview-metric-text">
                        <h3 class="mb-10 fs-14 text-body fw-medium">{{ $metric['label'] }}</h3>
                        <h2 class="fs-26 fw-bold mb-0 lh-1">{{ $dailyMetrics[$metric['key']]['value'] ?? 'Unavailable' }}</h2>
                    </div>
                    <i class="{{ $metric['icon'] }} orders-overview-metric-icon d-flex justify-content-center align-items-center flex-shrink-0 rounded-1"
                        aria-hidden="true"></i>
                </div>
            @endforeach
        </div>
    </div>
</div>
