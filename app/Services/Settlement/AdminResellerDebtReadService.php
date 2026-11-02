<?php

namespace App\Services\Settlement;

use Feeder\Core\Models\Currency;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Settlement\ResellerOutstandingDebtQueryService;
use Feeder\Core\Services\Settlement\ResellerSettlementCarryForwardReportQueryService;
use Illuminate\Pagination\LengthAwarePaginator as ConcreteLengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * Read-only Admin presentation queries for Reseller Minus Report (debt obligations).
 *
 * Never mutates outstanding balances. Debt recording remains in feeder-core.
 */
class AdminResellerDebtReadService
{
    public function __construct(
        private readonly ResellerOutstandingDebtQueryService $outstandingDebt,
        private readonly ResellerSettlementCarryForwardReportQueryService $carryForward,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array{
     *     filters: array{
     *         reseller_id: string,
     *         market_id: string,
     *         currency_id: string,
     *         date_from: string,
     *         date_to: string,
     *         outstanding_only: bool
     *     },
     *     obligations: LengthAwarePaginator,
     *     totals_by_currency: list<array{
     *         currency: string,
     *         original_total: string,
     *         outstanding_total: string,
     *         obligation_count: int
     *     }>,
     *     filter_resellers: Collection<int, User>,
     *     filter_markets: Collection<int, Market>,
     *     filter_currencies: Collection<int, Currency>,
     *     date_range_invalid: bool
     * }
     */
    public function minusReport(array $input, int $perPage = 25): array
    {
        $filters = [
            'reseller_id' => trim((string) ($input['reseller_id'] ?? '')),
            'market_id' => trim((string) ($input['market_id'] ?? '')),
            'currency_id' => trim((string) ($input['currency_id'] ?? '')),
            'date_from' => trim((string) ($input['date_from'] ?? '')),
            'date_to' => trim((string) ($input['date_to'] ?? '')),
            'outstanding_only' => filter_var($input['outstanding_only'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];

        $dateRangeInvalid = $filters['date_from'] !== ''
            && $filters['date_to'] !== ''
            && $filters['date_from'] > $filters['date_to'];

        $queryFilters = [];

        if (! $dateRangeInvalid) {
            if ($filters['reseller_id'] !== '') {
                $queryFilters['reseller_id'] = (int) $filters['reseller_id'];
            }
            if ($filters['market_id'] !== '') {
                $queryFilters['market_id'] = (int) $filters['market_id'];
            }
            if ($filters['currency_id'] !== '') {
                $queryFilters['currency_id'] = (int) $filters['currency_id'];
            }
            if ($filters['date_from'] !== '') {
                $queryFilters['date_from'] = $filters['date_from'];
            }
            if ($filters['date_to'] !== '') {
                $queryFilters['date_to'] = $filters['date_to'];
            }
            if ($filters['outstanding_only']) {
                $queryFilters['outstanding_only'] = true;
            }
        }

        return [
            'filters' => $filters,
            'obligations' => $dateRangeInvalid
                ? new ConcreteLengthAwarePaginator([], 0, $perPage)
                : $this->outstandingDebt->paginateObligations($queryFilters, $perPage),
            'totals_by_currency' => $dateRangeInvalid
                ? []
                : $this->outstandingDebt->totalsByCurrency($queryFilters),
            'balance_buckets' => $dateRangeInvalid
                ? []
                : $this->carryForward->balanceBuckets($queryFilters),
            'filter_resellers' => $this->filterResellers(),
            'filter_markets' => Market::query()->orderBy('name')->get(['id', 'code', 'name']),
            'filter_currencies' => Currency::query()->orderBy('iso_code')->get(['id', 'iso_code', 'name']),
            'date_range_invalid' => $dateRangeInvalid,
        ];
    }

    public function displayReseller(?User $user): string
    {
        if ($user === null) {
            return '—';
        }

        $name = trim(($user->profile?->first_name ?? '').' '.($user->profile?->last_name ?? ''));

        return $name !== '' ? $name : ($user->email ?? $user->phone ?? 'User #'.$user->id);
    }

    /**
     * @return Collection<int, User>
     */
    private function filterResellers(): Collection
    {
        return User::query()
            ->with('profile')
            ->whereIn('id', function ($query) {
                $query->select('reseller_id')
                    ->from('reseller_debt_obligations')
                    ->distinct();
            })
            ->orderBy('email')
            ->get(['id', 'email', 'phone']);
    }
}
