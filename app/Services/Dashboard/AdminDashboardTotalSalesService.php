<?php

namespace App\Services\Dashboard;

use Carbon\CarbonImmutable;
use Feeder\Core\Enums\OrderStatus;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * System-wide Admin dashboard Total Sales chart.
 *
 * Grey series = order counts. Orange series = customer payable sales amounts.
 * Completed orders follow the application completed-order criteria:
 * DELIVERED and RETURNED. Settlement is a separate financial workflow and is
 * not an order status, so delivered orders awaiting settlement stay completed.
 *
 * The query reads the orders table only. Reseller, CCA, courier, and settlement
 * joins are omitted so unassigned orders stay included and rows are not duplicated.
 */
class AdminDashboardTotalSalesService
{
    public const PERIOD_TODAY = 'today';

    public const PERIOD_THIS_WEEK = 'this_week';

    public const PERIOD_THIS_MONTH = 'this_month';

    public const PERIOD_ALL_TIME = 'all_time';

    public const DEFAULT_PERIOD = self::PERIOD_ALL_TIME;

    /**
     * @var list<string>
     */
    public const PERIODS = [
        self::PERIOD_TODAY,
        self::PERIOD_THIS_WEEK,
        self::PERIOD_THIS_MONTH,
        self::PERIOD_ALL_TIME,
    ];

    /**
     * @var array<string, string>
     */
    public const PERIOD_LABELS = [
        self::PERIOD_TODAY => 'Today',
        self::PERIOD_THIS_WEEK => 'This Week',
        self::PERIOD_THIS_MONTH => 'This Month',
        self::PERIOD_ALL_TIME => 'All Time',
    ];

    private const ALL_TIME_MONTHLY_BUCKET_LIMIT = 36;

    /**
     * @return list<string>
     */
    public static function completedStatuses(): array
    {
        return [
            OrderStatus::DELIVERED->value,
            OrderStatus::RETURNED->value,
        ];
    }

    public function normalizePeriod(?string $period): string
    {
        return is_string($period) && in_array($period, self::PERIODS, true)
            ? $period
            : self::DEFAULT_PERIOD;
    }

    /**
     * @return array{
     *     period: string,
     *     period_label: string,
     *     interval: string,
     *     timezone: string,
     *     labels: list<string>,
     *     completed_orders: list<int>,
     *     incomplete_orders: list<int>,
     *     completed_sales: list<float>,
     *     incomplete_sales: list<float>,
     *     currency_code: string|null,
     *     mixed_currencies: bool,
     *     sales_available: bool,
     *     has_data: bool
     * }
     */
    public function chart(?string $period = null): array
    {
        $period = $this->normalizePeriod($period);
        $timezone = $this->timezone();
        $now = CarbonImmutable::now($timezone);
        $range = $this->rangeFor($period, $now, $timezone);
        $buckets = $this->bucketsFor($period, $range['start'], $range['end'], $range['interval']);
        $aggregates = $this->aggregate($buckets, $range['query_start'], $range['query_end']);
        $currency = $this->currencySummary($range['query_start'], $range['query_end']);

        $labels = [];
        $completedOrders = [];
        $incompleteOrders = [];
        $completedSales = [];
        $incompleteSales = [];
        $hasData = false;

        foreach ($buckets as $index => $bucket) {
            $row = $aggregates[$index] ?? null;
            $completedOrderCount = (int) ($row['completed_orders'] ?? 0);
            $incompleteOrderCount = (int) ($row['incomplete_orders'] ?? 0);
            $completedSalesAmount = $currency['sales_available']
                ? round((float) ($row['completed_sales'] ?? 0), 2)
                : 0.0;
            $incompleteSalesAmount = $currency['sales_available']
                ? round((float) ($row['incomplete_sales'] ?? 0), 2)
                : 0.0;

            $labels[] = $bucket['label'];
            $completedOrders[] = $completedOrderCount;
            $incompleteOrders[] = $incompleteOrderCount;
            $completedSales[] = $completedSalesAmount;
            $incompleteSales[] = $incompleteSalesAmount;

            if ($completedOrderCount > 0 || $incompleteOrderCount > 0) {
                $hasData = true;
            }
        }

        return [
            'period' => $period,
            'period_label' => self::PERIOD_LABELS[$period],
            'interval' => $range['interval'],
            'timezone' => $timezone,
            'labels' => $labels,
            'completed_orders' => $completedOrders,
            'incomplete_orders' => $incompleteOrders,
            'completed_sales' => $completedSales,
            'incomplete_sales' => $incompleteSales,
            'currency_code' => $currency['currency_code'],
            'mixed_currencies' => $currency['mixed_currencies'],
            'sales_available' => $currency['sales_available'],
            'has_data' => $hasData,
        ];
    }

    private function timezone(): string
    {
        $timezone = (string) config('app.timezone', 'UTC');

        return $timezone !== '' ? $timezone : 'UTC';
    }

    /**
     * @return array{
     *     start: CarbonImmutable,
     *     end: CarbonImmutable,
     *     query_start: string|null,
     *     query_end: string|null,
     *     interval: string
     * }
     */
    private function rangeFor(string $period, CarbonImmutable $now, string $timezone): array
    {
        return match ($period) {
            self::PERIOD_TODAY => $this->boundedRange(
                $now->startOfDay(),
                $now->startOfDay()->addDay(),
                'hour',
            ),
            self::PERIOD_THIS_WEEK => $this->boundedRange(
                $now->startOfWeek(CarbonImmutable::MONDAY),
                $now->startOfWeek(CarbonImmutable::MONDAY)->addWeek(),
                'day',
            ),
            self::PERIOD_THIS_MONTH => $this->boundedRange(
                $now->startOfMonth(),
                $now->startOfMonth()->addMonth(),
                'day',
            ),
            default => $this->allTimeRange($now, $timezone),
        };
    }

    /**
     * @return array{
     *     start: CarbonImmutable,
     *     end: CarbonImmutable,
     *     query_start: string|null,
     *     query_end: string|null,
     *     interval: string
     * }
     */
    private function boundedRange(CarbonImmutable $start, CarbonImmutable $end, string $interval): array
    {
        return [
            'start' => $start,
            'end' => $end,
            'query_start' => $start->format('Y-m-d H:i:s'),
            'query_end' => $end->format('Y-m-d H:i:s'),
            'interval' => $interval,
        ];
    }

    /**
     * @return array{
     *     start: CarbonImmutable,
     *     end: CarbonImmutable,
     *     query_start: string|null,
     *     query_end: string|null,
     *     interval: string
     * }
     */
    private function allTimeRange(CarbonImmutable $now, string $timezone): array
    {
        $earliest = DB::table('orders')->whereNotNull('created_at')->min('created_at');
        $end = $now->startOfMonth()->addMonth();

        if ($earliest === null) {
            $start = $now->startOfMonth();

            return [
                'start' => $start,
                'end' => $end,
                'query_start' => null,
                'query_end' => null,
                'interval' => 'month',
            ];
        }

        $start = CarbonImmutable::parse((string) $earliest, $timezone)->timezone($timezone)->startOfMonth();
        $monthSpan = (($end->year - $start->year) * 12) + ($end->month - $start->month);
        $interval = $monthSpan > self::ALL_TIME_MONTHLY_BUCKET_LIMIT ? 'year' : 'month';

        if ($interval === 'year') {
            $start = $start->startOfYear();
            $end = $now->startOfYear()->addYear();
        }

        return [
            'start' => $start,
            'end' => $end,
            'query_start' => $start->format('Y-m-d H:i:s'),
            'query_end' => $end->format('Y-m-d H:i:s'),
            'interval' => $interval,
        ];
    }

    /**
     * @return list<array{label: string, start: string, end: string}>
     */
    private function bucketsFor(
        string $period,
        CarbonImmutable $start,
        CarbonImmutable $end,
        string $interval,
    ): array {
        $buckets = [];
        $cursor = $start;

        while ($cursor->lt($end)) {
            $next = match ($interval) {
                'hour' => $cursor->addHour(),
                'day' => $cursor->addDay(),
                'year' => $cursor->addYear(),
                default => $cursor->addMonth(),
            };

            $buckets[] = [
                'label' => $this->bucketLabel($period, $interval, $cursor),
                'start' => $cursor->format('Y-m-d H:i:s'),
                'end' => $next->format('Y-m-d H:i:s'),
            ];

            $cursor = $next;
        }

        if ($buckets === []) {
            throw new RuntimeException('Total sales chart produced no time buckets.');
        }

        return $buckets;
    }

    private function bucketLabel(string $period, string $interval, CarbonImmutable $cursor): string
    {
        return match ($interval) {
            'hour' => $cursor->format('H:i'),
            'day' => $period === self::PERIOD_THIS_WEEK
                ? $cursor->format('D d')
                : $cursor->format('d M'),
            'year' => $cursor->format('Y'),
            default => $cursor->format('M Y'),
        };
    }

    /**
     * @param  list<array{label: string, start: string, end: string}>  $buckets
     * @return array<int, array{completed_orders: int, incomplete_orders: int, completed_sales: float, incomplete_sales: float}>
     */
    private function aggregate(array $buckets, ?string $queryStart, ?string $queryEnd): array
    {
        $completed = self::completedStatuses();
        $selects = [];
        $bindings = [];

        foreach ($buckets as $index => $bucket) {
            $selects[] = 'SUM(CASE WHEN created_at >= ? AND created_at < ? AND status IN (?, ?) THEN 1 ELSE 0 END) as completed_orders_'.$index;
            array_push($bindings, $bucket['start'], $bucket['end'], $completed[0], $completed[1]);

            $selects[] = 'SUM(CASE WHEN created_at >= ? AND created_at < ? AND status NOT IN (?, ?) THEN 1 ELSE 0 END) as incomplete_orders_'.$index;
            array_push($bindings, $bucket['start'], $bucket['end'], $completed[0], $completed[1]);

            $selects[] = 'SUM(CASE WHEN created_at >= ? AND created_at < ? AND status = ? THEN COALESCE(customer_payable_amount, 0) ELSE 0 END) as completed_sales_'.$index;
            array_push($bindings, $bucket['start'], $bucket['end'], OrderStatus::DELIVERED->value);

            $selects[] = 'SUM(CASE WHEN created_at >= ? AND created_at < ? AND status NOT IN (?, ?) THEN COALESCE(customer_payable_amount, 0) ELSE 0 END) as incomplete_sales_'.$index;
            array_push($bindings, $bucket['start'], $bucket['end'], $completed[0], $completed[1]);
        }

        $query = DB::table('orders')->whereNotNull('created_at');

        if ($queryStart !== null) {
            $query->where('created_at', '>=', $queryStart);
        }

        if ($queryEnd !== null) {
            $query->where('created_at', '<', $queryEnd);
        }

        $row = $query->selectRaw(implode(', ', $selects), $bindings)->first();
        $aggregates = [];

        foreach ($buckets as $index => $bucket) {
            $aggregates[$index] = [
                'completed_orders' => (int) ($row->{'completed_orders_'.$index} ?? 0),
                'incomplete_orders' => (int) ($row->{'incomplete_orders_'.$index} ?? 0),
                'completed_sales' => (float) ($row->{'completed_sales_'.$index} ?? 0),
                'incomplete_sales' => (float) ($row->{'incomplete_sales_'.$index} ?? 0),
            ];
        }

        return $aggregates;
    }

    /**
     * @return array{currency_code: string|null, mixed_currencies: bool, sales_available: bool}
     */
    private function currencySummary(?string $queryStart, ?string $queryEnd): array
    {
        $query = DB::table('orders')->whereNotNull('created_at');

        if ($queryStart !== null) {
            $query->where('created_at', '>=', $queryStart);
        }

        if ($queryEnd !== null) {
            $query->where('created_at', '<', $queryEnd);
        }

        $codes = $query
            ->whereNotNull('currency_code_snapshot')
            ->where('currency_code_snapshot', '!=', '')
            ->distinct()
            ->pluck('currency_code_snapshot')
            ->map(static fn ($code): string => strtoupper(trim((string) $code)))
            ->filter()
            ->unique()
            ->values();

        if ($codes->count() > 1) {
            return [
                'currency_code' => null,
                'mixed_currencies' => true,
                'sales_available' => false,
            ];
        }

        return [
            'currency_code' => $codes->first(),
            'mixed_currencies' => false,
            'sales_available' => true,
        ];
    }
}
