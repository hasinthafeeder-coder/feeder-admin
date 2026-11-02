<?php

namespace App\Services\Finance;

use Carbon\CarbonImmutable;
use Feeder\Core\Enums\CompanyExpenseStatus;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\ResellerPayment;
use Feeder\Core\Models\ResellerSettlementInvoice;
use Feeder\Core\Models\SupplierPayment;
use Feeder\Core\Models\SupplierSettlementInvoice;
use Feeder\Core\Services\Finance\FinancialDailySummaryReader;
use Feeder\Core\Services\Finance\FinancialOverviewIncomeAmount;
use Feeder\Core\Support\DecimalAmount;
use Feeder\Core\Support\MarketBusinessDateResolver;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Read-only admin totals from persisted financial records.
 *
 * Queries aggregate in the database. Nothing is inserted, updated, or deleted.
 * LKR and MYR are never added together. A missing amount, currency, or date
 * is omitted rather than treated as zero or inferred.
 */
class AdminFinancialOverviewService
{
    public const PERMISSION_VIEW = 'finance.overview.view';

    public const DAILY_PAGE_SIZE = 15;

    public const NET_OPERATING_RESULT_EXPLANATION = 'Applied courier remittance is cash collected from customers, not company revenue. Supplier and reseller invoices are obligations, and their payments are separate cash events, so an invoice and its payment are not both expenses. Introducer bonus batches stay obligations until a payment row exists. Posted company expenses are a separate ledger. These records do not share one revenue account, one event date, and one currency, so a period profit cannot be calculated. LKR and MYR are not converted or added together.';

    public function __construct(
        private readonly MarketBusinessDateResolver $businessDates,
        private readonly FinancialOverviewMetricReader $metrics,
        private readonly FinancialDailySummaryReader $dailySummaries = new FinancialDailySummaryReader(),
    ) {}

    /**
     * Cards 1–7 for both display modes, each with LKR and MYR kept apart.
     * The page renders both modes; the switch only chooses which one is visible.
     * Company Bonus is read separately and never changes with the mode.
     *
     * @return array<string, mixed>
     */
    public function overviewCards(): array
    {
        // Read-only: do not lock or heal OPEN payment cycles here. Cycle rollover
        // after settlement payment stays on FinancialDailySummaryUpdater refresh
        // paths (refreshSupplierPaymentState / refreshResellerPaymentState).

        $anchors = $this->todayAnchors();
        $cards = [];

        foreach ([FinancialOverviewMetricReader::MODE_LATEST, FinancialOverviewMetricReader::MODE_NEXT] as $mode) {
            foreach ([
                FinancialOverviewMetricReader::INCOME,
                FinancialOverviewMetricReader::SERVICE_CHARGE,
                FinancialOverviewMetricReader::COURIER,
                FinancialOverviewMetricReader::SUPPLIER,
                FinancialOverviewMetricReader::RESELLER,
            ] as $metric) {
                $cards[$mode][$metric] = $this->metricCard($metric, $mode, $anchors);
            }

            $cards[$mode]['fine_return'] = $this->fineReturnCard($mode, $anchors);
        }

        return [
            'available' => true,
            'modes' => $cards,
            'profit' => $this->profitCard($anchors),
        ];
    }

    /**
     * @param  array<string, mixed>  $anchors
     * @return array<string, mixed>
     */
    private function metricCard(string $metric, string $mode, array $anchors): array
    {
        $card = ['available' => false, 'reason' => null, 'currencies' => []];

        if (! $this->metrics->isAvailable($metric, $mode)) {
            $card['reason'] = 'The records needed for this figure are not available.';

            return $card;
        }

        $card['available'] = true;

        foreach (['LKR', 'MYR'] as $code) {
            $card['currencies'][$code] = $this->currencyFigure($metric, $mode, $code, $anchors);
        }

        return $card;
    }

    /**
     * Company profit for the last completed business day or the open next-payment cycle.
     *
     * Preferred formula (persisted daily summaries and live fallback):
     *   Total Income − Courier Charges − Supplier Settlement Total − Reseller Settlement Total
     *
     * Total Income is COD gross remittance or one approved bank transfer (never net
     * remittance, never gross+transfer). Courier charge is deducted once as a separate
     * cash outflow. Reseller net_payable already reduced the reseller share by
     * supplier-cost and courier/service snapshots; those snapshots are not the same
     * ledger lines as supplier payable_total or remittance courier_charge_amount, so
     * subtracting settlement totals here is not a second deduction of those snapshots.
     *
     * When summary components are incomplete, profit stays unavailable rather than inventing
     * a number. Live fallback uses the same income − courier − settlements formula.
     *
     * @param  array<string, mixed>  $anchors
     * @return array<string, mixed>
     */
    private function profitCard(array $anchors): array
    {
        $card = ['available' => false, 'reason' => null, 'currencies' => [], 'modes' => []];

        foreach ([FinancialOverviewMetricReader::MODE_LATEST, FinancialOverviewMetricReader::MODE_NEXT] as $mode) {
            $modeSummary = ['available' => false, 'currencies' => []];

            foreach (['LKR', 'MYR'] as $code) {
                $bucket = $this->profitCurrencyBucket($mode, $code, $anchors);
                $modeSummary['currencies'][$code] = $bucket;

                if ($bucket['amount'] !== null) {
                    $modeSummary['available'] = true;
                }
            }

            $card['modes'][$mode] = $modeSummary;
            if ($modeSummary['available']) {
                $card['available'] = true;
            }
        }

        foreach (['LKR', 'MYR'] as $code) {
            $latest = $card['modes'][FinancialOverviewMetricReader::MODE_LATEST]['currencies'][$code] ?? ['amount' => null, 'date' => null];
            $next = $card['modes'][FinancialOverviewMetricReader::MODE_NEXT]['currencies'][$code] ?? ['amount' => null, 'date' => null];
            $card['currencies'][$code] = [
                'amount' => $latest['amount'] ?? null,
                'date' => $latest['date'] ?? null,
                'latest' => $latest,
                'next' => $next,
            ];
        }

        if (! $card['available']) {
            $card['reason'] = 'Company profit is incomplete until income, courier charges, and both settlement totals are present for the same currency and cycle.';
        }

        return $card;
    }

    /**
     * Fine and return charges share one date so the two components and their total
     * describe the same day. They are never merged into one query.
     *
     * @param  array<string, mixed>  $anchors
     * @return array<string, mixed>
     */
    private function fineReturnCard(string $mode, array $anchors): array
    {
        $fine = FinancialOverviewMetricReader::FINE;
        $return = FinancialOverviewMetricReader::RETURN_CHARGE;
        $card = ['available' => false, 'reason' => null, 'currencies' => []];

        if (! $this->metrics->isAvailable($fine, $mode) || ! $this->metrics->isAvailable($return, $mode)) {
            $card['reason'] = 'Reseller debt obligations are not available.';

            return $card;
        }

        $card['available'] = true;

        foreach (['LKR', 'MYR'] as $code) {
            $before = $this->completedDayLimit($anchors, $code);
            $date = null;

            if ($mode === FinancialOverviewMetricReader::MODE_LATEST) {
                if ($before['reason'] !== null) {
                    $unavailable = $this->unavailableBucket($before['reason']);
                    $card['currencies'][$code] = ['fine' => $unavailable, 'return' => $unavailable, 'combined' => null, 'date' => null];

                    continue;
                }

                $dates = array_filter([
                    $this->metrics->latestDate($fine, $mode, $code, (string) $before['date']),
                    $this->metrics->latestDate($return, $mode, $code, (string) $before['date']),
                ]);
                $date = $dates === [] ? null : max($dates);
            }

            $fineBucket = $this->metrics->cardFigure($fine, $mode, $code, $before['date'], $date);
            $returnBucket = $this->metrics->cardFigure($return, $mode, $code, $before['date'], $date);
            $combined = null;

            if ($fineBucket['amount'] !== null || $returnBucket['amount'] !== null) {
                $combined = bcadd((string) ($fineBucket['amount'] ?? '0'), (string) ($returnBucket['amount'] ?? '0'), DecimalAmount::SCALE);
            }

            $card['currencies'][$code] = [
                'fine' => $fineBucket,
                'return' => $returnBucket,
                'combined' => $combined,
                'combined_partial' => $combined !== null && ($fineBucket['amount'] === null || $returnBucket['amount'] === null),
                'date' => $date,
            ];
        }

        return $card;
    }

    /**
     * @param  array<string, mixed>  $anchors
     * @return array<string, mixed>
     */
    private function currencyFigure(string $metric, string $mode, string $code, array $anchors): array
    {
        $before = null;

        if ($mode === FinancialOverviewMetricReader::MODE_LATEST && $this->metrics->usesBusinessDate($metric)) {
            $limit = $this->completedDayLimit($anchors, $code);

            if ($limit['reason'] !== null) {
                return $this->unavailableBucket($limit['reason']);
            }

            $before = $limit['date'];
        }

        return $this->metrics->cardFigure($metric, $mode, $code, $before);
    }

    /**
     * @param  array<string, mixed>  $anchors
     * @return array<string, mixed>
     */
    private function profitCurrencyBucket(string $mode, string $code, array $anchors): array
    {
        $before = null;
        $date = null;

        if ($mode === FinancialOverviewMetricReader::MODE_LATEST) {
            $limit = $this->completedDayLimit($anchors, $code);

            if ($limit['reason'] !== null) {
                return [
                    'recorded' => false,
                    'amount' => null,
                    'date' => null,
                    'reason' => $limit['reason'],
                    'unavailable' => true,
                ];
            }

            $before = $limit['date'];
            $date = $before;
        }

        $fromSummary = $this->dailySummaries->profitFigure($mode, $code, $before);
        if ($fromSummary !== null && ($fromSummary['amount'] !== null || ($fromSummary['status'] ?? null) === 'incomplete')) {
            if ($fromSummary['amount'] !== null) {
                return $fromSummary;
            }

            // Fall through to live path when summaries exist but profit is incomplete
            // and live records can still produce a verified remaining figure.
        }

        // Settlement legs are cheap indexed aggregates. Remittance anti-joins are not.
        // Resolve supplier/reseller first so a fully settled next cycle (both zero) skips
        // the expensive income/courier scans while preserving the same null/zero outcomes.
        $supplier = $this->profitSupplierAmount($mode, $code, $before);
        $reseller = $this->profitResellerAmount($mode, $code, $before);

        if ($supplier !== null && $reseller !== null
            && bccomp($supplier, '0', DecimalAmount::SCALE) === 0
            && bccomp($reseller, '0', DecimalAmount::SCALE) === 0) {
            return [
                'recorded' => false,
                'amount' => null,
                'date' => $date,
                'reason' => null,
                'unavailable' => false,
            ];
        }

        $income = $this->profitIncomeAmount($mode, $code, $before);
        $courier = $this->profitCourierAmount($mode, $code, $before);

        // Income is gross COD / approved bank transfer. Deduct courier exactly once.
        if ($income === null || $courier === null || $supplier === null || $reseller === null) {
            return [
                'recorded' => $income !== null || $supplier !== null || $reseller !== null || $courier !== null,
                'amount' => null,
                'date' => $date,
                'reason' => $fromSummary['reason'] ?? null,
                'unavailable' => false,
            ];
        }

        $amount = bcsub(
            bcsub(
                bcsub($income, $courier, DecimalAmount::SCALE),
                $supplier,
                DecimalAmount::SCALE,
            ),
            $reseller,
            DecimalAmount::SCALE,
        );

        return [
            'recorded' => true,
            'amount' => $amount,
            'date' => $date,
            'reason' => null,
            'unavailable' => false,
        ];
    }

    private function profitIncomeAmount(string $mode, string $code, ?string $beforeDate): ?string
    {
        $incomeAmount = FinancialOverviewIncomeAmount::sqlExpression();
        $query = DB::table('courier_remittance_applications as src')
            ->whereRaw('UPPER(TRIM(src.currency_code)) = ?', [$code])
            ->whereRaw($incomeAmount.' IS NOT NULL');
        FinancialOverviewIncomeAmount::applySingleApprovedBankTransferJoin($query);

        if ($mode === FinancialOverviewMetricReader::MODE_LATEST) {
            if ($beforeDate === null) {
                return null;
            }

            // Latest profit stays aligned with earned remittance population historically
            // used for company-profit completeness (earning evidence present).
            $query->whereExists(function ($earning): void {
                $earning->selectRaw('1')
                    ->from('reseller_earning_obligations as earning')
                    ->whereColumn('earning.order_id', 'src.order_id');
            })->whereRaw('DATE(src.business_date) <= ?', [$beforeDate]);
        } else {
            // Match Next Payment income cards: applied remittances not yet on an
            // active reseller invoice line. Earning obligations are not required.
            $this->metrics->excludeOrdersClaimedByActiveResellerInvoiceLines($query, 'src.order_id');
        }

        $row = $query->selectRaw('CAST(COALESCE(SUM('.$incomeAmount.'), 0) AS CHAR) AS total')->first();

        return $row === null || $row->total === null ? null : $this->normalizeMoney((string) $row->total);
    }

    private function profitCourierAmount(string $mode, string $code, ?string $beforeDate): ?string
    {
        $query = DB::table('courier_remittance_applications as src')
            ->whereRaw('UPPER(TRIM(src.currency_code)) = ?', [$code])
            ->whereNotNull('src.courier_charge_amount')
            ->whereRaw("TRIM(src.courier_charge_amount) <> ''");

        if ($mode === FinancialOverviewMetricReader::MODE_LATEST) {
            if ($beforeDate === null) {
                return null;
            }

            $query->whereExists(function ($earning): void {
                $earning->selectRaw('1')
                    ->from('reseller_earning_obligations as earning')
                    ->whereColumn('earning.order_id', 'src.order_id');
            })->whereRaw('DATE(src.business_date) <= ?', [$beforeDate]);
        } else {
            $this->metrics->excludeOrdersClaimedByActiveResellerInvoiceLines($query, 'src.order_id');
        }

        $row = $query->selectRaw('CAST(COALESCE(SUM(src.courier_charge_amount), 0) AS CHAR) AS total')->first();

        return $row === null || $row->total === null ? null : $this->normalizeMoney((string) $row->total);
    }

    private function profitSupplierAmount(string $mode, string $code, ?string $beforeDate): ?string
    {
        $query = DB::table('supplier_settlement_invoices as src')
            ->join('supplier_settlement_batches as batches', 'batches.id', '=', 'src.batch_id')
            ->whereRaw('UPPER(TRIM(src.currency_code_snapshot)) = ?', [$code])
            ->whereNotNull('src.payable_total')
            ->whereRaw("TRIM(src.payable_total) <> ''")
            ->where('src.instruction_status', '!=', SupplierSettlementInvoice::INSTRUCTION_STATUS_VOIDED)
            ->whereNull('batches.voided_at');

        if ($mode === FinancialOverviewMetricReader::MODE_LATEST) {
            if ($beforeDate === null) {
                return null;
            }

            $batchId = DB::table('supplier_settlement_batches')
                ->whereNull('voided_at')
                ->whereRaw('DATE(settlement_date) <= ?', [$beforeDate])
                ->orderByDesc('settlement_date')
                ->orderByDesc('id')
                ->value('id');

            if ($batchId === null) {
                return null;
            }

            $query->where('src.batch_id', (int) $batchId)
                ->where('src.payment_status', '!=', SupplierSettlementInvoice::PAYMENT_STATUS_PAID);
        } else {
            $query->where('src.payment_status', SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID);
        }

        $row = $query->selectRaw('CAST(COALESCE(SUM(src.payable_total), 0) AS CHAR) AS total')->first();

        return $row === null || $row->total === null ? null : $this->normalizeMoney((string) $row->total);
    }

    private function profitResellerAmount(string $mode, string $code, ?string $beforeDate): ?string
    {
        $query = DB::table('reseller_settlement_invoices as src')
            ->join('reseller_settlement_batches as batches', 'batches.id', '=', 'src.batch_id')
            ->whereRaw('UPPER(TRIM(src.currency_code_snapshot)) = ?', [$code])
            ->whereNotNull('src.outstanding_balance')
            ->whereRaw("TRIM(src.outstanding_balance) <> ''")
            ->where('src.instruction_status', '!=', ResellerSettlementInvoice::INSTRUCTION_STATUS_VOIDED)
            ->whereNull('batches.voided_at');

        if ($mode === FinancialOverviewMetricReader::MODE_LATEST) {
            if ($beforeDate === null) {
                return null;
            }

            $batchId = DB::table('reseller_settlement_batches')
                ->whereNull('voided_at')
                ->whereRaw('DATE(settlement_date) <= ?', [$beforeDate])
                ->orderByDesc('settlement_date')
                ->orderByDesc('id')
                ->value('id');

            if ($batchId === null) {
                return null;
            }

            $query->where('src.batch_id', (int) $batchId)
                ->where('src.outstanding_balance', '>', 0);
        } else {
            $query->where('src.outstanding_balance', '>', 0);
        }

        $row = $query->selectRaw('CAST(COALESCE(SUM(src.outstanding_balance), 0) AS CHAR) AS total')->first();

        return $row === null || $row->total === null ? null : $this->normalizeMoney((string) $row->total);
    }

    /**
     * The last completed business day is any date before the market-local today.
     *
     * @param  array<string, mixed>  $anchors
     * @return array{date: ?string, reason: ?string}
     */
    private function completedDayLimit(array $anchors, string $code): array
    {
        if (! ($anchors['available'] ?? false)) {
            return ['date' => null, 'reason' => (string) ($anchors['unavailable_reason'] ?? 'The business date is not available.')];
        }

        $anchor = $anchors['currencies'][$code] ?? null;

        if (! is_array($anchor) || ! ($anchor['reliable'] ?? false) || ! is_string($anchor['date'])) {
            return ['date' => null, 'reason' => (string) (is_array($anchor) ? ($anchor['reason'] ?? null) : null) ?: 'No reliable business date for '.$code.'.'];
        }

        return ['date' => $anchor['date'], 'reason' => null];
    }

    /**
     * @return array<string, mixed>
     */
    private function unavailableBucket(string $reason): array
    {
        return [
            'recorded' => false,
            'amount' => null,
            'row_count' => 0,
            'omitted_count' => 0,
            'unreadable' => false,
            'unavailable' => true,
            'reason' => $reason,
            'date' => null,
            'date_label' => null,
        ];
    }


    /**
     * @return array<string, mixed>
     */
    public function summarize(FinancialOverviewPeriod $period): array
    {
        return [
            'period' => [
                'from' => $period->from,
                'to' => $period->to,
            ],
            'courier' => $this->courierReceipts($period),
            'supplier' => $this->supplierSettlements($period),
            'reseller' => $this->resellerSettlements($period),
            'introducer' => $this->introducerBonuses($period),
            'expenses' => $this->companyExpenses($period),
            'net_operating_result' => $this->netOperatingResult(),
        ];
    }

    /**
     * Today's cards use each currency's market-local business date.
     * Amounts come from summarize(), so they follow the same persisted totals.
     *
     * The overview HTTP page does not call this on every request — overviewCards()
     * plus daily summaries are the fast path. This method remains for callers that
     * need the market-anchored courier/settlement card payload.
     *
     * @return array<string, mixed>
     */
    public function todaySummary(): array
    {
        $anchors = $this->todayAnchors();
        $summaries = [];

        if ($anchors['available']) {
            foreach ($anchors['currencies'] as $anchor) {
                if (! $anchor['reliable'] || ! is_string($anchor['date'])) {
                    continue;
                }

                $summaries[$anchor['date']] ??= $this->summarize(new FinancialOverviewPeriod($anchor['date'], $anchor['date']));
            }
        }

        return [
            'available' => $anchors['available'],
            'unavailable_reason' => $anchors['unavailable_reason'],
            'cards' => [
                'income' => $this->todayCourierCard(
                    $anchors,
                    $summaries,
                    'net_amount',
                    'net_omitted_count',
                    'Remittance business date. Net amount stored on applied remittances.',
                ),
                'charges' => $this->todayCourierCard(
                    $anchors,
                    $summaries,
                    'charges_amount',
                    'charges_omitted_count',
                    'Same remittance business date. Courier charge stored on the applied remittance.',
                ),
                'supplier' => $this->todaySettlementCard(
                    $anchors,
                    $summaries,
                    'supplier',
                    'Outstanding uses the settlement date of unpaid invoices. Paid uses the confirmation date.',
                ),
                'reseller' => $this->todaySettlementCard(
                    $anchors,
                    $summaries,
                    'reseller',
                    'Outstanding uses the settlement date. Paid uses the confirmation date.',
                ),
            ],
        ];
    }

    /**
     * One row per calendar date that has an included financial record.
     * The page of dates is selected in the database. Amounts for other dates are not returned.
     *
     * @return array<string, mixed>
     */
    public function dailyReport(FinancialOverviewPeriod $period, int $page): array
    {
        $page = max(1, $page);
        $sources = $this->dailySources();
        $sources['any'] = $sources['any'] || $this->extraDateQueries($period) !== [];

        if (! $sources['any']) {
            return [
                'available' => false,
                'unavailable_reason' => 'Applied remittance and settlement records are not available, so the day report cannot be shown.',
                'partial_reasons' => $sources['reasons'],
                'notices' => [],
                'rows' => [],
                'total' => 0,
                'per_page' => self::DAILY_PAGE_SIZE,
            ];
        }

        $union = $this->reportDateUnion($period, $sources);
        $total = (int) DB::query()->fromSub($union, 'report_dates')->count();
        $lastPage = max(1, (int) ceil($total / self::DAILY_PAGE_SIZE));
        if ($page > $lastPage) {
            $page = $lastPage;
        }

        $dates = DB::query()
            ->fromSub($this->reportDateUnion($period, $sources), 'report_dates')
            ->orderByDesc('report_date')
            ->offset(($page - 1) * self::DAILY_PAGE_SIZE)
            ->limit(self::DAILY_PAGE_SIZE)
            ->pluck('report_date')
            ->map(fn (mixed $date): ?string => $this->reportDate($date))
            ->filter(static fn (?string $date): bool => $date !== null)
            ->values()
            ->all();

        $courierByDate = $sources['courier'] ? $this->courierByDate($period, $dates) : [];
        $supplierByDate = $sources['supplier'] ? $this->supplierByDate($period, $dates) : [];
        $resellerByDate = $sources['reseller'] ? $this->resellerByDate($period, $dates) : [];
        $metrics = $this->dailyMetrics($period, $dates);
        $rows = [];

        foreach ($dates as $date) {
            $courier = $courierByDate[$date] ?? $this->orderCurrencies([], fn (): array => $this->blankCourierCurrency());
            $rows[] = [
                'date' => $date,
                'metrics' => $metrics[$date],
                'income' => [
                    'available' => $sources['courier'],
                    'currencies' => $sources['courier'] ? $courier : [],
                ],
                'charges' => [
                    'available' => $sources['courier'],
                    'currencies' => $sources['courier'] ? $courier : [],
                ],
                'supplier' => [
                    'available' => $sources['supplier'],
                    'currencies' => $sources['supplier']
                        ? ($supplierByDate[$date] ?? $this->orderCurrencies([], $this->blankSupplierCurrency(...)))
                        : [],
                ],
                'reseller' => [
                    'available' => $sources['reseller'],
                    'currencies' => $sources['reseller']
                        ? ($resellerByDate[$date] ?? $this->orderCurrencies([], $this->blankResellerCurrency(...)))
                        : [],
                ],
            ];
        }

        return [
            'available' => true,
            'unavailable_reason' => null,
            'partial_reasons' => array_merge($sources['reasons'], $this->unavailableMetricReasons()),
            'notices' => $this->dailyNotices($period, $sources),
            'rows' => $rows,
            'total' => $total,
            'page' => $total === 0 ? 1 : $page,
            'per_page' => self::DAILY_PAGE_SIZE,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function courierReceipts(FinancialOverviewPeriod $period): array
    {
        $section = $this->unavailableSection(
            'Remittance business date',
            'courier_remittance_applications.business_date',
            'Applied remittance only. Gross, courier charge, and net are the amounts stored on the application. Net is never recalculated. Uploaded, unmatched, ambiguous, duplicate, invalid, skipped, and unapplied import rows are not receipts.',
        );

        if (! $this->relationIsReadable('courier_remittance_applications')) {
            $section['unavailable_reason'] = 'The courier remittance application table is not available, so received receipts cannot be totaled.';

            return $section;
        }

        $section['available'] = true;

        $base = DB::table('courier_remittance_applications');
        if ($period->isBounded()) {
            $base->whereNotNull('business_date');
            $this->restrictDate($base, 'business_date', $period);
            $section['excluded_missing_business_date_count'] = $this->countWhere(
                'courier_remittance_applications',
                fn (Builder $query) => $query->whereNull('business_date'),
            );
        } else {
            $section['included_missing_business_date_count'] = $this->countWhere(
                'courier_remittance_applications',
                function (Builder $query): void {
                    $query->whereNull('business_date')
                        ->whereNotNull('currency_code')
                        ->whereRaw("TRIM(currency_code) <> ''");
                },
            );
        }

        $missingCurrency = DB::table('courier_remittance_applications')
            ->where(function (Builder $query): void {
                $query->whereNull('currency_code')
                    ->orWhereRaw("TRIM(currency_code) = ''");
            });
        if ($period->isBounded()) {
            $missingCurrency->whereNotNull('business_date');
            $this->restrictDate($missingCurrency, 'business_date', $period);
        }
        $section['excluded_missing_currency_count'] = (int) $missingCurrency->count();

        $rows = $this->withCourierAggregates(
            (clone $base)
                ->whereNotNull('currency_code')
                ->whereRaw("TRIM(currency_code) <> ''"),
            false,
        )->get();

        $section['currencies'] = $this->courierCurrenciesFromRows($rows);

        return $section;
    }

    /**
     * @return array<string, mixed>
     */
    private function supplierSettlements(FinancialOverviewPeriod $period): array
    {
        $section = $this->unavailableSection(
            'Settlement date for invoices and outstanding balances. Confirmation date for cash paid.',
            'supplier_settlement_batches.settlement_date and supplier_payments.confirmed_at',
            'Invoiced amount is the persisted invoice payable total, produced from historical order item cost snapshots. This overview does not read the current product variant cost. Cash paid is the payment ledger (payments minus reversals) and is not inferred from delivery or from invoice generation. Outstanding is the payable total of invoices whose persisted payment status is UNPAID.',
        );

        if (! $this->relationIsReadable('supplier_settlement_invoices')
            || ! $this->relationIsReadable('supplier_settlement_batches')
            || ! $this->relationIsReadable('supplier_payments')) {
            $section['unavailable_reason'] = 'Supplier settlement invoices, batches, or payments are not available.';

            return $section;
        }

        $section['available'] = true;
        $section['batch_count'] = $this->batchCount('supplier_settlement_batches', $period);
        $section['currencies'] = $this->supplierCurrenciesFromRows(
            $this->supplierInvoiceAggregate($this->supplierInvoiceBase($period), false)->get(),
            $this->paymentAggregate($this->supplierPaymentBase($period), false)->get(),
        );

        return $section;
    }

    /**
     * @return array<string, mixed>
     */
    private function resellerSettlements(FinancialOverviewPeriod $period): array
    {
        $section = $this->unavailableSection(
            'Settlement date for generated invoices and outstanding balances. Confirmation date for cash paid.',
            'reseller_settlement_batches.settlement_date and reseller_payments.confirmed_at',
            'Generated amount is the persisted invoice net payable, after the settlement deductions, fees, and fines already stored on the invoice. It is not recalculated here. Cash paid comes only from payment and reversal rows. Internal invoice offsets stay inside the persisted outstanding balance and are not cash.',
        );

        if (! $this->relationIsReadable('reseller_settlement_invoices')
            || ! $this->relationIsReadable('reseller_settlement_batches')
            || ! $this->relationIsReadable('reseller_payments')) {
            $section['unavailable_reason'] = 'Reseller settlement invoices, batches, or payments are not available.';

            return $section;
        }

        $section['available'] = true;
        $section['batch_count'] = $this->batchCount('reseller_settlement_batches', $period);
        $section['currencies'] = $this->resellerCurrenciesFromRows(
            $this->resellerInvoiceAggregate($this->resellerInvoiceBase($period), false)->get(),
            $this->paymentAggregate($this->resellerPaymentBase($period), false)->get(),
        );

        return $section;
    }

    /**
     * @return array<string, mixed>
     */
    private function introducerBonuses(FinancialOverviewPeriod $period): array
    {
        $section = $this->unavailableSection(
            'Bonus month for batched amounts and outstanding balances. Paid-on date for cash.',
            'introducer_bonus_monthly_batches.period_year/period_month and introducer_bonus_payments.paid_on',
            'A monthly batch is included when that calendar month overlaps the selected dates. The full persisted batch total is used, because the batch is not stored as a daily amount. Cash paid is the payment row. A PAID batch status without a payment row is not treated as paid. Outstanding is the batch payable minus its payment when both use the same currency.',
        );

        if (! $this->relationIsReadable('introducer_bonus_monthly_batches')
            || ! $this->relationIsReadable('introducer_bonus_payments')) {
            $section['unavailable_reason'] = 'Introducer bonus batches or payments are not available.';

            return $section;
        }

        $section['available'] = true;

        $batches = DB::table('introducer_bonus_monthly_batches as batches')
            ->leftJoin('introducer_bonus_payments as payments', 'payments.batch_id', '=', 'batches.id')
            ->select([
                'batches.currency_code_snapshot',
                'batches.payable_total',
                'payments.amount as payment_amount',
                'payments.currency_code_snapshot as payment_currency',
            ]);
        $this->restrictBonusMonth($batches, $period);

        $rows = $batches->get();
        $section['batch_count'] = $rows->count();

        foreach ($rows as $row) {
            $currency = $this->currencyCode($row->currency_code_snapshot);
            if ($currency === null) {
                $section['excluded_missing_currency_count']++;

                continue;
            }

            $bucket = $section['currencies'][$currency] ?? $this->blankIntroducerCurrency();
            $payable = $this->normalizeMoney($row->payable_total);
            $bucket['batch_count']++;

            if ($payable === null) {
                $bucket['unreadable'] = true;
                $bucket['outstanding_reliable'] = false;
                $section['currencies'][$currency] = $bucket;

                continue;
            }

            $bucket['recorded'] = true;
            $bucket['batched_amount'] = $this->addMoney($bucket['batched_amount'], $payable);

            if ($row->payment_amount === null) {
                $bucket['outstanding_amount'] = $this->addMoney($bucket['outstanding_amount'], $payable);
            } else {
                $paymentCurrency = $this->currencyCode($row->payment_currency);
                $paymentAmount = $this->normalizeMoney($row->payment_amount);

                if ($paymentCurrency !== $currency || $paymentAmount === null) {
                    $bucket['outstanding_reliable'] = false;
                    $bucket['outstanding_amount'] = null;
                } elseif ($bucket['outstanding_reliable']) {
                    $bucket['outstanding_amount'] = $this->addMoney(
                        $bucket['outstanding_amount'],
                        bcsub($payable, $paymentAmount, DecimalAmount::SCALE),
                    );
                }
            }

            $section['currencies'][$currency] = $bucket;
        }

        foreach ($section['currencies'] as $currency => $bucket) {
            if (! $bucket['outstanding_reliable']) {
                $bucket['outstanding_amount'] = null;
            }
            if ($bucket['unreadable']) {
                $bucket['batched_amount'] = null;
                $bucket['outstanding_amount'] = null;
            }
            $section['currencies'][$currency] = $bucket;
        }

        $payments = DB::table('introducer_bonus_payments')
            ->whereNotNull('currency_code_snapshot')
            ->whereRaw("TRIM(currency_code_snapshot) <> ''");
        $this->restrictDate($payments, 'paid_on', $period);

        $paymentRows = $payments
            ->selectRaw('UPPER(TRIM(currency_code_snapshot)) as currency_code')
            ->selectRaw('COUNT(*) as row_count')
            ->selectRaw('CAST(SUM(amount) AS CHAR) as total')
            ->groupByRaw('UPPER(TRIM(currency_code_snapshot))')
            ->get();

        foreach ($paymentRows as $row) {
            $currency = $this->currencyCode($row->currency_code);
            if ($currency === null) {
                continue;
            }

            $bucket = $section['currencies'][$currency] ?? $this->blankIntroducerCurrency();
            $total = $this->normalizeMoney($row->total);
            $bucket['payment_count'] = (int) $row->row_count;
            $bucket['paid_amount'] = $total;
            $bucket['recorded'] = true;
            if ($total === null) {
                $bucket['unreadable'] = true;
            }
            $section['currencies'][$currency] = $bucket;
        }

        $section['currencies'] = $this->orderCurrencies($section['currencies'], $this->blankIntroducerCurrency(...));

        return $section;
    }

    /**
     * @return array<string, mixed>
     */
    private function companyExpenses(FinancialOverviewPeriod $period): array
    {
        $section = $this->unavailableSection(
            'Expense date',
            'company_expenses.expense_date',
            'Posted expenses only. Voided expenses stay on the ledger and are excluded. A correction is a separate posted expense and is included only when its own expense date is in range. Courier charges, settlements, bonuses, and bank-transfer fees are not read from this ledger.',
        );

        if (! $this->relationIsReadable('company_expenses')) {
            $section['unavailable_reason'] = 'The company expense ledger is not available, so posted expenses cannot be totaled.';

            return $section;
        }

        $section['available'] = true;

        $voided = DB::table('company_expenses')->where('status', CompanyExpenseStatus::VOIDED->value);
        $this->restrictDate($voided, 'expense_date', $period);
        $section['voided_count'] = (int) $voided->count();

        $posted = DB::table('company_expenses')
            ->where('status', CompanyExpenseStatus::POSTED->value)
            ->whereNotNull('currency_code')
            ->whereRaw("TRIM(currency_code) <> ''");
        $this->restrictDate($posted, 'expense_date', $period);

        $rows = $posted
            ->selectRaw('UPPER(TRIM(currency_code)) as currency_code')
            ->selectRaw('COUNT(*) as expense_count')
            ->selectRaw('CAST(SUM(amount) AS CHAR) as total')
            ->groupByRaw('UPPER(TRIM(currency_code))')
            ->get();

        foreach ($rows as $row) {
            $currency = $this->currencyCode($row->currency_code);
            if ($currency === null) {
                continue;
            }

            $count = (int) $row->expense_count;
            $total = $this->normalizeMoney($row->total);
            $section['currencies'][$currency] = [
                'recorded' => $count > 0,
                'posted_amount' => $count > 0 ? $total : null,
                'expense_count' => $count,
                'unreadable' => $count > 0 && $total === null,
            ];
        }

        $section['currencies'] = $this->orderCurrencies($section['currencies'], fn (): array => [
            'recorded' => false,
            'posted_amount' => null,
            'expense_count' => 0,
            'unreadable' => false,
        ]);

        return $section;
    }

    /**
     * @return array{calculable: bool, label: string, explanation: string}
     */
    private function netOperatingResult(): array
    {
        return [
            'calculable' => false,
            'label' => 'Not yet calculable',
            'explanation' => self::NET_OPERATING_RESULT_EXPLANATION,
        ];
    }

    /**
     * @param  array<string, mixed>  $anchors
     * @param  array<string, array<string, mixed>>  $summaries
     * @return array<string, mixed>
     */
    private function todayCourierCard(
        array $anchors,
        array $summaries,
        string $amountKey,
        string $omittedKey,
        string $dateBasis,
    ): array {
        return [
            'date_basis' => $dateBasis,
            'currencies' => $this->todayCurrencyRows($anchors, function (string $code, array $anchor) use ($summaries, $amountKey, $omittedKey): array {
                $unavailable = $this->blankTodayAmount($anchor);

                if (! $anchor['reliable']) {
                    $unavailable['unavailable'] = true;
                    $unavailable['reason'] = $anchor['reason'];

                    return $unavailable;
                }

                $section = $summaries[$anchor['date']]['courier'] ?? null;
                if (! is_array($section) || ! ($section['available'] ?? false)) {
                    $unavailable['unavailable'] = true;
                    $unavailable['reason'] = is_array($section)
                        ? ($section['unavailable_reason'] ?? 'Applied remittance is not available.')
                        : 'Applied remittance is not available.';

                    return $unavailable;
                }

                $bucket = $section['currencies'][$code] ?? $this->blankCourierCurrency();

                return [
                    'amount' => $bucket[$amountKey] ?? null,
                    'omitted_count' => (int) ($bucket[$omittedKey] ?? 0),
                    'applied_count' => (int) ($bucket['applied_count'] ?? 0),
                    'recorded' => (bool) ($bucket['recorded'] ?? false),
                    'unreadable' => (bool) ($bucket['unreadable'] ?? false),
                    'unavailable' => false,
                    'reason' => null,
                    'date' => $anchor['date'],
                    'timezone' => $anchor['timezone'],
                    'market_code' => $anchor['market_code'],
                ];
            }),
        ];
    }

    /**
     * @param  array<string, mixed>  $anchors
     * @param  array<string, array<string, mixed>>  $summaries
     * @return array<string, mixed>
     */
    private function todaySettlementCard(array $anchors, array $summaries, string $sectionKey, string $dateBasis): array
    {
        $blank = $sectionKey === 'supplier'
            ? $this->blankSupplierCurrency(...)
            : $this->blankResellerCurrency(...);

        return [
            'date_basis' => $dateBasis,
            'currencies' => $this->todayCurrencyRows($anchors, function (string $code, array $anchor) use ($summaries, $sectionKey, $blank): array {
                $empty = [
                    'paid_amount' => null,
                    'outstanding_amount' => null,
                    'recorded' => false,
                    'unreadable' => false,
                    'unavailable' => false,
                    'reason' => null,
                    'unrecognized_payment_status_count' => 0,
                    'date' => $anchor['date'],
                    'timezone' => $anchor['timezone'],
                    'market_code' => $anchor['market_code'],
                ];

                if (! $anchor['reliable']) {
                    $empty['unavailable'] = true;
                    $empty['reason'] = $anchor['reason'];
                    $empty['date'] = null;
                    $empty['timezone'] = null;

                    return $empty;
                }

                $section = $summaries[$anchor['date']][$sectionKey] ?? null;
                if (! is_array($section) || ! ($section['available'] ?? false)) {
                    $empty['unavailable'] = true;
                    $empty['reason'] = is_array($section)
                        ? ($section['unavailable_reason'] ?? 'Settlement records are not available.')
                        : 'Settlement records are not available.';

                    return $empty;
                }

                $bucket = $section['currencies'][$code] ?? $blank();
                $empty['paid_amount'] = $bucket['paid_amount'] ?? null;
                $empty['outstanding_amount'] = $bucket['outstanding_amount'] ?? null;
                $empty['recorded'] = (bool) ($bucket['recorded'] ?? false);
                $empty['unreadable'] = (bool) ($bucket['unreadable'] ?? false);
                $empty['unrecognized_payment_status_count'] = (int) ($bucket['unrecognized_payment_status_count'] ?? 0);

                return $empty;
            }),
        ];
    }

    /**
     * @param  array<string, mixed>  $anchors
     * @param  callable(string, array<string, mixed>): array<string, mixed>  $present
     * @return array<string, array<string, mixed>>
     */
    private function todayCurrencyRows(array $anchors, callable $present): array
    {
        $currencies = [];

        foreach ($anchors['currencies'] as $code => $anchor) {
            if (! is_array($anchor)) {
                continue;
            }

            $currencies[(string) $code] = $present((string) $code, $anchor);
        }

        return $currencies;
    }

    /**
     * @param  array<string, mixed>  $anchor
     * @return array<string, mixed>
     */
    private function blankTodayAmount(array $anchor): array
    {
        return [
            'amount' => null,
            'omitted_count' => 0,
            'applied_count' => 0,
            'recorded' => false,
            'unreadable' => false,
            'unavailable' => false,
            'reason' => null,
            'date' => $anchor['date'] ?? null,
            'timezone' => $anchor['timezone'] ?? null,
            'market_code' => $anchor['market_code'] ?? null,
        ];
    }

    /**
     * @return array{available: bool, unavailable_reason: ?string, currencies: array<string, array<string, mixed>>}
     */
    private function todayAnchors(): array
    {
        $result = [
            'available' => false,
            'unavailable_reason' => null,
            'currencies' => [],
        ];

        if (! $this->relationIsReadable('markets') || ! $this->relationIsReadable('currencies')) {
            $result['unavailable_reason'] = 'Markets or currencies are not available, so today’s business date cannot be resolved. No today totals are shown.';

            return $result;
        }

        $rows = DB::table('markets')
            ->join('currencies', 'currencies.id', '=', 'markets.currency_id')
            ->whereNull('markets.deleted_at')
            ->whereNull('currencies.deleted_at')
            ->whereNotNull('currencies.iso_code')
            ->whereRaw("TRIM(currencies.iso_code) <> ''")
            ->orderByDesc('markets.is_active')
            ->orderBy('markets.id')
            ->get([
                'markets.code as market_code',
                'markets.is_active',
                'currencies.iso_code as currency_code',
            ]);

        $grouped = [];

        foreach ($rows as $row) {
            $currency = $this->currencyCode($row->currency_code);
            $marketCode = strtolower(trim((string) $row->market_code));

            if ($currency === null || $marketCode === '') {
                continue;
            }

            $grouped[$currency][] = [
                'market_code' => $marketCode,
                'active' => (int) $row->is_active === 1,
            ];
        }

        foreach (['LKR', 'MYR'] as $code) {
            $result['currencies'][$code] = $this->anchorForCurrency($code, $grouped[$code] ?? []);
        }

        foreach ($grouped as $code => $markets) {
            if (isset($result['currencies'][$code])) {
                continue;
            }

            $active = array_values(array_filter(
                $markets,
                static fn (array $market): bool => $market['active'],
            ));

            if ($active === []) {
                continue;
            }

            $result['currencies'][$code] = $this->anchorForCurrency($code, $active);
        }

        $result['available'] = true;

        return $result;
    }

    /**
     * @param  list<array{market_code: string, active: bool}>  $markets
     * @return array<string, mixed>
     */
    private function anchorForCurrency(string $currency, array $markets): array
    {
        $unavailable = [
            'reliable' => false,
            'date' => null,
            'timezone' => null,
            'market_code' => null,
            'reason' => 'No market is stored for '.$currency.', so today’s total is not shown.',
        ];

        if ($markets === []) {
            return $unavailable;
        }

        $active = array_values(array_filter($markets, static fn (array $market): bool => $market['active']));
        $chosen = $active !== [] ? $active : $markets;
        $resolved = [];

        foreach ($chosen as $market) {
            try {
                $timezone = $this->businessDates->timezoneFor(new Market(['code' => $market['market_code']]));
            } catch (RuntimeException) {
                return [
                    'reliable' => false,
                    'date' => null,
                    'timezone' => null,
                    'market_code' => strtoupper($market['market_code']),
                    'reason' => 'No business timezone is configured for '.$currency.', so today’s total is not shown.',
                ];
            }

            $resolved[$timezone] = strtoupper($market['market_code']);
        }

        if (count($resolved) !== 1) {
            return [
                'reliable' => false,
                'date' => null,
                'timezone' => null,
                'market_code' => null,
                'reason' => $currency.' is used by markets in more than one timezone, so today’s total is not shown.',
            ];
        }

        $timezone = (string) array_key_first($resolved);

        return [
            'reliable' => true,
            'date' => CarbonImmutable::now('UTC')->timezone($timezone)->toDateString(),
            'timezone' => $timezone,
            'market_code' => $resolved[$timezone],
            'reason' => null,
        ];
    }

    /**
     * @return array{any: bool, courier: bool, supplier: bool, reseller: bool, reasons: list<string>}
     */
    private function dailySources(): array
    {
        $courier = $this->relationIsReadable('courier_remittance_applications');
        $supplier = $this->relationIsReadable('supplier_settlement_invoices')
            && $this->relationIsReadable('supplier_settlement_batches')
            && $this->relationIsReadable('supplier_payments');
        $reseller = $this->relationIsReadable('reseller_settlement_invoices')
            && $this->relationIsReadable('reseller_settlement_batches')
            && $this->relationIsReadable('reseller_payments');
        $reasons = [];

        if (! $courier) {
            $reasons[] = 'Applied courier remittance is not available, so income and courier charges are not shown.';
        }

        if (! $supplier) {
            $reasons[] = 'Supplier settlement invoices, batches, or payments are not available.';
        }

        if (! $reseller) {
            $reasons[] = 'Reseller settlement invoices, batches, or payments are not available.';
        }

        return [
            'any' => $courier || $supplier || $reseller,
            'courier' => $courier,
            'supplier' => $supplier,
            'reseller' => $reseller,
            'reasons' => $reasons,
        ];
    }

    /**
     * @param  array{courier: bool, supplier: bool, reseller: bool}  $sources
     */
    private function reportDateUnion(FinancialOverviewPeriod $period, array $sources): Builder
    {
        $queries = [];

        if ($sources['courier']) {
            $courier = DB::table('courier_remittance_applications')
                ->whereNotNull('business_date')
                ->whereNotNull('currency_code')
                ->whereRaw("TRIM(currency_code) <> ''")
                ->selectRaw('business_date as report_date');
            $this->restrictDate($courier, 'business_date', $period);
            $queries[] = $courier;
        }

        if ($sources['supplier']) {
            $payments = $this->supplierPaymentBase($period)
                ->whereNotNull('confirmed_at')
                ->selectRaw('DATE(confirmed_at) as report_date');
            $queries[] = $payments;
        }

        if ($sources['reseller']) {
            $payments = $this->resellerPaymentBase($period)
                ->whereNotNull('confirmed_at')
                ->selectRaw('DATE(confirmed_at) as report_date');
            $queries[] = $payments;
        }

        foreach ($this->extraDateQueries($period) as $query) {
            $queries[] = $query;
        }

        $union = array_shift($queries);

        foreach ($queries as $query) {
            $union->union($query);
        }

        return $union;
    }

    /**
     * @return list<string>
     */
    private function unavailableMetricReasons(): array
    {
        $labels = [
            FinancialOverviewMetricReader::SERVICE_CHARGE => 'Service charge (reseller earning records)',
            FinancialOverviewMetricReader::FINE => 'Fine charges (reseller debt records)',
            FinancialOverviewMetricReader::RETURN_CHARGE => 'Return charges (reseller debt records)',
        ];
        $reasons = [];

        foreach ($labels as $metric => $label) {
            foreach ([FinancialOverviewMetricReader::MODE_LATEST, FinancialOverviewMetricReader::MODE_NEXT] as $mode) {
                if (! $this->metrics->isAvailable($metric, $mode)) {
                    $reasons[] = $label.' is not available for '.($mode === FinancialOverviewMetricReader::MODE_NEXT ? 'Next Payment' : 'Latest Details').'.';
                }
            }
        }

        return $reasons;
    }

    /**
     * Dates from the sources added for the Financial Overview: earnings, debt
     * obligations, and generated supplier and reseller settlement batches.
     *
     * @return list<Builder>
     */
    private function extraDateQueries(FinancialOverviewPeriod $period): array
    {
        $queries = [];

        foreach ([
            FinancialOverviewMetricReader::SERVICE_CHARGE,
            FinancialOverviewMetricReader::FINE,
            FinancialOverviewMetricReader::RETURN_CHARGE,
            FinancialOverviewMetricReader::SUPPLIER,
            FinancialOverviewMetricReader::RESELLER,
        ] as $metric) {
            $query = $this->metrics->dateQuery($metric, $period);

            if ($query !== null) {
                $queries[] = $query;
            }
        }

        return $queries;
    }

    /**
     * Latest and next-payment buckets for every metric on the listed dates.
     * A date with no record for a metric stays empty (null), never 0.00.
     *
     * @param  list<string>  $dates
     * @return array<string, array<string, array<string, array<string, mixed>>>>
     */
    private function dailyMetrics(FinancialOverviewPeriod $period, array $dates): array
    {
        $result = [];

        foreach ($dates as $date) {
            $result[$date] = [];
        }

        foreach (FinancialOverviewMetricReader::METRICS as $metric) {
            foreach ([FinancialOverviewMetricReader::MODE_LATEST, FinancialOverviewMetricReader::MODE_NEXT] as $mode) {
                $available = $this->metrics->isAvailable($metric, $mode);
                $figures = $available ? $this->metrics->dailyFigures($metric, $mode, $period, $dates) : [];

                foreach ($dates as $date) {
                    $currencies = [];

                    if ($available) {
                        foreach (['LKR', 'MYR'] as $code) {
                            $currencies[$code] = $figures[$date][$code] ?? $this->noRecordBucket($date);
                        }

                        foreach ($figures[$date] ?? [] as $code => $bucket) {
                            $currencies[$code] ??= $bucket;
                        }
                    }

                    $result[$date][$metric][$mode] = ['available' => $available, 'currencies' => $currencies];
                }
            }
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function noRecordBucket(string $date): array
    {
        $bucket = $this->unavailableBucket('');
        $bucket['unavailable'] = false;
        $bucket['reason'] = null;
        $bucket['date'] = $date;

        return $bucket;
    }

    /**
     * @param  array{courier: bool, supplier: bool, reseller: bool}  $sources
     * @return list<string>
     */
    private function dailyNotices(FinancialOverviewPeriod $period, array $sources): array
    {
        $notices = [];

        if (! $sources['courier']) {
            return $notices;
        }

        $missingCurrency = DB::table('courier_remittance_applications')
            ->where(function (Builder $query): void {
                $query->whereNull('currency_code')
                    ->orWhereRaw("TRIM(currency_code) = ''");
            });

        if ($period->isBounded()) {
            $missingCurrency->whereNotNull('business_date');
            $this->restrictDate($missingCurrency, 'business_date', $period);
        }

        $missingCurrencyCount = (int) $missingCurrency->count();

        if ($missingCurrencyCount > 0) {
            $notices[] = $missingCurrencyCount.' applied remittances have no currency and are not added to LKR or MYR.';
        }

        $missingDateCount = $this->countWhere(
            'courier_remittance_applications',
            fn (Builder $query) => $query->whereNull('business_date'),
        );

        if ($period->isBounded() && $missingDateCount > 0) {
            $notices[] = $missingDateCount.' applied remittances have no business date and are excluded while a date filter is set.';
        }

        if (! $period->isBounded() && $missingDateCount > 0) {
            $notices[] = $missingDateCount.' applied remittances have no business date and are not listed on a day.';
        }

        return $notices;
    }

    /**
     * @param  list<string>  $dates
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function courierByDate(FinancialOverviewPeriod $period, array $dates): array
    {
        $grouped = [];

        if ($dates !== []) {
            $query = DB::table('courier_remittance_applications')
                ->whereNotNull('business_date')
                ->whereNotNull('currency_code')
                ->whereRaw("TRIM(currency_code) <> ''")
                ->whereIn('business_date', $dates);
            $this->restrictDate($query, 'business_date', $period);
            $grouped = $this->rowsByReportDate($this->withCourierAggregates($query, true)->get());
        }

        $byDate = [];

        foreach ($dates as $date) {
            $byDate[$date] = $this->courierCurrenciesFromRows($grouped[$date] ?? []);
        }

        return $byDate;
    }

    /**
     * @param  list<string>  $dates
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function supplierByDate(FinancialOverviewPeriod $period, array $dates): array
    {
        return $this->settlementByDate(
            $dates,
            fn (): Builder => $this->supplierInvoiceAggregate(
                $this->supplierInvoiceBase($period)->whereIn('batches.settlement_date', $dates),
                true,
            ),
            fn (): Builder => $this->datedPaymentAggregate($this->supplierPaymentBase($period), $dates),
            $this->supplierCurrenciesFromRows(...),
        );
    }

    /**
     * @param  list<string>  $dates
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function resellerByDate(FinancialOverviewPeriod $period, array $dates): array
    {
        return $this->settlementByDate(
            $dates,
            fn (): Builder => $this->resellerInvoiceAggregate(
                $this->resellerInvoiceBase($period)->whereIn('batches.settlement_date', $dates),
                true,
            ),
            fn (): Builder => $this->datedPaymentAggregate($this->resellerPaymentBase($period), $dates),
            $this->resellerCurrenciesFromRows(...),
        );
    }

    /**
     * @param  list<string>  $dates
     * @param  callable(): Builder  $invoices
     * @param  callable(): Builder  $payments
     * @param  callable(iterable<int, object>, iterable<int, object>): array<string, array<string, mixed>>  $currencies
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function settlementByDate(array $dates, callable $invoices, callable $payments, callable $currencies): array
    {
        $invoiceGroups = [];
        $paymentGroups = [];

        if ($dates !== []) {
            $invoiceGroups = $this->rowsByReportDate($invoices()->get());
            $paymentGroups = $this->rowsByReportDate($payments()->get());
        }

        $byDate = [];

        foreach ($dates as $date) {
            $byDate[$date] = $currencies($invoiceGroups[$date] ?? [], $paymentGroups[$date] ?? []);
        }

        return $byDate;
    }

    private function withCourierAggregates(Builder $query, bool $byDate): Builder
    {
        if ($byDate) {
            $query->selectRaw('business_date as report_date');
        }

        $query->selectRaw('UPPER(TRIM(currency_code)) as currency_code')
            ->selectRaw('COUNT(*) as applied_count')
            ->selectRaw('SUM(CASE WHEN gross_remittance_amount IS NULL THEN 1 ELSE 0 END) as gross_omitted_count')
            ->selectRaw('CAST(SUM(gross_remittance_amount) AS CHAR) as gross_amount')
            ->selectRaw('SUM(CASE WHEN courier_charge_amount IS NULL THEN 1 ELSE 0 END) as charges_omitted_count')
            ->selectRaw('CAST(SUM(courier_charge_amount) AS CHAR) as charges_amount')
            ->selectRaw('SUM(CASE WHEN net_remittance_amount IS NULL THEN 1 ELSE 0 END) as net_omitted_count')
            ->selectRaw('CAST(SUM(net_remittance_amount) AS CHAR) as net_amount')
            ->groupByRaw('UPPER(TRIM(currency_code))');

        if ($byDate) {
            $query->groupBy('business_date');
        }

        return $query;
    }

    /**
     * @param  iterable<int, object>  $rows
     * @return array<string, array<string, mixed>>
     */
    private function courierCurrenciesFromRows(iterable $rows): array
    {
        $currencies = [];

        foreach ($rows as $row) {
            $currency = $this->currencyCode($row->currency_code);
            if ($currency === null) {
                continue;
            }

            $appliedCount = (int) $row->applied_count;
            $grossOmitted = (int) $row->gross_omitted_count;
            $chargesOmitted = (int) $row->charges_omitted_count;
            $netOmitted = (int) $row->net_omitted_count;
            $gross = $this->componentTotal($row->gross_amount, $appliedCount, $grossOmitted);
            $charges = $this->componentTotal($row->charges_amount, $appliedCount, $chargesOmitted);
            $net = $this->componentTotal($row->net_amount, $appliedCount, $netOmitted);

            if ($gross === false || $charges === false || $net === false) {
                $currencies[$currency] = $this->blankCourierCurrency(true);

                continue;
            }

            $currencies[$currency] = [
                'recorded' => $appliedCount > 0,
                'applied_count' => $appliedCount,
                'gross_amount' => $gross,
                'gross_omitted_count' => $grossOmitted,
                'charges_amount' => $charges,
                'charges_omitted_count' => $chargesOmitted,
                'net_amount' => $net,
                'net_omitted_count' => $netOmitted,
                'unreadable' => false,
            ];
        }

        return $this->orderCurrencies($currencies, fn (): array => $this->blankCourierCurrency());
    }

    private function supplierInvoiceBase(FinancialOverviewPeriod $period): Builder
    {
        $invoices = DB::table('supplier_settlement_invoices as invoices')
            ->join('supplier_settlement_batches as batches', 'batches.id', '=', 'invoices.batch_id')
            ->where('invoices.instruction_status', '!=', SupplierSettlementInvoice::INSTRUCTION_STATUS_VOIDED)
            ->whereNull('batches.voided_at')
            ->whereNotNull('invoices.currency_code_snapshot')
            ->whereRaw("TRIM(invoices.currency_code_snapshot) <> ''");
        $this->restrictDate($invoices, 'batches.settlement_date', $period);

        return $invoices;
    }

    private function supplierPaymentBase(FinancialOverviewPeriod $period): Builder
    {
        $payments = DB::table('supplier_payments')
            ->whereNotNull('currency_code_snapshot')
            ->whereRaw("TRIM(currency_code_snapshot) <> ''");
        $this->restrictDate($payments, 'confirmed_at', $period);

        return $payments;
    }

    private function supplierInvoiceAggregate(Builder $query, bool $byDate): Builder
    {
        if ($byDate) {
            $query->selectRaw('batches.settlement_date as report_date');
        }

        $query->selectRaw('UPPER(TRIM(invoices.currency_code_snapshot)) as currency_code')
            ->selectRaw('COUNT(*) as invoice_count')
            ->selectRaw('CAST(SUM(invoices.payable_total) AS CHAR) as invoiced_amount')
            ->selectRaw(
                'SUM(CASE WHEN invoices.payment_status = ? THEN 1 ELSE 0 END) as unpaid_count',
                [SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID],
            )
            ->selectRaw(
                'CAST(SUM(CASE WHEN invoices.payment_status = ? THEN invoices.payable_total ELSE 0 END) AS CHAR) as outstanding_amount',
                [SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID],
            )
            ->selectRaw(
                'SUM(CASE WHEN invoices.payment_status NOT IN (?, ?) THEN 1 ELSE 0 END) as unrecognized_count',
                [SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID, SupplierSettlementInvoice::PAYMENT_STATUS_PAID],
            )
            ->groupByRaw('UPPER(TRIM(invoices.currency_code_snapshot))');

        if ($byDate) {
            $query->groupBy('batches.settlement_date');
        }

        return $query;
    }

    /**
     * @param  iterable<int, object>  $invoiceRows
     * @param  iterable<int, object>  $paymentRows
     * @return array<string, array<string, mixed>>
     */
    private function supplierCurrenciesFromRows(iterable $invoiceRows, iterable $paymentRows): array
    {
        $currencies = [];

        foreach ($invoiceRows as $row) {
            $currency = $this->currencyCode($row->currency_code);
            if ($currency === null) {
                continue;
            }

            $invoiceCount = (int) $row->invoice_count;
            $invoiced = $this->normalizeMoney($row->invoiced_amount);
            $unrecognized = (int) $row->unrecognized_count;
            $outstanding = $unrecognized > 0 ? null : $this->normalizeMoney($row->outstanding_amount);

            $currencies[$currency] = array_merge($this->blankSupplierCurrency(), [
                'recorded' => true,
                'invoiced_amount' => $invoiced,
                'invoice_count' => $invoiceCount,
                'outstanding_amount' => $invoiceCount > 0 && $invoiced !== null ? $outstanding : null,
                'unpaid_invoice_count' => (int) $row->unpaid_count,
                'unrecognized_payment_status_count' => $unrecognized,
                'unreadable' => $invoiced === null,
            ]);
        }

        $this->applyCashLedger($currencies, $paymentRows, $this->blankSupplierCurrency(...));

        return $this->orderCurrencies($currencies, $this->blankSupplierCurrency(...));
    }

    private function resellerInvoiceBase(FinancialOverviewPeriod $period): Builder
    {
        $invoices = DB::table('reseller_settlement_invoices as invoices')
            ->join('reseller_settlement_batches as batches', 'batches.id', '=', 'invoices.batch_id')
            ->where('invoices.instruction_status', '!=', ResellerSettlementInvoice::INSTRUCTION_STATUS_VOIDED)
            ->whereNull('batches.voided_at')
            ->whereNotNull('invoices.currency_code_snapshot')
            ->whereRaw("TRIM(invoices.currency_code_snapshot) <> ''");
        $this->restrictDate($invoices, 'batches.settlement_date', $period);

        return $invoices;
    }

    private function resellerPaymentBase(FinancialOverviewPeriod $period): Builder
    {
        $payments = DB::table('reseller_payments')
            ->whereNotNull('currency_code_snapshot')
            ->whereRaw("TRIM(currency_code_snapshot) <> ''");
        $this->restrictDate($payments, 'confirmed_at', $period);

        return $payments;
    }

    private function resellerInvoiceAggregate(Builder $query, bool $byDate): Builder
    {
        if ($byDate) {
            $query->selectRaw('batches.settlement_date as report_date');
        }

        $query->selectRaw('UPPER(TRIM(invoices.currency_code_snapshot)) as currency_code')
            ->selectRaw('COUNT(*) as invoice_count')
            ->selectRaw('CAST(SUM(invoices.net_payable) AS CHAR) as generated_amount')
            ->selectRaw('CAST(SUM(invoices.outstanding_balance) AS CHAR) as outstanding_amount')
            ->groupByRaw('UPPER(TRIM(invoices.currency_code_snapshot))');

        if ($byDate) {
            $query->groupBy('batches.settlement_date');
        }

        return $query;
    }

    /**
     * @param  iterable<int, object>  $invoiceRows
     * @param  iterable<int, object>  $paymentRows
     * @return array<string, array<string, mixed>>
     */
    private function resellerCurrenciesFromRows(iterable $invoiceRows, iterable $paymentRows): array
    {
        $currencies = [];

        foreach ($invoiceRows as $row) {
            $currency = $this->currencyCode($row->currency_code);
            if ($currency === null) {
                continue;
            }

            $invoiceCount = (int) $row->invoice_count;
            $generated = $this->normalizeMoney($row->generated_amount);
            $outstanding = $this->normalizeMoney($row->outstanding_amount);

            $currencies[$currency] = array_merge($this->blankResellerCurrency(), [
                'recorded' => $invoiceCount > 0,
                'generated_amount' => $invoiceCount > 0 ? $generated : null,
                'outstanding_amount' => $invoiceCount > 0 ? $outstanding : null,
                'invoice_count' => $invoiceCount,
                'unreadable' => $invoiceCount > 0 && ($generated === null || $outstanding === null),
            ]);
        }

        $this->applyCashLedger($currencies, $paymentRows, $this->blankResellerCurrency(...));

        return $this->orderCurrencies($currencies, $this->blankResellerCurrency(...));
    }

    /**
     * @param  list<string>  $dates
     */
    private function datedPaymentAggregate(Builder $query, array $dates): Builder
    {
        $placeholders = implode(', ', array_fill(0, count($dates), '?'));

        return $this->paymentAggregate(
            $query->whereNotNull('confirmed_at')->whereRaw('DATE(confirmed_at) IN ('.$placeholders.')', $dates),
            true,
        );
    }

    private function paymentAggregate(Builder $query, bool $byDate): Builder
    {
        if ($byDate) {
            $query->selectRaw('DATE(confirmed_at) as report_date');
        }

        $query->selectRaw('UPPER(TRIM(currency_code_snapshot)) as currency_code')
            ->selectRaw('entry_type')
            ->selectRaw('COUNT(*) as row_count')
            ->selectRaw('CAST(SUM(amount) AS CHAR) as total')
            ->groupByRaw('UPPER(TRIM(currency_code_snapshot)), entry_type');

        if ($byDate) {
            $query->groupByRaw('DATE(confirmed_at)');
        }

        return $query;
    }

    /**
     * @param  iterable<int, object>  $rows
     * @return array<string, list<object>>
     */
    private function rowsByReportDate(iterable $rows): array
    {
        $grouped = [];

        foreach ($rows as $row) {
            $date = $this->reportDate($row->report_date ?? null);
            if ($date === null) {
                continue;
            }

            $grouped[$date][] = $row;
        }

        return $grouped;
    }

    private function reportDate(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $date = substr(trim((string) $value), 0, 10);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : null;
    }

    /**
     * @param  Collection<int, object>  $paymentRows
     * @param  callable(): array<string, mixed>  $blank
     * @param  array<string, array<string, mixed>>  $currencies
     */
    private function applyCashLedger(array &$currencies, $paymentRows, callable $blank): void
    {
        $grouped = [];

        foreach ($paymentRows as $row) {
            $currency = $this->currencyCode($row->currency_code);
            if ($currency === null) {
                continue;
            }

            $grouped[$currency][] = $row;
        }

        foreach ($grouped as $currency => $rows) {
            $bucket = $currencies[$currency] ?? $blank();
            $payments = '0.00';
            $reversals = '0.00';
            $paymentCount = 0;
            $reversalCount = 0;
            $unknown = 0;
            $unreadable = false;
            $hasRow = false;

            foreach ($rows as $row) {
                $hasRow = true;
                $total = $this->normalizeMoney($row->total);
                if ($total === null) {
                    $unreadable = true;

                    continue;
                }

                if ($row->entry_type === SupplierPayment::ENTRY_TYPE_PAYMENT
                    || $row->entry_type === ResellerPayment::ENTRY_TYPE_PAYMENT) {
                    $payments = bcadd($payments, $total, DecimalAmount::SCALE);
                    $paymentCount += (int) $row->row_count;
                } elseif ($row->entry_type === SupplierPayment::ENTRY_TYPE_REVERSAL
                    || $row->entry_type === ResellerPayment::ENTRY_TYPE_REVERSAL) {
                    $reversals = bcadd($reversals, $total, DecimalAmount::SCALE);
                    $reversalCount += (int) $row->row_count;
                } else {
                    $unknown += (int) $row->row_count;
                }
            }

            $bucket['payment_count'] = $paymentCount;
            $bucket['reversal_count'] = $reversalCount;
            $bucket['unrecognized_entry_count'] = $unknown;

            if ($hasRow) {
                $bucket['recorded'] = true;
                $bucket['paid_amount'] = ($unreadable || $unknown > 0)
                    ? null
                    : $this->normalizeSigned(bcsub($payments, $reversals, DecimalAmount::SCALE));
                $bucket['unreadable'] = ($bucket['unreadable'] ?? false) || $unreadable || $unknown > 0;
            }

            $currencies[$currency] = $bucket;
        }
    }

    private function batchCount(string $table, FinancialOverviewPeriod $period): int
    {
        $query = DB::table($table)->whereNull('voided_at');
        $this->restrictDate($query, 'settlement_date', $period);

        return (int) $query->count();
    }

    private function restrictDate(Builder $query, string $column, FinancialOverviewPeriod $period): void
    {
        if ($period->from !== null) {
            $query->whereDate($column, '>=', $period->from);
        }

        if ($period->to !== null) {
            $query->whereDate($column, '<=', $period->to);
        }
    }

    private function restrictBonusMonth(Builder $query, FinancialOverviewPeriod $period): void
    {
        if ($period->from !== null) {
            $query->whereRaw(
                "LAST_DAY(STR_TO_DATE(CONCAT(batches.period_year, '-', batches.period_month, '-01'), '%Y-%c-%d')) >= ?",
                [$period->from],
            );
        }

        if ($period->to !== null) {
            $query->whereRaw(
                "STR_TO_DATE(CONCAT(batches.period_year, '-', batches.period_month, '-01'), '%Y-%c-%d') <= ?",
                [$period->to],
            );
        }
    }

    /**
     * @param  callable(Builder): void  $restrict
     */
    private function countWhere(string $table, callable $restrict): int
    {
        $query = DB::table($table);
        $restrict($query);

        return (int) $query->count();
    }

    /**
     * A component total is null when every stored value is null.
     * False means a stored value could not be read and must not be shown.
     */
    private function componentTotal(mixed $amount, int $appliedCount, int $omittedCount): string|null|false
    {
        if ($appliedCount === 0 || $omittedCount === $appliedCount) {
            return null;
        }

        $normalized = $this->normalizeMoney($amount);

        return $normalized === null ? false : $normalized;
    }

    private function addMoney(?string $left, string $right): string
    {
        if ($left === null) {
            return $this->normalizeSigned($right) ?? $right;
        }

        return $this->normalizeSigned(bcadd($left, $right, DecimalAmount::SCALE)) ?? bcadd($left, $right, DecimalAmount::SCALE);
    }

    private function normalizeMoney(mixed $amount): ?string
    {
        if ($amount === null || is_float($amount) || is_bool($amount)) {
            return null;
        }

        if (is_int($amount)) {
            $amount = (string) $amount;
        }

        if (! is_string($amount)) {
            return null;
        }

        $trimmed = trim($amount);
        if ($trimmed === '' || preg_match('/^-?\d+(\.\d+)?$/', $trimmed) !== 1) {
            return null;
        }

        return $this->normalizeSigned($trimmed);
    }

    private function normalizeSigned(string $amount): ?string
    {
        if (! function_exists('bcadd') || ! function_exists('bcsub') || ! function_exists('bccomp')) {
            throw new RuntimeException('The bcmath extension is required for financial overview totals.');
        }

        $negative = str_starts_with($amount, '-');
        $absolute = $negative ? substr($amount, 1) : $amount;
        $normalized = bcadd($absolute, '0', DecimalAmount::SCALE);

        if (bccomp($normalized, '0.00', DecimalAmount::SCALE) === 0) {
            return '0.00';
        }

        return $negative ? '-'.$normalized : $normalized;
    }

    private function currencyCode(mixed $code): ?string
    {
        if (! is_string($code) && ! is_numeric($code)) {
            return null;
        }

        $normalized = strtoupper(trim((string) $code));

        return $normalized === '' ? null : $normalized;
    }

    private function relationIsReadable(string $table): bool
    {
        try {
            DB::select('select 1 as present from `'.$table.'` limit 1');

            return true;
        } catch (QueryException $exception) {
            $sqlState = (string) ($exception->errorInfo[0] ?? '');
            $driverCode = (int) ($exception->errorInfo[1] ?? 0);

            if ($driverCode === 1146 || $sqlState === '42S02' || str_contains($exception->getMessage(), 'no such table')) {
                return false;
            }

            throw $exception;
        }
    }

    /**
     * @param  callable(): array<string, mixed>  $blank
     * @param  array<string, array<string, mixed>>  $currencies
     * @return array<string, array<string, mixed>>
     */
    private function orderCurrencies(array $currencies, callable $blank): array
    {
        foreach (['LKR', 'MYR'] as $code) {
            $currencies[$code] ??= $blank();
        }

        $ordered = [];
        foreach (['LKR', 'MYR'] as $code) {
            $ordered[$code] = $currencies[$code];
            unset($currencies[$code]);
        }

        ksort($currencies);

        return $ordered + $currencies;
    }

    /**
     * @return array<string, mixed>
     */
    private function unavailableSection(string $dateLabel, string $dateField, string $meaning): array
    {
        return [
            'available' => false,
            'unavailable_reason' => null,
            'date_label' => $dateLabel,
            'date_field' => $dateField,
            'meaning' => $meaning,
            'currencies' => [],
            'batch_count' => 0,
            'voided_count' => 0,
            'excluded_missing_currency_count' => 0,
            'excluded_missing_business_date_count' => 0,
            'included_missing_business_date_count' => 0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function blankCourierCurrency(bool $unreadable = false): array
    {
        return [
            'recorded' => false,
            'applied_count' => 0,
            'gross_amount' => null,
            'gross_omitted_count' => 0,
            'charges_amount' => null,
            'charges_omitted_count' => 0,
            'net_amount' => null,
            'net_omitted_count' => 0,
            'unreadable' => $unreadable,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function blankSupplierCurrency(): array
    {
        return [
            'recorded' => false,
            'invoiced_amount' => null,
            'invoice_count' => 0,
            'paid_amount' => null,
            'payment_count' => 0,
            'reversal_count' => 0,
            'outstanding_amount' => null,
            'unpaid_invoice_count' => 0,
            'unrecognized_payment_status_count' => 0,
            'unrecognized_entry_count' => 0,
            'unreadable' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function blankResellerCurrency(): array
    {
        return [
            'recorded' => false,
            'generated_amount' => null,
            'invoice_count' => 0,
            'paid_amount' => null,
            'payment_count' => 0,
            'reversal_count' => 0,
            'outstanding_amount' => null,
            'unrecognized_entry_count' => 0,
            'unreadable' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function blankIntroducerCurrency(): array
    {
        return [
            'recorded' => false,
            'batched_amount' => null,
            'batch_count' => 0,
            'paid_amount' => null,
            'payment_count' => 0,
            'outstanding_amount' => null,
            'outstanding_reliable' => true,
            'unreadable' => false,
        ];
    }
}
