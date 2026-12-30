@extends('layout_main.app')

@section('content')
    <div class="main-content-container overflow-hidden" id="deliveryServicesReportPage">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4 mt-1">
            <div>
                <h3 class="mb-1">Delivery Services Report</h3>
                <p class="fs-15 text-body mb-0">
                    Courier delivery outcomes across all resellers
                    @if ($report['available'])
                        in {{ $report['market']['name'] }}, last {{ $report['summary']['period']['days'] }} days.
                    @endif
                    Test orders are excluded.
                </p>
            </div>
        </div>

        @if ($errors->any())
            <div class="alert alert-danger">
                @foreach ($errors->all() as $message)
                    <div>{{ $message }}</div>
                @endforeach
            </div>
        @endif

        @if (! $report['available'])
            <div class="card bg-white rounded-10 border border-white p-20 mb-4">
                <p class="text-body mb-0">No active market is configured.</p>
            </div>
        @else
            @php
                $summary = $report['summary'];
                $diagnostics = $summary['diagnostics'];
            @endphp

            <div class="card bg-white rounded-10 border border-white p-20 mb-4">
                <form method="GET" action="{{ route('reports.delivery-services') }}" class="row g-3 align-items-end">
                    <div class="col-sm-6 col-lg-4">
                        <label for="deliveryReportMarket" class="label fs-14 mb-2">Market</label>
                        <select id="deliveryReportMarket" name="market_id" class="form-select">
                            @foreach ($report['markets'] as $market)
                                <option value="{{ $market['id'] }}" @selected($market['id'] === $report['market']['id'])>
                                    {{ $market['name'] }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-sm-6 col-lg-4">
                        <label for="deliveryReportCourier" class="label fs-14 mb-2">City breakdown for courier</label>
                        <select id="deliveryReportCourier" name="courier_id" class="form-select">
                            <option value="">— None —</option>
                            @foreach ($report['courier_options'] as $courier)
                                <option value="{{ $courier['courier_id'] }}" @selected($courier['courier_id'] === $report['selected_courier_id'])>
                                    {{ $courier['courier_name'] }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-auto">
                        <button type="submit" class="btn btn-primary text-white">Load</button>
                    </div>
                </form>
            </div>

            <div class="card bg-white rounded-10 border border-white mb-4">
                <div class="p-20">
                    <h4 class="fs-16 mb-0">Couriers</h4>
                </div>
                @if (empty($summary['couriers']))
                    <p class="px-20 text-body">No delivered or returned orders in this period.</p>
                @else
                    <div class="table-responsive">
                        <table class="table align-middle mb-0" id="deliveryServicesCourierTable">
                            <thead>
                                <tr>
                                    <th scope="col" class="fw-medium text-nowrap">Courier</th>
                                    @include('pages.reports.partials.delivery-metric-headers')
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($summary['couriers'] as $row)
                                    <tr>
                                        <td class="fw-medium text-nowrap">{{ $row['courier_name'] }}</td>
                                        @include('pages.reports.partials.delivery-metric-cells', ['row' => $row])
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot>
                                <tr>
                                    <td class="fw-semibold">All couriers</td>
                                    @include('pages.reports.partials.delivery-metric-cells', ['row' => $summary['totals'], 'isTotal' => true])
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                @endif
                <div class="p-20">
                    <p class="fs-13 text-body mb-2">
                        Success rate = delivered ÷ (delivered + failed). Returns flagged as after-hours or duplicate are
                        excluded, not counted as failures. Ranking score is the {{ $summary['period']['confidence_percent'] }}%
                        Wilson lower bound; couriers with fewer than {{ $summary['period']['minimum_sample'] }} delivered or
                        failed orders are not ranked.
                    </p>
                    <p class="fs-13 text-body mb-0" id="deliveryServicesDiagnostics">
                        Not included: {{ number_format($diagnostics['undated_outcomes']) }} delivered/returned order(s)
                        without an outcome date (any period); {{ number_format($diagnostics['unattributed_outcomes']) }} order(s)
                        delivered or returned within the last {{ $summary['period']['days'] }} days without a courier shipment.
                    </p>
                </div>
            </div>

            @if ($report['city_breakdown'] !== null)
                <div class="card bg-white rounded-10 border border-white mb-4" id="deliveryServicesCityBreakdown">
                    <div class="p-20">
                        <h4 class="fs-16 mb-1">Cities — {{ $report['city_breakdown']['courier']['courier_name'] }}</h4>
                        <p class="fs-13 text-body mb-0">Cities are this courier's own delivery areas and are not compared across couriers.</p>
                    </div>
                    <div class="table-responsive">
                        <table class="table align-middle mb-0">
                            <thead>
                                <tr>
                                    <th scope="col" class="fw-medium text-nowrap">City</th>
                                    <th scope="col" class="fw-medium text-nowrap">District</th>
                                    @include('pages.reports.partials.delivery-metric-headers')
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($report['city_breakdown']['cities'] as $row)
                                    <tr>
                                        <td class="fw-medium text-nowrap">{{ $row['label'] }}</td>
                                        <td class="text-body text-nowrap">{{ $row['district_name'] !== '' ? $row['district_name'] : '—' }}</td>
                                        @include('pages.reports.partials.delivery-metric-cells', ['row' => $row])
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif

            <div class="card bg-white rounded-10 border border-white mb-4" id="deliveryServicesDistricts">
                <div class="p-20">
                    <h4 class="fs-16 mb-1">Districts</h4>
                    <p class="fs-13 text-body mb-0">Couriers compared within each district. District names are matched ignoring case and spacing only.</p>
                </div>
                @forelse ($report['districts'] as $district)
                    <div class="px-20 pt-2">
                        <h5 class="fs-15 fw-semibold mb-0">
                            {{ $district['label'] }}
                            <span class="fs-13 text-body fw-normal">
                                · {{ number_format($district['totals']['eligible']) }} delivered or failed
                                @if ($district['totals']['success_rate'] !== null)
                                    · {{ number_format($district['totals']['success_rate'], 1) }}% success
                                @endif
                            </span>
                        </h5>
                    </div>
                    <div class="table-responsive mb-3">
                        <table class="table align-middle mb-0">
                            <thead>
                                <tr>
                                    <th scope="col" class="fw-medium text-nowrap">Courier</th>
                                    @include('pages.reports.partials.delivery-metric-headers')
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($district['couriers'] as $row)
                                    <tr>
                                        <td class="fw-medium text-nowrap">{{ $row['courier_name'] }}</td>
                                        @include('pages.reports.partials.delivery-metric-cells', ['row' => $row])
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @empty
                    <p class="px-20 pb-20 text-body mb-0">No delivered or returned orders in this period.</p>
                @endforelse
            </div>
        @endif
    </div>
@endsection
