<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\IndexFinancialOverviewRequest;
use App\Services\Finance\AdminFinancialOverviewService;
use App\Services\Finance\FinancialOverviewBonusService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;

class FinancialOverviewController extends Controller
{
    public function __construct(
        private readonly AdminFinancialOverviewService $overview,
        private readonly FinancialOverviewBonusService $bonus,
    ) {}

    public function index(IndexFinancialOverviewRequest $request): View|Response
    {
        $period = $request->period();
        $page = (int) ($request->validated('page') ?? 1);
        $reportOnly = $this->wantsReportFragment($request);

        if ($reportOnly) {
            return $this->reportFragment($request, $period, $page);
        }

        $today = null;
        $cards = null;
        $bonus = null;
        $report = null;
        $todayError = null;
        $reportError = null;

        try {
            // Fast path: overviewCards() reads persisted daily summaries when present.
            // todaySummary() still exists for market-anchored callers but is not run on
            // every page load (it rescans remittance/settlement tables per currency date).
            $today = ['available' => true, 'unavailable_reason' => null, 'cards' => []];
            $cards = $this->overview->overviewCards();
        } catch (QueryException $exception) {
            report($exception);
            $todayError = 'The financial cards could not be loaded. No figures are shown.';
        }

        $bonus = $this->bonus->summarize();

        try {
            $report = $this->overview->dailyReport($period, $page);
        } catch (QueryException $exception) {
            report($exception);
            $reportError = 'The day-wise financial report could not be loaded. No figures are shown.';
        }

        $days = $this->daysPaginator($request, $report);

        return view('pages.finance.overview', [
            'today' => $today,
            'cards' => $cards,
            'bonus' => $bonus,
            'todayError' => $todayError,
            'report' => $report,
            'reportError' => $reportError,
            'days' => $days,
            'filters' => [
                'date_from' => $period->from ?? '',
                'date_to' => $period->to ?? '',
            ],
        ]);
    }

    private function wantsReportFragment(IndexFinancialOverviewRequest $request): bool
    {
        if ($request->headers->get('X-Finance-Overview-Fragment') === 'report') {
            return true;
        }

        $validated = $request->validated();

        return ($validated['report_only'] ?? null) === '1'
            || ($validated['report_only'] ?? null) === 1
            || ($validated['report_only'] ?? null) === true;
    }

    private function reportFragment(
        IndexFinancialOverviewRequest $request,
        \App\Services\Finance\FinancialOverviewPeriod $period,
        int $page,
    ): Response {
        $report = null;
        $reportError = null;

        try {
            $report = $this->overview->dailyReport($period, $page);
        } catch (QueryException $exception) {
            report($exception);
            $reportError = 'The day-wise financial report could not be loaded. No figures are shown.';
        }

        $html = view('pages.finance.partials.daily-report-body', [
            'report' => $report,
            'reportError' => $reportError,
            'days' => $this->daysPaginator($request, $report),
        ])->render();

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $report
     */
    private function daysPaginator(IndexFinancialOverviewRequest $request, ?array $report): ?LengthAwarePaginator
    {
        if (! is_array($report) || ! ($report['available'] ?? false)) {
            return null;
        }

        $days = new LengthAwarePaginator(
            $report['rows'],
            $report['total'],
            $report['per_page'],
            (int) $report['page'],
            [
                'path' => $request->url(),
                'pageName' => 'page',
            ],
        );
        $days->withQueryString();

        return $days;
    }
}
