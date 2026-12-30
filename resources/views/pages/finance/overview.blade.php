@extends('layout_main.app')

@section('content')
    @php
        $latestCards = is_array($cards ?? null) ? ($cards['modes']['latest'] ?? []) : [];
        $nextCards = is_array($cards ?? null) ? ($cards['modes']['next'] ?? []) : [];
        $todayBlocked = (bool) $todayError || ! is_array($cards ?? null);
        $profitReason = is_array($cards ?? null) ? ($cards['profit']['reason'] ?? null) : null;
        $unwrap = fn ($card) => is_array($card) && ($card['available'] ?? false) ? ($card['currencies'] ?? []) : [];
    @endphp
    <div class="main-content-container overflow-hidden" id="financialOverviewPage" data-display-mode="latest">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-4 mt-1">
            <div class="finance-overview-intro">
                <h3 class="mb-1">Financial Overview</h3>
                <p class="fs-15 text-body mb-0">Today’s position and a day-by-day report. Latest Details and Next Payment change cards 1–7 and the daily report labels. Company Bonus stays independent. LKR and MYR are never combined.</p>
            </div>
            <div class="finance-overview-tools">
                <div class="finance-mode-switch" role="radiogroup" aria-label="Display mode">
                    <button type="button" class="finance-mode-option is-selected" role="radio" aria-checked="true" data-finance-mode-option="latest" id="financeModeLatest">Latest Details</button>
                    <button type="button" class="finance-mode-option" role="radio" aria-checked="false" data-finance-mode-option="next" id="financeModeNext">Next Payment</button>
                </div>
                <nav aria-label="breadcrumb">
                    <ol class="breadcrumb align-items-center mb-0 lh-1">
                        <li class="breadcrumb-item">
                            <a href="{{ route('dashboard') }}" class="d-flex align-items-center text-decoration-none">
                                <i class="ri-home-8-line fs-15 text-primary me-1"></i>
                                <span class="text-body fs-14 hover">Dashboard</span>
                            </a>
                        </li>
                        <li class="breadcrumb-item active" aria-current="page">
                            <span class="text-secondary">Financial Overview</span>
                        </li>
                    </ol>
                </nav>
            </div>
        </div>

        <p class="visually-hidden" id="financeDisplayModeStatus" aria-live="polite">Showing latest details.</p>

        @if ($todayError)
            <div class="alert alert-danger border mb-4" role="alert">{{ $todayError }}</div>
        @endif

        <div class="row g-3 mb-4" id="financeSummaryCards">
            <div class="col-12 col-sm-6 col-xl-3">
                <article class="card bg-white rounded-10 border border-white h-100 finance-summary-card"                 id="today-income-card" data-mode-card="switch" title="Eligible sale amount from applied courier remittances (COD gross or approved bank transfer). Not net remittance.">
                    <div class="d-flex align-items-start">
                        <div class="flex-grow-1 min-w-0">
                            <h3>
                                <span class="is-latest-details">Total income</span>
                                <span class="is-next-payment">Next payment income</span>
                            </h3>
                            <div class="is-latest-details">
                                @include('pages.finance.partials.today-figures', [
                                    'kind' => 'amount',
                                                    'blocked' => $todayBlocked,
                                                    'currencies' => $unwrap($latestCards['income'] ?? null),
                                ])
                            </div>
                            <div class="is-next-payment">
                                                @include('pages.finance.partials.today-figures', [
                                                    'kind' => 'amount',
                                                    'blocked' => $todayBlocked,
                                                    'currencies' => $unwrap($nextCards['income'] ?? null),
                                                ])
                                            </div>
                        </div>
                        <div class="flex-shrink-0 ms-3">
                            <div class="text-white text-center rounded-circle d-flex align-items-center justify-content-center theme-basic finance-summary-icon" aria-hidden="true">
                                <i class="material-symbols-outlined">point_of_sale</i>
                            </div>
                        </div>
                    </div>
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 finance-summary-foot">
                        <p class="mb-0 fs-12 text-body">
                            <span class="is-latest-details">Latest details · remittance business date</span>
                            <span class="is-next-payment">Next payment · remitted, not yet in a settlement</span>
                        </p>
                        <span class="finance-currency-chip">LKR / MYR separate</span>
                    </div>
                </article>
            </div>

            <div class="col-12 col-sm-6 col-xl-3">
                <article class="card bg-white rounded-10 border border-white h-100 finance-summary-card" id="finance-card-profit" data-mode-card="switch">
                    <div class="d-flex align-items-start">
                        <div class="flex-grow-1 min-w-0">
                            <h3>
                                <span class="is-latest-details">Company Profit</span>
                                <span class="is-next-payment">Next payment company profit</span>
                            </h3>
                            @php
                                $profitCard = is_array($cards ?? null) ? ($cards['profit'] ?? null) : null;
                                $profitAvailable = is_array($profitCard) && ($profitCard['available'] ?? false);
                                $profitLatest = $profitAvailable ? ($profitCard['modes']['latest']['currencies'] ?? []) : [];
                                $profitNext = $profitAvailable ? ($profitCard['modes']['next']['currencies'] ?? []) : [];
                            @endphp
                            @if ($todayBlocked || ! $profitAvailable)
                                <h2 class="fs-16 fw-medium mb-0 lh-sm text-body">Not available</h2>
                                <p class="fs-12 text-body mb-0 mt-1">{{ $profitReason ?: 'Company profit is incomplete until income, courier charges, and both settlement totals are present for the same currency and cycle. This is not Company Remaining Amount.' }}</p>
                            @else
                                <div class="is-latest-details">
                                    @include('pages.finance.partials.today-figures', [
                                        'kind' => 'amount',
                                        'blocked' => false,
                                        'currencies' => $profitLatest,
                                    ])
                                </div>
                                <div class="is-next-payment">
                                    @include('pages.finance.partials.today-figures', [
                                        'kind' => 'amount',
                                        'blocked' => false,
                                        'currencies' => $profitNext,
                                    ])
                                </div>
                            @endif
                        </div>
                        <div class="flex-shrink-0 ms-3">
                            <div class="text-white text-center rounded-circle d-flex align-items-center justify-content-center theme-basic finance-summary-icon" aria-hidden="true">
                                <i class="material-symbols-outlined">account_balance</i>
                            </div>
                        </div>
                    </div>
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 finance-summary-foot">
                        <p class="mb-0 fs-12 text-body">
                            <span class="is-latest-details">Latest details · income − courier − settlements</span>
                            <span class="is-next-payment">Next payment · open cycle</span>
                        </p>
                        <span class="finance-currency-chip">LKR / MYR separate</span>
                    </div>
                </article>
            </div>

            <div class="col-12 col-sm-6 col-xl-3">
                <article class="card bg-white rounded-10 border border-white h-100 finance-summary-card" id="finance-card-service" data-mode-card="switch">
                    <div class="d-flex align-items-start">
                        <div class="flex-grow-1 min-w-0">
                            <h3>
                                <span class="is-latest-details">Service charge</span>
                                <span class="is-next-payment">Next payment service charge</span>
                            </h3>
                            <div class="is-latest-details">
                                @include('pages.finance.partials.today-figures', [
                                    'kind' => 'amount',
                                    'blocked' => $todayBlocked,
                                    'currencies' => $unwrap($latestCards['service_charge'] ?? null),
                                ])
                            </div>
                            <div class="is-next-payment">
                                @include('pages.finance.partials.today-figures', [
                                    'kind' => 'amount',
                                    'blocked' => $todayBlocked,
                                    'currencies' => $unwrap($nextCards['service_charge'] ?? null),
                                ])
                            </div>
                        </div>
                        <div class="flex-shrink-0 ms-3">
                            <div class="text-white text-center rounded-circle d-flex align-items-center justify-content-center theme-basic finance-summary-icon" aria-hidden="true">
                                <i class="material-symbols-outlined">receipt_long</i>
                            </div>
                        </div>
                    </div>
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 finance-summary-foot">
                        <p class="mb-0 fs-12 text-body">
                            <span class="is-latest-details">Latest details</span>
                            <span class="is-next-payment">Next payment</span>
                        </p>
                        <span class="finance-currency-chip">LKR / MYR separate</span>
                    </div>
                </article>
            </div>

            <div class="col-12 col-sm-6 col-xl-3">
                <article class="card bg-white rounded-10 border border-white h-100 finance-summary-card" id="finance-card-fine-return" data-mode-card="switch">
                    <div class="d-flex align-items-start">
                        <div class="flex-grow-1 min-w-0">
                            <h3>
                                <span class="is-latest-details">Fine charges &amp; return charges</span>
                                <span class="is-next-payment">Next payment fine &amp; return charges</span>
                            </h3>
                            <div class="is-latest-details">
                                @include('pages.finance.partials.fine-return-figures', [
                                    'blocked' => $todayBlocked,
                                    'currencies' => $unwrap($latestCards['fine_return'] ?? null),
                                ])
                            </div>
                            <div class="is-next-payment">
                                @include('pages.finance.partials.fine-return-figures', [
                                    'blocked' => $todayBlocked,
                                    'currencies' => $unwrap($nextCards['fine_return'] ?? null),
                                ])
                            </div>
                        </div>
                        <div class="flex-shrink-0 ms-3">
                            <div class="text-white text-center rounded-circle d-flex align-items-center justify-content-center theme-basic finance-summary-icon" aria-hidden="true">
                                <i class="material-symbols-outlined">gavel</i>
                            </div>
                        </div>
                    </div>
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 finance-summary-foot">
                        <p class="mb-0 fs-12 text-body">
                            <span class="is-latest-details">Latest details</span>
                            <span class="is-next-payment">Next payment</span>
                        </p>
                        <span class="finance-currency-chip">Kept separate</span>
                    </div>
                </article>
            </div>

            <div class="col-12 col-sm-6 col-xl-3">
                <article class="card bg-white rounded-10 border border-white h-100 finance-summary-card"                 id="today-charges-card" data-mode-card="switch" title="Courier charges from applied remittances">
                    <div class="d-flex align-items-start">
                        <div class="flex-grow-1 min-w-0">
                            <h3>
                                <span class="is-latest-details">Courier charges</span>
                                <span class="is-next-payment">Next payment courier charges</span>
                            </h3>
                            <div class="is-latest-details">
                                @include('pages.finance.partials.today-figures', [
                                    'kind' => 'amount',
                                                    'blocked' => $todayBlocked,
                                                    'currencies' => $unwrap($latestCards['courier'] ?? null),
                                ])
                            </div>
                            <div class="is-next-payment">
                                                @include('pages.finance.partials.today-figures', [
                                                    'kind' => 'amount',
                                                    'blocked' => $todayBlocked,
                                                    'currencies' => $unwrap($nextCards['courier'] ?? null),
                                                ])
                                            </div>
                        </div>
                        <div class="flex-shrink-0 ms-3">
                            <div class="text-white text-center rounded-circle d-flex align-items-center justify-content-center theme-basic finance-summary-icon" aria-hidden="true">
                                <i class="material-symbols-outlined">local_shipping</i>
                            </div>
                        </div>
                    </div>
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 finance-summary-foot">
                        <p class="mb-0 fs-12 text-body">
                            <span class="is-latest-details">Latest details · remittance business date</span>
                            <span class="is-next-payment">Next payment · remitted, not yet in a settlement</span>
                        </p>
                        <span class="finance-currency-chip">LKR / MYR separate</span>
                    </div>
                </article>
            </div>

            <div class="col-12 col-sm-6 col-xl-3">
                <article class="card bg-white rounded-10 border border-white h-100 finance-summary-card"                 id="today-supplier-card" data-mode-card="switch" title="Confirmed supplier settlement payments and unpaid supplier invoices">
                    <div class="d-flex align-items-start">
                        <div class="flex-grow-1 min-w-0">
                            <h3>
                                <span class="is-latest-details">Supplier settlement</span>
                                <span class="is-next-payment">Next payment supplier settlement</span>
                            </h3>
                            <div class="is-latest-details">
                                @include('pages.finance.partials.today-figures', [
                                                    'kind' => 'amount',
                                                    'blocked' => $todayBlocked,
                                                    'currencies' => $unwrap($latestCards['supplier'] ?? null),
                                ])
                            </div>
                            <div class="is-next-payment">
                                                @include('pages.finance.partials.today-figures', [
                                                    'kind' => 'amount',
                                                    'blocked' => $todayBlocked,
                                                    'currencies' => $unwrap($nextCards['supplier'] ?? null),
                                                ])
                                            </div>
                        </div>
                        <div class="flex-shrink-0 ms-3">
                            <div class="text-white text-center rounded-circle d-flex align-items-center justify-content-center theme-basic finance-summary-icon" aria-hidden="true">
                                <i class="material-symbols-outlined">shopping_bag</i>
                            </div>
                        </div>
                    </div>
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 finance-summary-foot">
                        <p class="mb-0 fs-12 text-body">
                            <span class="is-latest-details">Latest details · payment confirmation date</span>
                            <span class="is-next-payment">Next payment · unpaid supplier invoices</span>
                        </p>
                        <span class="finance-currency-chip">LKR / MYR separate</span>
                    </div>
                </article>
            </div>

            <div class="col-12 col-sm-6 col-xl-3">
                <article class="card bg-white rounded-10 border border-white h-100 finance-summary-card"                 id="today-reseller-card" data-mode-card="switch" title="Confirmed reseller settlement payments and outstanding reseller invoices">
                    <div class="d-flex align-items-start">
                        <div class="flex-grow-1 min-w-0">
                            <h3>
                                <span class="is-latest-details">Reseller settlement</span>
                                <span class="is-next-payment">Next payment reseller settlement</span>
                            </h3>
                            <div class="is-latest-details">
                                @include('pages.finance.partials.today-figures', [
                                                    'kind' => 'amount',
                                                    'blocked' => $todayBlocked,
                                                    'currencies' => $unwrap($latestCards['reseller'] ?? null),
                                ])
                            </div>
                            <div class="is-next-payment">
                                                @include('pages.finance.partials.today-figures', [
                                                    'kind' => 'amount',
                                                    'blocked' => $todayBlocked,
                                                    'currencies' => $unwrap($nextCards['reseller'] ?? null),
                                                ])
                                            </div>
                        </div>
                        <div class="flex-shrink-0 ms-3">
                            <div class="text-white text-center rounded-circle d-flex align-items-center justify-content-center theme-basic finance-summary-icon" aria-hidden="true">
                                <i class="material-symbols-outlined">paid</i>
                            </div>
                        </div>
                    </div>
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 finance-summary-foot">
                        <p class="mb-0 fs-12 text-body">
                            <span class="is-latest-details">Latest details · payment confirmation date</span>
                            <span class="is-next-payment">Next payment · outstanding reseller invoices</span>
                        </p>
                        <span class="finance-currency-chip">LKR / MYR separate</span>
                    </div>
                </article>
            </div>

            <div class="col-12 col-sm-6 col-xl-3">
                <article class="card bg-white rounded-10 border border-white h-100 finance-summary-card finance-bonus-card" id="finance-card-company-bonus" data-mode-card="independent">
                    <div class="d-flex align-items-start">
                        <div class="flex-grow-1 min-w-0">
                            <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                                <h3 class="mb-0">Company Bonus</h3>
                                <span class="finance-bonus-flag">Independent</span>
                            </div>
                            <p class="fs-12 text-body mb-2">Introducer bonus still payable after the latest successful generation.</p>
                            @php $bonusCurrencies = is_array($bonus ?? null) ? ($bonus['currencies'] ?? []) : []; @endphp
                            @foreach (['LKR', 'MYR'] as $bonusCode)
                                @php $b = $bonusCurrencies[$bonusCode] ?? null; @endphp
                                <div class="finance-split-row">
                                    <span>{{ $bonusCode }}</span>
                                    <span>{{ is_array($b) && ($b['available'] ?? false) && ($b['amount'] ?? null) !== null ? \Feeder\Core\Support\DecimalAmount::formatSigned($b['amount']) : 'Not available' }}</span>
                                </div>
                                <p class="fs-12 text-body mb-1">
                                    @if (is_array($b) && ($b['available'] ?? false))
                                        Eligible introducers: {{ (int) $b['introducer_count'] }} · Qualifying orders: {{ (int) $b['order_count'] }}
                                    @else
                                        {{ is_array($b) && ! empty($b['reason']) ? $b['reason'] : 'Not available' }}
                                    @endif
                                </p>
                            @endforeach
                            @if (is_array($bonus ?? null) && ($bonus['own_order_target'] ?? null) !== null)
                                <p class="fs-12 text-body mb-0">Current eligibility: {{ $bonus['own_order_target'] }} own orders in a month.</p>
                            @endif
                        </div>
                        <div class="flex-shrink-0 ms-3">
                            <div class="text-white text-center rounded-circle d-flex align-items-center justify-content-center theme-basic finance-summary-icon" aria-hidden="true">
                                <i class="material-symbols-outlined">redeem</i>
                            </div>
                        </div>
                    </div>
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 finance-summary-foot">
                        <p class="mb-0 fs-12 text-body">Does not follow the display mode</p>
                        <span class="finance-currency-chip">Currencies separate</span>
                    </div>
                </article>
            </div>
        </div>

        <div class="card bg-white rounded-10 border border-white mb-4" id="financialDailyReport">
            <div class="p-20 border-bottom">
                <h4 class="fs-16 mb-1">Daily financial report</h4>
                <p class="fs-14 text-body mb-2">Newest date first. Latest Details shows what was recorded on each business date; Next Payment shows amounts recorded that day that are still waiting for settlement or payment. Supplier and reseller cells also keep the cash paid on the confirmation date. Currencies are not combined.</p>
                <p class="fs-13 text-body mb-0">Company Profit = Total Income − Courier Charges − Supplier Settlement − Reseller Settlement when every component is present for the same currency and cycle. Incomplete components stay Not available (not zero). Company Remaining Amount is a separate concept and is not shown on this card. No records means the loaded source has nothing for that currency. A shown 0.00 is a stored zero.</p>
            </div>
            <div class="p-20 border-bottom">
                <form method="GET" action="{{ route('finance.overview') }}" id="financialOverviewFilters" class="row g-3 align-items-end">
                    <div class="col-6 col-md-4 col-lg-3">
                        <label for="overviewDateFrom" class="label fs-14 mb-2">From</label>
                        <input type="date" class="form-control" id="overviewDateFrom" name="date_from"
                            value="{{ $filters['date_from'] }}">
                        @error('date_from')
                            <div class="text-danger fs-14 mt-1">{{ $message }}</div>
                        @enderror
                    </div>
                    <div class="col-6 col-md-4 col-lg-3">
                        <label for="overviewDateTo" class="label fs-14 mb-2">To</label>
                        <input type="date" class="form-control" id="overviewDateTo" name="date_to"
                            value="{{ $filters['date_to'] }}">
                        @error('date_to')
                            <div class="text-danger fs-14 mt-1">{{ $message }}</div>
                        @enderror
                    </div>
                    <div class="col-12 col-lg-6 d-flex flex-wrap gap-2">
                        <button type="submit" class="btn btn-primary text-white" id="financialOverviewApply">Apply</button>
                        <a href="{{ route('finance.overview') }}" class="btn btn-light border">Reset</a>
                    </div>
                </form>
                @error('page')
                    <div class="text-danger fs-14 mt-3">{{ $message }}</div>
                @enderror
                <p class="fs-12 text-body mb-0 mt-3" id="financialReportLoading" hidden role="status">Loading report…</p>
            </div>

            <div id="financialDailyReportBody">
                @include('pages.finance.partials.daily-report-body', [
                    'report' => $report,
                    'reportError' => $reportError,
                    'days' => $days,
                ])
            </div>
        </div>
    </div>

    <div class="modal fade" id="financeDayDetailModal" tabindex="-1" aria-labelledby="financeDayDetailTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="financeDayDetailTitle">Daily financial breakdown</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="fs-13 text-body" id="financeDayDetailNote"></p>
                    <div id="financeDayDetailLines" class="d-flex flex-column gap-3"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Close</button>
                    <button type="button" class="btn btn-primary text-white" id="financeDayDetailPrint">Print</button>
                </div>
            </div>
        </div>
    </div>

    <div id="financePrintRoot" aria-hidden="true">
        <h1>Daily financial report</h1>
        <p id="financePrintMode"></p>
        <p>Prepared in the browser from the row already shown on Financial Overview. This is not a newly generated financial record. Unavailable figures are not zero. LKR and MYR are not combined. Company Bonus is independent of this daily row.</p>
        <h2 id="financePrintDate"></h2>
        <div id="financePrintLines"></div>
    </div>
@endsection

@push('styles')
    <style>
        #financialOverviewPage .finance-overview-intro {
            flex: 1 1 280px;
            max-width: 720px;
        }

        #financialOverviewPage .finance-overview-tools {
            flex: 0 0 auto;
            margin-left: auto;
            display: flex;
            flex-direction: column;
            align-items: flex-end;
            gap: 8px;
        }

        #financialOverviewPage .finance-mode-switch {
            display: inline-flex;
            align-self: flex-end;
            padding: 3px;
            border: 1px solid var(--feeder-border);
            border-radius: 999px;
            background: var(--feeder-surface);
            gap: 2px;
        }

        #financialOverviewPage .finance-mode-option {
            border: 0;
            background: transparent;
            color: var(--feeder-text-soft);
            border-radius: 999px;
            padding: 6px 12px;
            font-size: 13px;
            line-height: 1.2;
            white-space: nowrap;
        }

        #financialOverviewPage .finance-mode-option.is-selected {
            background: #ef4923;
            color: #fff;
        }

        #financialOverviewPage[data-display-mode="latest"] .is-next-payment {
            display: none;
        }

        #financialOverviewPage[data-display-mode="next"] .is-latest-details {
            display: none;
        }

        #financialOverviewPage .finance-summary-card {
            padding: 16px 16px 14px;
        }

        #financialOverviewPage .finance-summary-card h3 {
            font-size: 15px;
            line-height: 1.35;
            margin-bottom: 8px;
        }

        #financialOverviewPage .finance-summary-icon {
            width: 48px;
            height: 48px;
        }

        #financialOverviewPage .finance-summary-icon .material-symbols-outlined {
            font-size: 24px;
            line-height: 1;
        }

        #financialOverviewPage .finance-summary-foot {
            margin-top: 14px;
            padding-top: 10px;
            border-top: 1px solid var(--feeder-border);
        }

        #financialOverviewPage .finance-currency-chip {
            flex-shrink: 0;
            padding: 2px 6px;
            border-radius: 999px;
            background: rgba(25, 135, 84, 0.1);
            border: 1px solid rgba(25, 135, 84, 0.35);
            color: var(--feeder-tone-success);
            font-size: 11px;
            line-height: 1.3;
        }

        #financialOverviewPage .finance-split-row {
            display: flex;
            justify-content: space-between;
            align-items: baseline;
            gap: 8px;
            padding: 4px 0;
            border-bottom: 1px solid var(--feeder-border);
            font-size: 13px;
        }

        #financialOverviewPage .finance-split-row span:last-child {
            text-align: right;
            color: var(--feeder-text-soft);
        }

        #financialOverviewPage .finance-split-total {
            font-weight: 600;
            border-bottom: 0;
        }

        #financialOverviewPage .finance-bonus-card {
            box-shadow: inset 3px 0 0 #ef4923;
        }

        #financialOverviewPage .finance-bonus-flag {
            font-size: 10px;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            color: var(--feeder-primary-text);
            background: rgba(239, 73, 35, 0.08);
            border: 1px solid rgba(239, 73, 35, 0.28);
            border-radius: 999px;
            padding: 2px 6px;
            line-height: 1.3;
        }

        #financialOverviewPage .finance-daily-table th,
        #financialOverviewPage .finance-daily-table td {
            font-size: 13px;
            vertical-align: top;
        }

        #financialOverviewPage .finance-daily-table tbody td.finance-day-actions {
            white-space: nowrap;
            vertical-align: middle;
        }

        #financialOverviewPage .finance-day-action-group {
            display: inline-flex;
            flex-wrap: nowrap;
            align-items: center;
            justify-content: flex-end;
            gap: 0.25rem;
        }

        #financialOverviewPage .finance-day-action-group .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 28px;
            height: 28px;
            padding: 0;
            line-height: 1;
        }

        #financialOverviewPage .finance-day-action-group .btn i {
            font-size: 14px;
            line-height: 1;
        }

        #financialOverviewPage .finance-detail-line + .finance-detail-line {
            margin-top: 0;
        }

        #financePrintRoot {
            display: none;
        }

        @media (max-width: 575.98px) {
            #financialOverviewPage .finance-overview-tools {
                align-items: stretch;
                width: 100%;
            }

            #financialOverviewPage .finance-mode-switch {
                width: 100%;
                align-self: stretch;
            }

            #financialOverviewPage .finance-mode-option {
                flex: 1 1 0;
            }

            #financialOverviewPage .finance-summary-amount {
                font-size: 18px !important;
            }
        }

        @media print {
            body * {
                visibility: hidden;
            }

            #financePrintRoot,
            #financePrintRoot * {
                visibility: visible;
            }

            #financePrintRoot {
                display: block;
                position: absolute;
                left: 0;
                top: 0;
                width: 100%;
                padding: 24px;
                background: #fff;
                color: #111;
            }

            #financePrintRoot h1 {
                font-size: 20px;
                margin: 0 0 8px;
            }

            #financePrintRoot h2 {
                font-size: 16px;
                margin: 16px 0 8px;
            }

            #financePrintRoot p {
                font-size: 12px;
                margin: 0 0 8px;
            }
        }
    </style>
@endpush

@push('scripts')
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            var page = document.getElementById('financialOverviewPage');
            var report = document.getElementById('financialDailyReport');
            var status = document.getElementById('financialReportLoading');
            var table = document.getElementById('financialDailyReportTable');
            var modeStatus = document.getElementById('financeDisplayModeStatus');
            var detailModalEl = document.getElementById('financeDayDetailModal');
            var detailTitle = document.getElementById('financeDayDetailTitle');
            var detailNote = document.getElementById('financeDayDetailNote');
            var detailLines = document.getElementById('financeDayDetailLines');
            var detailPrint = document.getElementById('financeDayDetailPrint');
            var printRoot = document.getElementById('financePrintRoot');
            var printMode = document.getElementById('financePrintMode');
            var printDate = document.getElementById('financePrintDate');
            var printLines = document.getElementById('financePrintLines');
            var activeRow = null;
            var detailModal = detailModalEl && window.bootstrap ? new window.bootstrap.Modal(detailModalEl) : null;

            function markLoading() {
                if (status) {
                    status.hidden = false;
                }

                if (table) {
                    table.setAttribute('aria-busy', 'true');
                }
            }

            function selectedMode() {
                return page && page.getAttribute('data-display-mode') === 'next' ? 'next' : 'latest';
            }

            function modeLabel() {
                return selectedMode() === 'next' ? 'Next Payment' : 'Latest Details';
            }

            function sourceFor(cell) {
                var modeClass = selectedMode() === 'next' ? 'is-next-payment' : 'is-latest-details';
                return cell.querySelector('.finance-print-source.' + modeClass) || cell.querySelector('.finance-print-source');
            }

            function breakdownItems(row) {
                var items = [];
                var labelName = selectedMode() === 'next' ? 'data-print-label-next' : 'data-print-label-latest';

                row.querySelectorAll('[' + labelName + ']').forEach(function (cell) {
                    var source = sourceFor(cell);
                    items.push({
                        label: cell.getAttribute(labelName) || '',
                        text: source ? source.innerText.replace(/\s+/g, ' ').trim() : 'Not available'
                    });
                });

                items.splice(2, 0, {
                    label: selectedMode() === 'next' ? 'Next payment company profit' : 'Company Profit',
                    text: (function () {
                        var profitCard = document.getElementById('finance-card-profit');
                        if (!profitCard) {
                            return 'Not available';
                        }
                        var visible = profitCard.querySelector(selectedMode() === 'next' ? '.is-next-payment' : '.is-latest-details');
                        var text = visible ? visible.innerText.replace(/\s+/g, ' ').trim() : '';
                        return text !== '' ? text : 'Not available. Incomplete components are not shown as zero.';
                    })()
                });

                return items;
            }

            function renderLines(container, items) {
                container.replaceChildren();

                items.forEach(function (item) {
                    var line = document.createElement('div');
                    line.className = 'finance-detail-line';
                    var label = document.createElement('div');
                    label.className = 'fs-12 text-uppercase text-secondary';
                    label.textContent = item.label;
                    var value = document.createElement('div');
                    value.className = 'fs-14';
                    value.textContent = item.text;
                    line.appendChild(label);
                    line.appendChild(value);
                    container.appendChild(line);
                });
            }

            function fillPrint(row) {
                var items = breakdownItems(row);
                var date = row.getAttribute('data-business-date') || '';

                printMode.textContent = 'Display mode: ' + modeLabel() + '.';
                printDate.textContent = date;
                renderLines(printLines, items);
            }

            function openDetail(row) {
                activeRow = row;
                var date = row.getAttribute('data-business-date') || '';

                detailTitle.textContent = 'Daily financial breakdown · ' + date;
                detailNote.textContent = modeLabel() + '. This panel repeats the row already shown on this page. It does not load a separate financial record. Company Bonus is not part of this daily row.';
                renderLines(detailLines, breakdownItems(row));

                if (detailModal) {
                    detailModal.show();
                }
            }

            function printRow(row) {
                fillPrint(row);
                window.print();
            }

            var form = document.getElementById('financialOverviewFilters');

            if (form) {
                form.addEventListener('submit', markLoading);
            }

            function clearLoading() {
                if (status) {
                    status.hidden = true;
                }

                var busyTable = document.getElementById('financialDailyReportTable');
                if (busyTable) {
                    busyTable.setAttribute('aria-busy', 'false');
                }
            }

            function loadReportPage(url) {
                markLoading();

                var target = new URL(url, window.location.origin);
                target.searchParams.set('report_only', '1');

                fetch(target.toString(), {
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-Finance-Overview-Fragment': 'report',
                        'Accept': 'text/html'
                    },
                    credentials: 'same-origin'
                }).then(function (response) {
                    if (!response.ok) {
                        throw new Error('Report page request failed');
                    }

                    return response.text();
                }).then(function (html) {
                    var body = document.getElementById('financialDailyReportBody');
                    if (body) {
                        body.innerHTML = html;
                    }

                    var nextUrl = new URL(url, window.location.origin);
                    nextUrl.searchParams.delete('report_only');
                    window.history.replaceState({}, '', nextUrl.pathname + nextUrl.search);
                    clearLoading();
                }).catch(function () {
                    clearLoading();
                    window.location.assign(url);
                });
            }

            if (report) {
                report.addEventListener('click', function (event) {
                    var link = event.target.closest('a.page-link');

                    if (!link || link.getAttribute('aria-disabled') === 'true' || link.hasAttribute('disabled')) {
                        return;
                    }

                    var href = link.getAttribute('href');
                    if (!href || href === '#' || href.indexOf('javascript:') === 0) {
                        return;
                    }

                    event.preventDefault();
                    loadReportPage(href);
                });
            }

            if (page) {
                page.addEventListener('click', function (event) {
                    var option = event.target.closest('[data-finance-mode-option]');

                    if (option && page.contains(option)) {
                        var mode = option.getAttribute('data-finance-mode-option') === 'next' ? 'next' : 'latest';
                        page.setAttribute('data-display-mode', mode);
                        page.querySelectorAll('[data-finance-mode-option]').forEach(function (button) {
                            var selected = button === option;
                            button.classList.toggle('is-selected', selected);
                            button.setAttribute('aria-checked', selected ? 'true' : 'false');
                        });

                        if (modeStatus) {
                            modeStatus.textContent = mode === 'next'
                                ? 'Showing next payment amounts. Company Bonus is unchanged.'
                                : 'Showing latest details. Company Bonus is unchanged.';
                        }

                        return;
                    }

                    var viewButton = event.target.closest('.finance-day-view');

                    if (viewButton) {
                        var viewRow = viewButton.closest('.finance-day-row');

                        if (viewRow) {
                            openDetail(viewRow);
                        }

                        return;
                    }

                    var printButton = event.target.closest('.finance-day-print');

                    if (printButton) {
                        var printDay = printButton.closest('.finance-day-row');

                        if (printDay) {
                            printRow(printDay);
                        }
                    }
                });
            }

            if (detailPrint) {
                detailPrint.addEventListener('click', function () {
                    if (activeRow) {
                        printRow(activeRow);
                    }
                });
            }
        });
    </script>
@endpush
