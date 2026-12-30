<?php

namespace App\Services\Dashboard;

use Carbon\CarbonImmutable;
use Feeder\Core\Models\User;
use Feeder\Core\Support\DecimalAmount;

/**
 * System-wide Admin dashboard Best Seller card.
 *
 * The window is 30 whole days in the application timezone, including today.
 * AdminDashboardResellerSalesQuery defines a completed sale.
 */
class AdminDashboardBestSellerService
{
    public const WINDOW_DAYS = 30;

    public function __construct(
        private readonly AdminDashboardResellerSalesQuery $sales,
    ) {}

    /**
     * @return array{
     *     uuid: string,
     *     name: string,
     *     company_name: string|null,
     *     photo_uuid: string|null,
     *     sales_label: string,
     *     completed_orders: int
     * }|null
     */
    public function bestSeller(): ?array
    {
        $today = CarbonImmutable::now((string) config('app.timezone', 'UTC'))->startOfDay();
        $from = $today->subDays(self::WINDOW_DAYS - 1);
        $to = $today->addDay();
        $currency = $this->sales->rankingCurrency($from, $to);

        if ($currency === null) {
            return null;
        }

        $top = $this->sales->totals($from, $to, $currency)
            ->orderByDesc('sales_total')
            ->orderByDesc('completed_orders')
            ->orderBy('reseller_id')
            ->first();

        $reseller = $top === null
            ? null
            : User::query()->with(['profile', 'company'])->find($top->reseller_id);

        if ($reseller === null) {
            return null;
        }

        return [
            ...AdminDashboardResellerSalesQuery::identity($reseller),
            'sales_label' => $currency.' '.DecimalAmount::formatSigned((string) $top->sales_total),
            'completed_orders' => (int) $top->completed_orders,
        ];
    }
}
