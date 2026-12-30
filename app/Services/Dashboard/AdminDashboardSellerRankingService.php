<?php

namespace App\Services\Dashboard;

use Carbon\CarbonImmutable;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\User;
use Feeder\Core\Support\DecimalAmount;
use Illuminate\Contracts\Pagination\LengthAwarePaginator as LengthAwarePaginatorContract;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * System-wide Admin dashboard Top Sellers and Bottom Sellers cards.
 *
 * Ranks resellers by completed sales in the period, as AdminDashboardResellerSalesQuery
 * defines them. Resellers without a completed sale are not ranked, the same as the
 * reseller leaderboard: they all tie at zero and would push every real low seller
 * out of the limited list.
 *
 * Return rate = returned orders / (delivered + returned orders), with returns dated
 * by returned_at in the same period and currency.
 */
class AdminDashboardSellerRankingService
{
    public const TOP = 'top';

    public const BOTTOM = 'bottom';

    public const RANKINGS = [self::TOP, self::BOTTOM];

    public const MAX_SELLERS = 24;

    public const PER_PAGE = 6;

    public function __construct(
        private readonly AdminDashboardResellerSalesQuery $sales,
    ) {}

    /**
     * @return LengthAwarePaginatorContract<int, array{
     *     uuid: string,
     *     name: string,
     *     company_name: string|null,
     *     photo_uuid: string|null,
     *     sales_label: string,
     *     completed_orders: int,
     *     return_rate: float
     * }>
     */
    public function ranking(string $ranking, AdminDashboardPeriod $period, int $page = 1): LengthAwarePaginatorContract
    {
        [$from, $to] = $period->range();
        $currency = $this->sales->rankingCurrency($from, $to);
        $direction = $ranking === self::BOTTOM ? 'asc' : 'desc';

        $ranked = $currency === null
            ? collect()
            : $this->sales->totals($from, $to, $currency)
                ->orderBy('sales_total', $direction)
                ->orderBy('completed_orders', $direction)
                ->orderBy('reseller_id')
                ->limit(self::MAX_SELLERS)
                ->get();

        $rows = $ranked->forPage($page, self::PER_PAGE)->values();

        return new LengthAwarePaginator(
            $rows->isEmpty() ? [] : $this->present($rows, (string) $currency, $from, $to),
            $ranked->count(),
            self::PER_PAGE,
            $page,
        );
    }

    /**
     * @param  Collection<int, object>  $rows
     * @return list<array<string, mixed>>
     */
    private function present(Collection $rows, string $currency, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $ids = $rows->pluck('reseller_id')->all();
        $resellers = User::query()->with(['profile', 'company'])->findMany($ids)->keyBy('id');
        $returned = Order::query()
            ->whereIn('reseller_id', $ids)
            ->where('status', OrderStatus::RETURNED->value)
            ->where('currency_code_snapshot', $currency)
            ->where('returned_at', '>=', $from->toDateTimeString())
            ->where('returned_at', '<', $to->toDateTimeString())
            ->groupBy('reseller_id')
            ->selectRaw('reseller_id, COUNT(*) as total')
            ->pluck('total', 'reseller_id');

        return $rows->map(function (object $row) use ($resellers, $returned, $currency): array {
            $delivered = (int) $row->completed_orders;
            $returns = (int) ($returned[$row->reseller_id] ?? 0);

            return [
                ...AdminDashboardResellerSalesQuery::identity($resellers[$row->reseller_id]),
                'sales_label' => $currency.' '.DecimalAmount::formatSigned((string) $row->sales_total),
                'completed_orders' => $delivered,
                'return_rate' => round($returns / ($delivered + $returns) * 100, 1),
            ];
        })->all();
    }
}
