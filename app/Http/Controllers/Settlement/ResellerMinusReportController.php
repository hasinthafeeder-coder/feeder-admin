<?php

namespace App\Http\Controllers\Settlement;

use App\Http\Controllers\Controller;
use App\Services\Settlement\AdminResellerDebtReadService;
use App\Services\Settlement\AdminResellerSettlementAuthorizationService;
use Feeder\Core\Models\User;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Read-only Admin Minus Report for reseller debt obligations.
 *
 * Viewing, filtering, and paginating never mutate outstanding balances.
 */
class ResellerMinusReportController extends Controller
{
    public function __construct(
        private readonly AdminResellerSettlementAuthorizationService $authorization,
        private readonly AdminResellerDebtReadService $readService,
    ) {}

    public function index(Request $request): View
    {
        $actor = $request->user();
        $this->authorization->assertCanViewDebtReport($actor instanceof User ? $actor : null);

        $report = $this->readService->minusReport($request->query());

        return view('pages.settlements.resellers.minus-report', [
            'filters' => $report['filters'],
            'obligations' => $report['obligations'],
            'totalsByCurrency' => $report['totals_by_currency'],
            'balanceBuckets' => $report['balance_buckets'],
            'filterResellers' => $report['filter_resellers'],
            'filterMarkets' => $report['filter_markets'],
            'filterCurrencies' => $report['filter_currencies'],
            'dateRangeInvalid' => $report['date_range_invalid'],
            'displayReseller' => fn (?User $user): string => $this->readService->displayReseller($user),
        ]);
    }
}
