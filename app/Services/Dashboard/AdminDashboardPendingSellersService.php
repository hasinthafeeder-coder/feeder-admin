<?php

namespace App\Services\Dashboard;

use App\Services\Reseller\ResellerService;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Models\User;

/**
 * Admin dashboard Pending Sellers card.
 *
 * Reads the same accounts as the Pending tab of Manage Resellers: reseller company
 * owners whose account status is PENDING, newest first.
 */
class AdminDashboardPendingSellersService
{
    public const PREVIEW_LIMIT = 5;

    public function __construct(
        private readonly ResellerService $resellers,
    ) {}

    /**
     * @return array{
     *     total: int,
     *     new_this_week: int,
     *     sellers: list<array{uuid: string, name: string, company_name: string|null, photo_uuid: string|null}>
     * }
     */
    public function summary(): array
    {
        $pending = $this->resellers->accounts(UserStatus::PENDING);
        [$weekStart] = AdminDashboardPeriod::THIS_WEEK->range();

        return [
            'total' => (clone $pending)->count(),
            'new_this_week' => (clone $pending)->where('users.created_at', '>=', $weekStart->toDateTimeString())->count(),
            'sellers' => $pending
                ->with(['profile', 'company'])
                ->latest()
                ->latest('id')
                ->limit(self::PREVIEW_LIMIT)
                ->get()
                ->map(fn (User $reseller): array => AdminDashboardResellerSalesQuery::identity($reseller))
                ->all(),
        ];
    }
}
