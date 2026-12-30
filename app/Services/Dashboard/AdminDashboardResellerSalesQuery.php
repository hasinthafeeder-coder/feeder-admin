<?php

namespace App\Services\Dashboard;

use Carbon\CarbonImmutable;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Completed sales per reseller, shared by the Best Seller card and the seller rankings.
 *
 * Completed sale = DELIVERED order, valued at orders.customer_payable_amount and
 * dated by delivered_at, the same definition as the reseller Total Sales chart.
 * RETURNED orders are completed but are not sales.
 *
 * Reads the orders table without row-multiplying joins, so each order counts once.
 * Amounts in different currencies cannot be ranked against each other, so a ranking
 * uses the currency with the most completed orders in its window.
 */
class AdminDashboardResellerSalesQuery
{
    /**
     * Approved accounts. A suspended reseller was approved and keeps the sales already made.
     */
    private const ELIGIBLE_STATUSES = [UserStatus::ACTIVE, UserStatus::SUSPENDED];

    public function rankingCurrency(CarbonImmutable $from, CarbonImmutable $to): ?string
    {
        return $this->completedSales($from, $to)
            ->toBase()
            ->select('currency_code_snapshot')
            ->groupBy('currency_code_snapshot')
            ->orderByRaw('COUNT(*) DESC')
            ->orderBy('currency_code_snapshot')
            ->value('currency_code_snapshot');
    }

    /**
     * One row per reseller: reseller_id, sales_total, completed_orders. The caller sets the order.
     */
    public function totals(CarbonImmutable $from, CarbonImmutable $to, string $currency): QueryBuilder
    {
        return $this->completedSales($from, $to)
            ->toBase()
            ->where('currency_code_snapshot', $currency)
            ->select('reseller_id')
            ->selectRaw('COALESCE(SUM(customer_payable_amount), 0) as sales_total')
            ->selectRaw('COUNT(*) as completed_orders')
            ->groupBy('reseller_id');
    }

    /**
     * Display identity of a reseller. Expects the profile and company relations to be loaded.
     *
     * @return array{uuid: string, name: string, company_name: string|null, photo_uuid: string|null}
     */
    public static function identity(User $reseller): array
    {
        $profile = $reseller->profile;
        $name = trim(($profile?->first_name ?? '').' '.($profile?->last_name ?? ''));

        return [
            'uuid' => (string) $reseller->uuid,
            'name' => $name !== '' ? $name : 'Reseller unavailable',
            'company_name' => $reseller->company?->name ?: null,
            'photo_uuid' => $profile?->profile_photo ?: ($profile?->profile_photo_uuid ?: null),
        ];
    }

    /**
     * @return Builder<Order>
     */
    private function completedSales(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return Order::query()
            ->where('status', OrderStatus::DELIVERED->value)
            ->where('delivered_at', '>=', $from->toDateTimeString())
            ->where('delivered_at', '<', $to->toDateTimeString())
            ->whereNotNull('currency_code_snapshot')
            ->whereHas('reseller', fn (Builder $reseller) => $reseller
                ->whereIn('status', array_column(self::ELIGIBLE_STATUSES, 'value'))
                ->whereHas(
                    'company.portal',
                    fn (Builder $portal) => $portal->where('code', PortalCode::RESELLER->value),
                ));
    }
}
