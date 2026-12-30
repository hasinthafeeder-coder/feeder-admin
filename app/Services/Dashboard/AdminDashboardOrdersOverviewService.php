<?php

namespace App\Services\Dashboard;

use Carbon\CarbonImmutable;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Models\Order;

/**
 * System-wide Admin dashboard Orders Overview card.
 *
 * Status groups follow the OrderStatus lifecycle:
 * - Pending: every call-center status before CONFIRMED
 * - Confirmed: strictly between CONFIRMED and DISPATCHED (PRINT, PRINTED, PACKING)
 * - Dispatched: exactly DISPATCHED
 *
 * CONFIRMED, CANCELLED, DELIVERED, and RETURNED belong to none of the three counts.
 * Monthly totals count orders of every status by orders.created_at.
 *
 * Reads the orders table only, with no tenant scope and no joins, so unassigned
 * orders are included and each order is counted once.
 */
class AdminDashboardOrdersOverviewService
{
    /**
     * @return list<string>
     */
    public static function pendingStatuses(): array
    {
        return array_values(array_diff(
            OrderStatus::callCenterStatusValues(),
            [OrderStatus::CONFIRMED->value],
        ));
    }

    /**
     * @return list<string>
     */
    public static function betweenConfirmedAndDispatchedStatuses(): array
    {
        return [
            OrderStatus::PRINT->value,
            OrderStatus::PRINTED->value,
            OrderStatus::PACKING->value,
        ];
    }

    /**
     * @return array{
     *     pending: int,
     *     confirmed: int,
     *     dispatched: int,
     *     this_month_orders: int,
     *     last_month_orders: int,
     *     progress: float,
     *     growth_text: string
     * }
     */
    public function overview(): array
    {
        $thisMonthStart = CarbonImmutable::now((string) config('app.timezone', 'UTC'))->startOfMonth();
        $lastMonthStart = $thisMonthStart->subMonth()->format('Y-m-d H:i:s');
        $nextMonthStart = $thisMonthStart->addMonth()->format('Y-m-d H:i:s');
        $thisMonthStart = $thisMonthStart->format('Y-m-d H:i:s');

        // One grouped scan: orders.created_at is not indexed, so separate month counts would each rescan the table.
        $rows = Order::query()
            ->toBase()
            ->select('status')
            ->selectRaw('COUNT(*) as total')
            ->selectRaw(
                'SUM(CASE WHEN created_at >= ? AND created_at < ? THEN 1 ELSE 0 END) as this_month',
                [$thisMonthStart, $nextMonthStart],
            )
            ->selectRaw(
                'SUM(CASE WHEN created_at >= ? AND created_at < ? THEN 1 ELSE 0 END) as last_month',
                [$lastMonthStart, $thisMonthStart],
            )
            ->groupBy('status')
            ->get();

        $thisMonth = (int) $rows->sum('this_month');
        $lastMonth = (int) $rows->sum('last_month');

        return [
            'pending' => (int) $rows->whereIn('status', self::pendingStatuses())->sum('total'),
            'confirmed' => (int) $rows->whereIn('status', self::betweenConfirmedAndDispatchedStatuses())->sum('total'),
            'dispatched' => (int) $rows->where('status', OrderStatus::DISPATCHED->value)->sum('total'),
            'this_month_orders' => $thisMonth,
            'last_month_orders' => $lastMonth,
            'progress' => $this->progress($thisMonth, $lastMonth),
            'growth_text' => $this->growthText($thisMonth, $lastMonth),
        ];
    }

    /**
     * This month's orders as a percentage of last month's, limited to 0-100.
     */
    private function progress(int $thisMonth, int $lastMonth): float
    {
        if ($lastMonth === 0) {
            return $thisMonth > 0 ? 100.0 : 0.0;
        }

        return min(100.0, round(($thisMonth / $lastMonth) * 100, 1));
    }

    private function growthText(int $thisMonth, int $lastMonth): string
    {
        if ($thisMonth === $lastMonth) {
            return '0% change this month';
        }

        if ($lastMonth === 0) {
            return 'New orders this month';
        }

        $percentage = round((abs($thisMonth - $lastMonth) / $lastMonth) * 100, 1);
        $formatted = number_format($percentage, fmod($percentage, 1.0) === 0.0 ? 0 : 1);

        return $formatted.'% '.($thisMonth > $lastMonth ? 'increase' : 'decrease').' this month';
    }
}
