<?php

namespace App\Services\Dashboard;

use Carbon\CarbonImmutable;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Models\Product;
use Feeder\Core\Support\DecimalAmount;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * System-wide Admin dashboard Top Selling Products table.
 *
 * Follows the supplier portal's Top Selling Products: units on DELIVERED orders dated
 * by delivered_at, valued at the line selling total, ranked by units then revenue.
 *
 * order_items joins its one order only, so a line is never counted twice.
 */
class AdminDashboardTopProductsService
{
    public const PER_PAGE = 6;

    /**
     * @param  string|null  $dateFrom  First day included (Y-m-d), or null for no start.
     * @param  string|null  $dateTo  Last day included (Y-m-d), or null for no end.
     * @return LengthAwarePaginator<int, array{
     *     uuid: string,
     *     name: string,
     *     image_uuid: string|null,
     *     supplier_company: string,
     *     units_sold: int,
     *     revenue_label: string
     * }>
     */
    public function products(?string $dateFrom = null, ?string $dateTo = null, int $page = 1): LengthAwarePaginator
    {
        $timezone = (string) config('app.timezone', 'UTC');
        $from = $dateFrom === null ? null : CarbonImmutable::parse($dateFrom, $timezone)->startOfDay();
        $to = $dateTo === null ? null : CarbonImmutable::parse($dateTo, $timezone)->startOfDay()->addDay();

        $sales = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.status', OrderStatus::DELIVERED->value)
            ->whereNotNull('orders.delivered_at')
            ->when($from, fn ($query) => $query->where('orders.delivered_at', '>=', $from->toDateTimeString()))
            ->when($to, fn ($query) => $query->where('orders.delivered_at', '<', $to->toDateTimeString()))
            ->where('order_items.quantity', '>', 0)
            ->groupBy('order_items.product_id')
            ->select('order_items.product_id')
            ->selectRaw('SUM(order_items.quantity) as units_sold')
            ->selectRaw('SUM(COALESCE(order_items.line_selling_total, order_items.unit_selling_price * order_items.quantity, 0)) as revenue')
            ->selectRaw('MAX(orders.currency_code_snapshot) as currency_code')
            ->selectRaw('COUNT(DISTINCT orders.currency_code_snapshot) as currency_count');

        return Product::query()
            ->joinSub($sales, 'product_sales', 'product_sales.product_id', '=', 'products.id')
            ->select([
                'products.id',
                'products.uuid',
                'products.name',
                'products.supplier_id',
                'product_sales.units_sold',
                'product_sales.revenue',
                'product_sales.currency_code',
                'product_sales.currency_count',
            ])
            ->with(['images.file', 'supplier.company'])
            ->orderByDesc('product_sales.units_sold')
            ->orderByDesc('product_sales.revenue')
            ->orderBy('products.name')
            ->orderBy('products.id')
            ->paginate(self::PER_PAGE, page: $page)
            ->through(fn (Product $product): array => [
                'uuid' => (string) $product->uuid,
                'name' => (string) $product->name,
                'image_uuid' => $product->primaryImage()?->file_uuid,
                'supplier_company' => $product->supplierCompanyName(),
                'units_sold' => (int) $product->units_sold,
                // Amounts in different currencies cannot be added together.
                'revenue_label' => (int) $product->currency_count > 1
                    ? 'Mixed currencies'
                    : trim($product->currency_code.' '.DecimalAmount::formatSigned((string) $product->revenue)),
            ]);
    }
}
