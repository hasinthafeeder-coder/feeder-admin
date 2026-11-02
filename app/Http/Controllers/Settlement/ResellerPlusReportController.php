<?php

namespace App\Http\Controllers\Settlement;

use App\Http\Controllers\Controller;
use App\Services\Settlement\AdminResellerPlusReportReadService;
use App\Services\Settlement\AdminResellerSettlementAuthorizationService;
use Feeder\Core\Models\User;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Read-only Admin Plus Report for reseller earnings and hypothetical debt offset.
 *
 * Viewing, filtering, and paginating never create earning obligations or mutate debt.
 */
class ResellerPlusReportController extends Controller
{
    public function __construct(
        private readonly AdminResellerSettlementAuthorizationService $authorization,
        private readonly AdminResellerPlusReportReadService $readService,
    ) {}

    public function index(Request $request): View
    {
        $actor = $request->user();
        $this->authorization->assertCanViewPlusReport($actor instanceof User ? $actor : null);

        $report = $this->readService->plusReport($request->query());

        $resellerLabels = [];
        foreach ($report['filter_resellers'] as $reseller) {
            $resellerLabels[(int) $reseller->id] = $this->readService->displayReseller($reseller);
        }

        return view('pages.settlements.resellers.plus-report', [
            'filters' => $report['filters'],
            'earnings' => $report['earnings'],
            'exclusions' => $report['exclusions'],
            'calculatedButNotRecorded' => $report['calculated_but_not_recorded'],
            'offsetSummaries' => $report['offset_summaries'],
            'totalsByCurrency' => $report['totals_by_currency'],
            'balanceBuckets' => $report['balance_buckets'],
            'offsetPeriod' => $report['offset_period'],
            'filterResellers' => $report['filter_resellers'],
            'filterMarkets' => $report['filter_markets'],
            'filterCurrencies' => $report['filter_currencies'],
            'dateRangeInvalid' => $report['date_range_invalid'],
            'resellerLabels' => $resellerLabels,
            'displayReseller' => fn (?User $user): string => $this->readService->displayReseller($user),
        ]);
    }
}
