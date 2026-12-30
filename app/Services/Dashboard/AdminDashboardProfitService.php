<?php

namespace App\Services\Dashboard;

use Carbon\CarbonImmutable;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\ResellerPayment;
use Feeder\Core\Models\ResellerSettlementInvoice;
use Feeder\Core\Models\SupplierPayment;
use Feeder\Core\Models\SupplierSettlementInvoice;
use Feeder\Core\Services\Finance\FinancialOverviewIncomeAmount;
use Feeder\Core\Support\DecimalAmount;
use Feeder\Core\Support\MarketBusinessDateResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * System-wide Admin dashboard Profit chart.
 *
 * Remaining profit = revenue - reseller payments - supplier payments - introducer payments.
 *
 * Revenue follows the income basis of FinancialDailySummaryUpdater: COD gross
 * remittance, or the single approved bank transfer, less the courier charge.
 * Service charge is not used as revenue because reseller net payable already
 * excludes it, together with the supplier cost and courier charge.
 *
 * Settlements are deducted only when paid, from the payment ledgers and on their
 * payment date. Reversals add the money back on the reversal date. Invoices and
 * settlement lines are never read as amounts, so nothing is deducted twice.
 *
 * Each source is aggregated separately, so no join can multiply an amount.
 * Currencies are never added together.
 */
class AdminDashboardProfitService
{
    public const PERMISSION_VIEW = 'finance.overview.view';

    public const PERIOD_LAST_DAY = 'last_day';

    public const PERIOD_LAST_WEEK = 'last_week';

    public const PERIOD_LAST_MONTH = 'last_month';

    public const PERIOD_LAST_YEAR = 'last_year';

    public const PERIOD_ALL_TIME = 'all_time';

    public const DEFAULT_PERIOD = self::PERIOD_LAST_MONTH;

    /**
     * @var array<string, string>
     */
    public const PERIOD_LABELS = [
        self::PERIOD_LAST_DAY => 'Last Day',
        self::PERIOD_LAST_WEEK => 'Last Week',
        self::PERIOD_LAST_MONTH => 'Last Month',
        self::PERIOD_LAST_YEAR => 'Last Year',
        self::PERIOD_ALL_TIME => 'All Time',
    ];

    private const REVENUE = 'revenue';

    private const RESELLER_PAID = 'reseller_paid';

    private const SUPPLIER_PAID = 'supplier_paid';

    private const INTRODUCER_PAID = 'introducer_paid';

    private const ALL_TIME_MONTHLY_BUCKET_LIMIT = 36;

    public function __construct(
        private readonly MarketBusinessDateResolver $businessDates,
    ) {}

    /**
     * Amounts are decimal strings. omitted_remittances counts remittances left out
     * because their amount, currency or date is not recorded.
     *
     * @return array{
     *     period: string,
     *     period_label: string,
     *     interval: string,
     *     timezone: string,
     *     labels: list<string>,
     *     series: list<array{
     *         currency_code: string,
     *         profit: list<string>,
     *         total: string,
     *         revenue: string,
     *         reseller_paid: string,
     *         supplier_paid: string,
     *         introducer_paid: string,
     *         total_label: string
     *     }>,
     *     omitted_remittances: int,
     *     has_data: bool
     * }
     */
    public function chart(string $period = self::DEFAULT_PERIOD): array
    {
        if (! isset(self::PERIOD_LABELS[$period])) {
            $period = self::DEFAULT_PERIOD;
        }

        $timezone = (string) config('app.timezone', 'UTC');
        $today = CarbonImmutable::now($timezone)->startOfDay();
        [$start, $end] = $this->range($period, $today);

        $remittances = $this->remittanceEntries($start, $end, $timezone);
        $entries = [
            ...$remittances['entries'],
            ...$this->settlementPaymentEntries(
                self::RESELLER_PAID,
                'reseller',
                ResellerPayment::ENTRY_TYPE_PAYMENT,
                ResellerPayment::ENTRY_TYPE_REVERSAL,
                ResellerSettlementInvoice::INSTRUCTION_STATUS_VOIDED,
                $start,
                $end,
            ),
            ...$this->settlementPaymentEntries(
                self::SUPPLIER_PAID,
                'supplier',
                SupplierPayment::ENTRY_TYPE_PAYMENT,
                SupplierPayment::ENTRY_TYPE_REVERSAL,
                SupplierSettlementInvoice::INSTRUCTION_STATUS_VOIDED,
                $start,
                $end,
            ),
            ...$this->introducerPaymentEntries($start, $end),
        ];

        if ($start === null || $end === null) {
            [$start, $end] = $this->allTimeRange($entries, $today, $timezone);
        }

        $interval = $this->interval($period, $start, $end);
        $buckets = $this->buckets($period, $interval, $start, $end);

        return [
            'period' => $period,
            'period_label' => self::PERIOD_LABELS[$period],
            'interval' => $interval,
            'timezone' => $timezone,
            'labels' => array_values($buckets),
            'series' => $this->series($entries, array_keys($buckets), $interval),
            'omitted_remittances' => $remittances['omitted'],
            'has_data' => $entries !== [],
        ];
    }

    /**
     * Previous completed calendar period, end exclusive. All Time is unbounded.
     *
     * @return array{0: CarbonImmutable|null, 1: CarbonImmutable|null}
     */
    private function range(string $period, CarbonImmutable $today): array
    {
        $week = $today->startOfWeek(CarbonImmutable::MONDAY);
        $month = $today->startOfMonth();
        $year = $today->startOfYear();

        return match ($period) {
            self::PERIOD_LAST_DAY => [$today->subDay(), $today],
            self::PERIOD_LAST_WEEK => [$week->subWeek(), $week],
            self::PERIOD_LAST_YEAR => [$year->subYear(), $year],
            self::PERIOD_ALL_TIME => [null, null],
            default => [$month->subMonth(), $month],
        };
    }

    /**
     * @param  list<array{date: string, currency: string, component: string, amount: string}>  $entries
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function allTimeRange(array $entries, CarbonImmutable $today, string $timezone): array
    {
        $dates = [...array_column($entries, 'date'), $today->toDateString()];

        return [
            CarbonImmutable::parse(min($dates), $timezone)->startOfMonth(),
            CarbonImmutable::parse(max($dates), $timezone)->startOfMonth()->addMonth(),
        ];
    }

    private function interval(string $period, CarbonImmutable $start, CarbonImmutable $end): string
    {
        if ($period === self::PERIOD_LAST_YEAR) {
            return 'month';
        }

        if ($period !== self::PERIOD_ALL_TIME) {
            return 'day';
        }

        $months = (($end->year - $start->year) * 12) + ($end->month - $start->month);

        return $months > self::ALL_TIME_MONTHLY_BUCKET_LIMIT ? 'year' : 'month';
    }

    /**
     * Every bucket in the range, so periods without records are drawn as zero.
     *
     * @return array<string, string> label by bucket key
     */
    private function buckets(string $period, string $interval, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $labelFormat = match (true) {
            $interval === 'year' => 'Y',
            $interval === 'month' => 'M Y',
            $period === self::PERIOD_LAST_WEEK => 'D d',
            default => 'd M',
        };
        $buckets = [];
        $cursor = $interval === 'year' ? $start->startOfYear() : $start;

        while ($cursor->lt($end)) {
            // The prefix keeps yearly keys from becoming integer array keys.
            $buckets['b'.$this->bucketKey($cursor->toDateString(), $interval)] = $cursor->format($labelFormat);
            $cursor = match ($interval) {
                'year' => $cursor->addYear(),
                'month' => $cursor->addMonth(),
                default => $cursor->addDay(),
            };
        }

        return $buckets;
    }

    private function bucketKey(string $date, string $interval): string
    {
        return substr($date, 0, match ($interval) {
            'year' => 4,
            'month' => 7,
            default => 10,
        });
    }

    /**
     * @param  list<array{date: string, currency: string, component: string, amount: string}>  $entries
     * @param  list<string>  $bucketKeys
     * @return list<array<string, mixed>>
     */
    private function series(array $entries, array $bucketKeys, string $interval): array
    {
        $zero = '0.00';
        $byCurrency = [];

        foreach ($entries as $entry) {
            $byCurrency[$entry['currency']] ??= [
                'profit' => array_fill_keys($bucketKeys, $zero),
                'totals' => array_fill_keys(
                    ['total', self::REVENUE, self::RESELLER_PAID, self::SUPPLIER_PAID, self::INTRODUCER_PAID],
                    $zero,
                ),
            ];
            $figures = &$byCurrency[$entry['currency']];
            $key = 'b'.$this->bucketKey($entry['date'], $interval);
            $component = $entry['component'];
            $signed = $component === self::REVENUE
                ? $entry['amount']
                : bcsub($zero, $entry['amount'], DecimalAmount::SCALE);

            $figures['profit'][$key] = bcadd($figures['profit'][$key], $signed, DecimalAmount::SCALE);
            $figures['totals']['total'] = bcadd($figures['totals']['total'], $signed, DecimalAmount::SCALE);
            $figures['totals'][$component] = bcadd($figures['totals'][$component], $entry['amount'], DecimalAmount::SCALE);
            unset($figures);
        }

        ksort($byCurrency);
        $series = [];

        foreach ($byCurrency as $currency => $figures) {
            $series[] = [
                'currency_code' => (string) $currency,
                'profit' => array_values($figures['profit']),
                ...$figures['totals'],
                'total_label' => $currency.' '.DecimalAmount::formatSigned($figures['totals']['total']),
            ];
        }

        return $series;
    }

    /**
     * Remittance rows are unique per order. The orders join is one-to-one and only
     * supplies the market and the currency when the remittance has none.
     *
     * @return array{entries: list<array{date: string, currency: string, component: string, amount: string}>, omitted: int}
     */
    private function remittanceEntries(?CarbonImmutable $start, ?CarbonImmutable $end, string $timezone): array
    {
        $revenue = '('.FinancialOverviewIncomeAmount::sqlExpression().' - src.courier_charge_amount)';
        $currency = "UPPER(TRIM(COALESCE(NULLIF(TRIM(src.currency_code), ''), orders.currency_code_snapshot)))";

        $base = DB::table('courier_remittance_applications as src')
            ->leftJoin('orders', 'orders.id', '=', 'src.order_id')
            ->selectRaw($currency.' as entry_currency')
            ->selectRaw('CAST(SUM('.$revenue.') AS CHAR) as total')
            ->selectRaw('COUNT(*) as row_count')
            ->selectRaw('COUNT('.$revenue.') as amount_count')
            // Grouped by alias: MariaDB does not match the repeated expression under ONLY_FULL_GROUP_BY.
            ->groupBy('entry_currency');
        FinancialOverviewIncomeAmount::applySingleApprovedBankTransferJoin($base);

        $dated = (clone $base)
            ->selectRaw('src.business_date as entry_date')
            ->whereNotNull('src.business_date')
            ->groupBy('src.business_date');

        // Older remittances have no business date. They belong to the market-local day
        // they were applied, as in FinancialDailySummaryUpdater. Grouping by minute
        // keeps the conversion exact without loading individual orders.
        $undated = (clone $base)
            ->selectRaw('orders.market_id as entry_market_id')
            ->selectRaw('SUBSTR(src.applied_at, 1, 16) as applied_minute')
            ->whereNull('src.business_date')
            ->groupBy('orders.market_id')
            ->groupByRaw('SUBSTR(src.applied_at, 1, 16)');

        if ($start !== null && $end !== null) {
            $dated->where('src.business_date', '>=', $start->toDateString())
                ->where('src.business_date', '<', $end->toDateString());
            // One extra day each side covers the market offset; exact days are checked below.
            $undated->where('src.applied_at', '>=', $start->subDay()->toDateTimeString())
                ->where('src.applied_at', '<', $end->addDay()->toDateTimeString());
        }

        $undatedRows = $undated->get();
        $markets = $undatedRows->isEmpty()
            ? new Collection
            : Market::withTrashed()
                ->whereKey($undatedRows->pluck('entry_market_id')->filter()->unique()->values()->all())
                ->get()
                ->keyBy('id');

        foreach ($undatedRows as $row) {
            $row->entry_date = $this->appliedBusinessDate(
                $markets->get($row->entry_market_id),
                CarbonImmutable::parse((string) $row->applied_minute, $timezone),
            );
        }

        $entries = [];
        $omitted = 0;

        foreach ($dated->get()->concat($undatedRows) as $row) {
            $date = $row->entry_date === null ? null : substr((string) $row->entry_date, 0, 10);

            if ($date !== null && $start !== null && $end !== null
                && ($date < $start->toDateString() || $date >= $end->toDateString())) {
                continue;
            }

            if ($date === null || (string) $row->entry_currency === '') {
                $omitted += (int) $row->row_count;

                continue;
            }

            $omitted += (int) $row->row_count - (int) $row->amount_count;

            if ((int) $row->amount_count > 0) {
                $entries[] = $this->entry($date, $row->entry_currency, self::REVENUE, $row->total);
            }
        }

        return ['entries' => $entries, 'omitted' => $omitted];
    }

    private function appliedBusinessDate(?Market $market, CarbonImmutable $appliedAt): ?string
    {
        if ($market === null) {
            return null;
        }

        try {
            return $this->businessDates->businessDateString($market, $appliedAt);
        } catch (RuntimeException) {
            return null;
        }
    }

    /**
     * Net cash paid per day from an append-only payment ledger. The invoice and batch
     * joins are many-to-one and only exclude voided settlements.
     *
     * @return list<array{date: string, currency: string, component: string, amount: string}>
     */
    private function settlementPaymentEntries(
        string $component,
        string $side,
        string $paymentType,
        string $reversalType,
        string $voidedStatus,
        ?CarbonImmutable $start,
        ?CarbonImmutable $end,
    ): array {
        $query = DB::table($side.'_payments as src')
            ->join($side.'_settlement_invoices as invoices', 'invoices.id', '=', 'src.invoice_id')
            ->join($side.'_settlement_batches as batches', 'batches.id', '=', 'invoices.batch_id')
            ->where('invoices.instruction_status', '!=', $voidedStatus)
            ->whereNull('batches.voided_at')
            ->whereIn('src.entry_type', [$paymentType, $reversalType])
            ->selectRaw('DATE(src.confirmed_at) as entry_date')
            ->selectRaw('UPPER(TRIM(src.currency_code_snapshot)) as entry_currency')
            ->selectRaw(
                'CAST(SUM(CASE WHEN src.entry_type = ? THEN -src.amount ELSE src.amount END) AS CHAR) as total',
                [$reversalType],
            )
            ->groupByRaw('DATE(src.confirmed_at), UPPER(TRIM(src.currency_code_snapshot))');

        if ($start !== null && $end !== null) {
            $query->where('src.confirmed_at', '>=', $start->toDateTimeString())
                ->where('src.confirmed_at', '<', $end->toDateTimeString());
        }

        return $this->paidEntries($query->get(), $component);
    }

    /**
     * One full payment per monthly batch. Generated batches without a payment are unpaid.
     *
     * @return list<array{date: string, currency: string, component: string, amount: string}>
     */
    private function introducerPaymentEntries(?CarbonImmutable $start, ?CarbonImmutable $end): array
    {
        $query = DB::table('introducer_bonus_payments as src')
            ->selectRaw('src.paid_on as entry_date')
            ->selectRaw('UPPER(TRIM(src.currency_code_snapshot)) as entry_currency')
            ->selectRaw('CAST(SUM(src.amount) AS CHAR) as total')
            ->groupByRaw('src.paid_on, UPPER(TRIM(src.currency_code_snapshot))');

        if ($start !== null && $end !== null) {
            $query->where('src.paid_on', '>=', $start->toDateString())
                ->where('src.paid_on', '<', $end->toDateString());
        }

        return $this->paidEntries($query->get(), self::INTRODUCER_PAID);
    }

    /**
     * @param  Collection<int, object>  $rows
     * @return list<array{date: string, currency: string, component: string, amount: string}>
     */
    private function paidEntries(Collection $rows, string $component): array
    {
        return $rows
            ->map(fn (object $row): array => $this->entry(
                substr((string) $row->entry_date, 0, 10),
                $row->entry_currency,
                $component,
                $row->total,
            ))
            ->values()
            ->all();
    }

    /**
     * @return array{date: string, currency: string, component: string, amount: string}
     */
    private function entry(string $date, mixed $currency, string $component, mixed $amount): array
    {
        return [
            'date' => $date,
            'currency' => (string) $currency,
            'component' => $component,
            'amount' => bcadd((string) $amount, '0', DecimalAmount::SCALE),
        ];
    }
}
