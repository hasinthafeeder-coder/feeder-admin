<?php

namespace App\Services\Dashboard;

use App\Services\Supplier\SupplierService;
use Carbon\CarbonImmutable;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\User;
use Feeder\Core\Support\DecimalAmount;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * System-wide Admin dashboard Supplier Details table.
 *
 * Lists every approved supplier account, with or without orders in the period.
 *
 * - Revenue: supplier cost (unit_cost_snapshot x quantity) of DELIVERED orders, dated by
 *   delivered_at. This is the supplier portal's sales figure and the amount supplier
 *   settlement lines are built from. It is revenue earned, whether or not it is paid out.
 * - Orders, Pending, Dispatch: orders created in the period, with the status groups of
 *   the Orders Overview card.
 *
 * Suppliers are ordered by revenue in the currency with the most delivered orders in the
 * period, because amounts in different currencies cannot be ranked against each other.
 */
class AdminDashboardSupplierDetailsService
{
    public const PER_PAGE = 6;

    private const REVENUE_SQL = 'order_items.unit_cost_snapshot * order_items.quantity';

    public function __construct(
        private readonly SupplierService $suppliers,
    ) {}

    /**
     * @return LengthAwarePaginator<int, array{
     *     uuid: string,
     *     name: string,
     *     orders: int,
     *     pending: int,
     *     dispatched: int,
     *     revenue_label: string
     * }>
     */
    public function suppliers(AdminDashboardPeriod $period, int $page = 1): LengthAwarePaginator
    {
        [$from, $to] = $period->range();
        $currency = $this->rankingCurrency($from, $to);

        $suppliers = $this->suppliers->accounts(UserStatus::ACTIVE, UserStatus::SUSPENDED)
            ->with('company')
            ->leftJoinSub($this->orderCounts($from, $to), 'supplier_orders', 'supplier_orders.supplier_id', '=', 'users.id')
            ->leftJoinSub($this->rankedRevenue($from, $to, $currency), 'supplier_revenue', 'supplier_revenue.supplier_id', '=', 'users.id')
            ->select([
                'users.id',
                'users.uuid',
                'users.company_id',
                'supplier_orders.orders_total',
                'supplier_orders.pending_total',
                'supplier_orders.dispatched_total',
            ])
            ->orderByRaw('COALESCE(supplier_revenue.ranking_revenue, 0) DESC')
            ->orderByRaw('COALESCE(supplier_revenue.other_revenue, 0) DESC')
            ->orderBy(Company::query()->select('name')->whereColumn('companies.id', 'users.company_id')->limit(1))
            ->orderBy('users.id')
            ->paginate(self::PER_PAGE, page: $page);

        $revenue = $this->deliveredItems($from, $to)
            ->whereIn('orders.supplier_id', $suppliers->pluck('id'))
            ->groupBy('orders.supplier_id', 'orders.currency_code_snapshot')
            ->orderBy('orders.currency_code_snapshot')
            ->select('orders.supplier_id', 'orders.currency_code_snapshot as currency_code')
            ->selectRaw('SUM('.self::REVENUE_SQL.') as revenue')
            ->get()
            ->groupBy('supplier_id');

        return $suppliers->through(fn (User $supplier): array => [
            'uuid' => (string) $supplier->uuid,
            'name' => $supplier->company?->name ?: 'Company unavailable',
            'orders' => (int) $supplier->orders_total,
            'pending' => (int) $supplier->pending_total,
            'dispatched' => (int) $supplier->dispatched_total,
            'revenue_label' => $revenue->has($supplier->id)
                ? $revenue[$supplier->id]
                    ->map(fn (object $row): string => $row->currency_code.' '.DecimalAmount::formatSigned((string) $row->revenue))
                    ->implode(' | ')
                : trim($currency.' 0.00'),
        ]);
    }

    private function rankingCurrency(CarbonImmutable $from, CarbonImmutable $to): ?string
    {
        return $this->deliveredItems($from, $to)
            ->groupBy('orders.currency_code_snapshot')
            ->orderByRaw('COUNT(DISTINCT orders.id) DESC')
            ->orderBy('orders.currency_code_snapshot')
            ->select('orders.currency_code_snapshot')
            ->value('currency_code_snapshot');
    }

    private function rankedRevenue(CarbonImmutable $from, CarbonImmutable $to, ?string $currency): Builder
    {
        return $this->deliveredItems($from, $to)
            ->groupBy('orders.supplier_id')
            ->select('orders.supplier_id')
            ->selectRaw('SUM(CASE WHEN orders.currency_code_snapshot = ? THEN '.self::REVENUE_SQL.' ELSE 0 END) as ranking_revenue', [$currency])
            ->selectRaw('SUM(CASE WHEN orders.currency_code_snapshot = ? THEN 0 ELSE '.self::REVENUE_SQL.' END) as other_revenue', [$currency]);
    }

    /**
     * Items the supplier delivered in the window. Each item joins one order and one product.
     */
    private function deliveredItems(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return DB::table('orders')
            ->join('order_items', 'order_items.order_id', '=', 'orders.id')
            ->join('products', function ($join): void {
                $join->on('products.id', '=', 'order_items.product_id')
                    ->on('products.supplier_id', '=', 'orders.supplier_id');
            })
            ->where('orders.status', OrderStatus::DELIVERED->value)
            ->where('orders.delivered_at', '>=', $from->toDateTimeString())
            ->where('orders.delivered_at', '<', $to->toDateTimeString())
            ->whereNotNull('orders.currency_code_snapshot');
    }

    private function orderCounts(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        $pending = AdminDashboardOrdersOverviewService::pendingStatuses();
        $placeholders = implode(', ', array_fill(0, count($pending), '?'));

        return Order::query()
            ->toBase()
            ->where('created_at', '>=', $from->toDateTimeString())
            ->where('created_at', '<', $to->toDateTimeString())
            ->groupBy('supplier_id')
            ->select('supplier_id')
            ->selectRaw('COUNT(*) as orders_total')
            ->selectRaw("SUM(CASE WHEN status IN ({$placeholders}) THEN 1 ELSE 0 END) as pending_total", $pending)
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as dispatched_total', [OrderStatus::DISPATCHED->value]);
    }
}
