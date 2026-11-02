@extends('layout_main.app')

@php
    $batches = $batches ?? null;
    $markets = $markets ?? collect();
    $canGenerate = (bool) ($canGenerate ?? false);
    $preview = $preview ?? null;
    $period = $period ?? [
        'market_uuid' => '',
        'period_year' => now()->year,
        'period_month' => now()->month,
    ];
    $batchFilters = $batchFilters ?? [
        'market_uuid' => '',
        'period_year' => '',
        'period_month' => '',
        'status' => '',
    ];
    $batchFiltersActive = (bool) ($batchFiltersActive ?? false);
    $batchListRoute = request()->routeIs('settlements.introducer-bonus.batches.preview')
        ? 'settlements.introducer-bonus.batches.preview'
        : 'settlements.introducer-bonus.batches';
    $resellerSearch = $resellerSearch ?? '';
    $resellerOverview = $resellerOverview ?? ['rows' => null, 'totals_by_currency' => []];
    $resellerRows = $resellerOverview['rows'] ?? null;
    $resellerTotals = $resellerOverview['totals_by_currency'] ?? [];
@endphp

@push('styles')
    @include('pages.settlements.suppliers.partials.styles')
@endpush

@section('content')
    <div class="main-content-container overflow-hidden supplier-settlement-ui" id="introducerBonusBatchesPage">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-2 mt-1">
            <div>
                <h3 class="mb-1">Bonus Settlements</h3>
                <p class="fs-15 text-body mb-0">
                    Reseller-wise introducer bonus settlements and monthly batch history. Generation does not mark a batch as paid.
                </p>
            </div>
            @if ($canGenerate)
                <a href="{{ route('settlements.introducer-bonus.monthly-generation') }}" class="btn btn-outline-primary">Bonus Generation</a>
            @endif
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
                    <span class="text-body fs-14">Introducer Bonus</span>
                </li>
                <li class="breadcrumb-item active" aria-current="page">
                    <span class="text-secondary">Bonus Settlements</span>
                </li>
            </ol>
        </nav>

        @if (session('error'))
            <div class="alert alert-danger border mb-3" role="alert">{{ session('error') }}</div>
        @endif
        @if (session('success'))
            <div class="alert alert-success border mb-3" role="alert">{{ session('success') }}</div>
        @endif
        @if ($errors->any())
            <div class="alert alert-danger border mb-3" role="alert">
                <ul class="mb-0">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="card bg-white rounded-10 border border-white mb-4" id="introducerBonusResellerSettlements">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-1">Reseller settlements</h4>
                <p class="fs-13 text-body mb-0">
                    Generated, paid, and outstanding amounts come from persisted bonus lines and batch payments.
                    Each currency is listed on its own. A generated batch stays unpaid until Admin records the full payment.
                </p>
            </div>
            <div class="p-20 border-bottom">
                <div class="d-flex flex-wrap gap-3 mb-3" id="introducerBonusResellerCurrencyTotals">
                    @forelse ($resellerTotals as $total)
                        <div class="border rounded-10 p-3">
                            <div class="detail-label">{{ $total['currency'] }}</div>
                            <div class="fs-14">Generated {{ $total['generated'] }}</div>
                            <div class="fs-14">Paid {{ $total['paid'] }}</div>
                            <div class="fs-14">Outstanding {{ $total['outstanding'] }}</div>
                        </div>
                    @empty
                        <div class="fs-14 text-body">No currency totals yet.</div>
                    @endforelse
                </div>
                <form method="GET" action="{{ route($batchListRoute) }}" id="introducerBonusResellerSearchForm" class="row g-3 align-items-end">
                    <input type="hidden" name="batch_market_uuid" value="{{ $batchFilters['market_uuid'] }}">
                    <input type="hidden" name="batch_period_year" value="{{ $batchFilters['period_year'] }}">
                    <input type="hidden" name="batch_period_month" value="{{ $batchFilters['period_month'] }}">
                    <input type="hidden" name="batch_status" value="{{ $batchFilters['status'] }}">
                    <div class="col-md-6">
                        <label class="form-label" for="introducerBonusResellerSearch">Search reseller</label>
                        <input class="form-control" id="introducerBonusResellerSearch" name="reseller_search" value="{{ $resellerSearch }}" maxlength="100" placeholder="Name, email, or reseller id">
                    </div>
                    <div class="col-auto d-flex flex-wrap gap-2">
                        <button type="submit" class="btn btn-primary text-white">Search</button>
                        <a href="{{ route($batchListRoute) }}" class="btn btn-light border">Clear search</a>
                    </div>
                </form>
            </div>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Reseller</th>
                            <th>Market</th>
                            <th>Currency</th>
                            <th>Generated</th>
                            <th>Paid</th>
                            <th>Outstanding</th>
                            <th>Batches</th>
                            <th>Lines</th>
                            <th>Latest month</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @if (! $resellerRows instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator || $resellerRows->total() === 0)
                            <tr id="introducerBonusResellerEmptyState">
                                <td colspan="10" class="text-muted">
                                    @if ($resellerSearch !== '')
                                        No introducer bonus settlements match this reseller search.
                                    @else
                                        No introducer bonus settlements found.
                                    @endif
                                </td>
                            </tr>
                        @else
                            @foreach ($resellerRows as $row)
                                <tr>
                                    <td>
                                        @if ($row['uuid'] !== '')
                                            <a href="{{ route('settlements.introducer-bonus.resellers.show', $row['uuid']) }}">{{ $row['name'] }}</a>
                                        @else
                                            {{ $row['name'] }}
                                        @endif
                                        <div class="fs-13 text-body">{{ $row['uuid'] }} @if ($row['email'] !== '') · {{ $row['email'] }} @endif</div>
                                    </td>
                                    <td>{{ $row['market_code'] }}</td>
                                    <td>{{ $row['currency_code'] }}</td>
                                    <td>{{ $row['generated_amount'] }}</td>
                                    <td>{{ $row['paid_amount'] }}</td>
                                    <td>{{ $row['outstanding_amount'] }}</td>
                                    <td>{{ number_format((int) $row['batch_count']) }}</td>
                                    <td>{{ number_format((int) $row['line_count']) }}</td>
                                    <td>{{ $row['latest_period'] }}</td>
                                    <td>
                                        <span class="status-badge {{ $row['payment_status'] === 'Paid' ? 'is-paid' : 'is-unpaid' }}" id="introducerBonusResellerStatus-{{ $row['introducer_user_id'] }}-{{ $row['currency_code'] }}">
                                            {{ $row['payment_status'] }}
                                        </span>
                                    </td>
                                </tr>
                            @endforeach
                        @endif
                    </tbody>
                </table>
            </div>
            @if ($resellerRows instanceof \Illuminate\Contracts\Pagination\Paginator && $resellerRows->hasPages())
                <div class="p-20" id="introducerBonusResellerPagination">{{ $resellerRows->links() }}</div>
            @endif
        </div>

        @if ($canGenerate)
            <div class="card bg-white rounded-10 border border-white mb-4" id="introducerBonusPreviewCard">
                <div class="p-20 border-bottom">
                    <h4 class="fs-18 mb-1">Preview a market month</h4>
                    <p class="fs-13 text-body mb-0">
                        Eligibility uses each introducer's own courier-confirmed delivered orders in the market-local month.
                        The bonus uses that market's rate and the direct team's qualifying orders only.
                    </p>
                </div>
                @if ($preview)
                    <div class="p-20" id="introducerBonusPreview">
                        <h5 class="fs-16">Eligible introducers</h5>
                        @if (($preview['eligible_introducers'] ?? []) === [])
                            <p class="text-muted" id="introducerBonusPreviewEmpty">
                                @if (($preview['already_generated_introducer_ids'] ?? []) !== [])
                                    Eligible introducers for this month already have a generated bonus batch.
                                @else
                                    No eligible introducer has a payable team order for this month.
                                @endif
                            </p>
                        @else
                            <div class="table-responsive mb-3">
                                <table class="table align-middle mb-0" id="introducerBonusEligibleIntroducers">
                                    <thead>
                                        <tr>
                                            <th>Introducer</th>
                                            <th>Own qualifying orders</th>
                                            <th>Target exception</th>
                                            <th>Direct team orders</th>
                                            <th>Amount</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($preview['eligible_introducers'] as $introducer)
                                            <tr>
                                                <td>{{ $introducer['introducer_name'] }}</td>
                                                <td>{{ $introducer['own_qualifying_order_count'] }}</td>
                                                <td>{{ $introducer['target_exception_applied'] ? 'Applied' : 'Not required' }}</td>
                                                <td>{{ $introducer['team_order_count'] }}</td>
                                                <td>{{ $introducer['amount'] }} {{ $preview['currency_code'] }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif

                        @if (($preview['ineligible_introducers'] ?? []) !== [])
                            <h5 class="fs-16">Below the own-order target</h5>
                            <div class="table-responsive mb-3">
                                <table class="table align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th>Introducer</th>
                                            <th>Own qualifying orders</th>
                                            <th>Direct team orders</th>
                                            <th>Reason</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($preview['ineligible_introducers'] as $introducer)
                                            <tr>
                                                <td>{{ $introducer['introducer_name'] }}</td>
                                                <td>{{ $introducer['own_qualifying_order_count'] }}</td>
                                                <td>{{ $introducer['team_order_count'] }}</td>
                                                <td>{{ $introducer['reason'] }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif

                        @if (($preview['line_count'] ?? 0) > 0)
                            <h5 class="fs-16">Bonus lines</h5>
                            <div class="table-responsive mb-3">
                                <table class="table align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th>Order</th>
                                            <th>Introducer</th>
                                            <th>Business date</th>
                                            <th>Rate</th>
                                            <th>Amount</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach (array_slice($preview['lines'], 0, 100) as $line)
                                            <tr>
                                                <td>{{ $line['order_number'] ?: ('#'.$line['order_id']) }}</td>
                                                <td>#{{ $line['introducer_user_id'] }}</td>
                                                <td>{{ $line['business_date'] }}</td>
                                                <td>{{ $line['bonus_rate'] }}</td>
                                                <td>{{ $line['amount'] }} {{ $line['currency_code'] }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                            @if ($preview['line_count'] > 100)
                                <p class="fs-14 text-muted">Showing the first 100 of {{ $preview['line_count'] }} lines. Generation stores every line.</p>
                            @endif
                        @endif

                        @if (($preview['eligible_introducers'] ?? []) !== [])
                            <form id="introducerBonusGenerateForm" method="POST" action="{{ route('settlements.introducer-bonus.batches.generate') }}">
                                @csrf
                                <input type="hidden" name="market_uuid" value="{{ $period['market_uuid'] }}">
                                <input type="hidden" name="period_year" value="{{ $preview['period_year'] }}">
                                <input type="hidden" name="period_month" value="{{ $preview['period_month'] }}">
                                <div class="form-check mb-3">
                                    <input class="form-check-input" type="checkbox" name="confirm_generate" value="1" id="confirmIntroducerBonusGenerate" required>
                                    <label class="form-check-label" for="confirmIntroducerBonusGenerate">
                                        Generate this batch. An unpaid batch can be rebuilt. A recorded payment makes it immutable.
                                    </label>
                                </div>
                                <button type="submit" class="btn btn-primary text-white">Generate batch</button>
                            </form>
                        @endif
                    </div>
                @endif
            </div>
        @endif

        <div class="card bg-white rounded-10 border border-white mb-4" id="introducerBonusMonthlyBatches">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-0">Monthly batches</h4>
            </div>
            <div class="p-20 border-bottom">
                <form method="GET" action="{{ route($batchListRoute) }}" id="introducerBonusBatchFilterForm" class="row g-3 align-items-end">
                    <div class="col-md-4">
                        <label class="form-label" for="introducerBonusBatchMarket">Market</label>
                        <select class="form-select" id="introducerBonusBatchMarket" name="batch_market_uuid">
                            <option value="">All markets</option>
                            @foreach ($markets as $market)
                                <option value="{{ $market->uuid }}" @selected((string) $batchFilters['market_uuid'] === (string) $market->uuid)>
                                    {{ $market->name ?: strtoupper((string) $market->code) }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label" for="introducerBonusBatchYear">Year</label>
                        <input class="form-control" id="introducerBonusBatchYear" type="number" name="batch_period_year" min="2000" max="2100"
                            value="{{ $batchFilters['period_year'] }}">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label" for="introducerBonusBatchMonth">Month</label>
                        <input class="form-control" id="introducerBonusBatchMonth" type="number" name="batch_period_month" min="1" max="12"
                            value="{{ $batchFilters['period_month'] }}">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label" for="introducerBonusBatchStatus">Status</label>
                        <select class="form-select" id="introducerBonusBatchStatus" name="batch_status">
                            <option value="">All statuses</option>
                            <option value="GENERATED" @selected($batchFilters['status'] === 'GENERATED')>GENERATED</option>
                            <option value="PAID" @selected($batchFilters['status'] === 'PAID')>PAID</option>
                        </select>
                    </div>
                    <div class="col-auto d-flex flex-wrap gap-2">
                        <input type="hidden" name="reseller_search" value="{{ $resellerSearch }}">
                        <button type="submit" class="btn btn-primary text-white" id="introducerBonusBatchFilterApply">Apply filters</button>
                        <a href="{{ route($batchListRoute) }}" class="btn btn-light border" id="introducerBonusBatchFilterClear">Clear filters</a>
                    </div>
                </form>
            </div>
            <div class="table-responsive">
                <table class="table align-middle mb-0" id="introducerBonusBatchesTable">
                    <thead>
                        <tr>
                            <th>Batch</th>
                            <th>Market</th>
                            <th>Period</th>
                            <th>Currency</th>
                            <th>Rate</th>
                            <th>Introducers</th>
                            <th>Lines</th>
                            <th>Payable</th>
                            <th>Generated</th>
                            <th>Method</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($batches as $batch)
                            <tr>
                                <td>
                                    <a href="{{ route('settlements.introducer-bonus.batches.show', $batch) }}">{{ $batch->batch_number }}</a>
                                </td>
                                <td>{{ $batch->market_code_snapshot }}</td>
                                <td>{{ sprintf('%04d-%02d', $batch->period_year, $batch->period_month) }}</td>
                                <td>{{ $batch->currency_code_snapshot }}</td>
                                <td>{{ $batch->bonus_rate_snapshot }}</td>
                                <td>{{ number_format((int) ($batch->introducer_count ?? 0)) }}</td>
                                <td>{{ number_format((int) $batch->line_count) }}</td>
                                <td>{{ $batch->payable_total }}</td>
                                <td>{{ $batch->generated_at?->format('Y-m-d H:i') }}</td>
                                <td>{{ $batch->generation_source === 'SCHEDULED' ? 'Automatic' : ($batch->generation_source === 'MANUAL' ? 'Manual' : ($batch->generation_source ?: 'Not recorded')) }}</td>
                                <td>
                                    <span class="status-badge {{ $batch->status === 'PAID' ? 'is-paid' : 'is-unpaid' }}">
                                        {{ $batch->status === 'PAID' ? 'Paid' : 'Generated, unpaid' }}
                                    </span>
                                </td>
                            </tr>
                        @empty
                            @if (! $batches instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator || $batches->total() === 0)
                                <tr id="introducerBonusBatchesEmptyState">
                                    <td colspan="11" class="text-muted">
                                        @if ($batchFiltersActive)
                                            No introducer bonus batches match the current filters.
                                        @else
                                            No introducer bonus batches found.
                                        @endif
                                    </td>
                                </tr>
                            @endif
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($batches instanceof \Illuminate\Contracts\Pagination\Paginator && $batches->hasPages())
                <div class="p-20" id="introducerBonusBatchesPagination">{{ $batches->links() }}</div>
            @endif
        </div>
    </div>
@endsection
