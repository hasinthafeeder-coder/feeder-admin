<?php

namespace App\Services\Settlement;

use Feeder\Core\Models\Currency;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Settlement\ResellerPlusReportQueryService;
use Illuminate\Pagination\LengthAwarePaginator as ConcreteLengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * Read-only Admin presentation queries for Reseller Plus Report.
 *
 * Never creates earning obligations or mutates debt balances.
 */
class AdminResellerPlusReportReadService
{
    public function __construct(
        private readonly ResellerPlusReportQueryService $plusReport,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array{
     *     filters: array{
     *         reseller_id: string,
     *         market_id: string,
     *         currency_id: string,
     *         date_from: string,
     *         date_to: string
     *     },
     *     earnings: ConcreteLengthAwarePaginator,
     *     exclusions: list<array<string, mixed>>,
     *     calculated_but_not_recorded: list<array<string, mixed>>,
     *     offset_summaries: list<array<string, mixed>>,
     *     totals_by_currency: list<array<string, mixed>>,
     *     completeness: array<string, mixed>,
     *     offset_period: array{date_filtered: bool, label: string, explanation: string},
     *     filter_resellers: Collection<int, User>,
     *     filter_markets: Collection<int, Market>,
     *     filter_currencies: Collection<int, Currency>,
     *     date_range_invalid: bool
     * }
     */
    public function plusReport(array $input, int $perPage = 25): array
    {
        $filters = [
            'reseller_id' => trim((string) ($input['reseller_id'] ?? '')),
            'market_id' => trim((string) ($input['market_id'] ?? '')),
            'currency_id' => trim((string) ($input['currency_id'] ?? '')),
            'date_from' => trim((string) ($input['date_from'] ?? '')),
            'date_to' => trim((string) ($input['date_to'] ?? '')),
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
        }

        $page = max(1, (int) ($input['page'] ?? 1));

        $emptyOffsetPeriod = [
            'date_filtered' => false,
            'label' => 'Earnings versus all outstanding debt',
            'explanation' => 'Eligible earnings and outstanding debt use the current filter scope. '
                .'Debt offset is hypothetical and never reduces outstanding debt balances.',
        ];

        if ($dateRangeInvalid) {
            return [
                'filters' => $filters,
                'earnings' => new ConcreteLengthAwarePaginator([], 0, $perPage, $page),
                'exclusions' => [],
                'calculated_but_not_recorded' => [],
                'offset_summaries' => [],
                'totals_by_currency' => [],
                'balance_buckets' => [],
                'completeness' => [
                    'disclaimer' => 'These counts indicate coverage gaps and completeness issues. '
                        .'They do not themselves establish an amount payable, a confirmed debt, '
                        .'or a financial loss.',
                    'delivered_without_earning_obligation' => 0,
                    'remittance_confirmed_excluded_total' => 0,
                    'remittance_confirmed_excluded_by_reason' => [],
                    'obligations_with_invalid_evidence' => 0,
                    'calculated_but_not_recorded' => 0,
                    'missing_remittance_evidence_among_exclusions' => 0,
                ],
                'offset_period' => $emptyOffsetPeriod,
                'filter_resellers' => $this->filterResellers(),
                'filter_markets' => Market::query()->orderBy('name')->get(['id', 'code', 'name']),
                'filter_currencies' => Currency::query()->orderBy('iso_code')->get(['id', 'iso_code', 'name']),
                'date_range_invalid' => true,
            ];
        }

        $report = $this->plusReport->buildReport($queryFilters, $perPage, $page);

        return [
            'filters' => $filters,
            'earnings' => $report['earnings'],
            'exclusions' => $report['exclusions'],
            'calculated_but_not_recorded' => $report['calculated_but_not_recorded'],
            'offset_summaries' => $report['offset_summaries'],
            'totals_by_currency' => $report['totals_by_currency'],
            'balance_buckets' => $report['balance_buckets'],
            'completeness' => $report['completeness'],
            'offset_period' => $report['offset_period'],
            'filter_resellers' => $this->filterResellers(),
            'filter_markets' => Market::query()->orderBy('name')->get(['id', 'code', 'name']),
            'filter_currencies' => Currency::query()->orderBy('iso_code')->get(['id', 'iso_code', 'name']),
            'date_range_invalid' => false,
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
            ->where(function ($query) {
                $query->whereIn('id', function ($sub) {
                    $sub->select('reseller_id')
                        ->from('reseller_earning_obligations')
                        ->distinct();
                })->orWhereIn('id', function ($sub) {
                    $sub->select('reseller_id')
                        ->from('orders')
                        ->where('status', 'DELIVERED')
                        ->whereNotNull('reseller_id')
                        ->distinct();
                });
            })
            ->orderBy('email')
            ->get(['id', 'email', 'phone']);
    }
}
