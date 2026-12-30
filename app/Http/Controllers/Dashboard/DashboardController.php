<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Http\Requests\Dashboard\AdminDashboardProfitRequest;
use App\Http\Requests\Dashboard\AdminDashboardTotalSalesRequest;
use App\Services\Dashboard\AdminDashboardBestSellerService;
use App\Services\Dashboard\AdminDashboardDailyMetricsService;
use App\Services\Dashboard\AdminDashboardOrdersOverviewService;
use App\Services\Dashboard\AdminDashboardPendingSellersService;
use App\Services\Dashboard\AdminDashboardPeriod;
use App\Services\Dashboard\AdminDashboardProfitService;
use App\Services\Dashboard\AdminDashboardSellerRankingService;
use App\Services\Dashboard\AdminDashboardSupplierDetailsService;
use App\Services\Dashboard\AdminDashboardTopProductsService;
use App\Services\Dashboard\AdminDashboardTotalSalesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __construct(
        private readonly AdminDashboardTotalSalesService $totalSales,
        private readonly AdminDashboardDailyMetricsService $dailyMetrics,
        private readonly AdminDashboardOrdersOverviewService $ordersOverview,
        private readonly AdminDashboardProfitService $profit,
        private readonly AdminDashboardBestSellerService $bestSeller,
        private readonly AdminDashboardPendingSellersService $pendingSellers,
        private readonly AdminDashboardTopProductsService $topProducts,
        private readonly AdminDashboardSellerRankingService $sellerRankings,
        private readonly AdminDashboardSupplierDetailsService $supplierDetails,
    ) {}

    public function index(Request $request): View
    {
        $chart = $this->totalSales->chart(AdminDashboardTotalSalesService::DEFAULT_PERIOD);
        $canViewProfit = $request->user()->hasPermission(AdminDashboardProfitService::PERMISSION_VIEW);
        $period = AdminDashboardPeriod::DEFAULT;

        return view('pages.main.dashboard', [
            'totalSalesChart' => $chart,
            'totalSalesPeriods' => AdminDashboardTotalSalesService::PERIOD_LABELS,
            'dailyMetrics' => $this->dailyMetrics->metrics(),
            'ordersOverview' => $this->ordersOverview->overview(),
            'profitChart' => $canViewProfit ? $this->profit->chart() : null,
            'profitPeriods' => AdminDashboardProfitService::PERIOD_LABELS,
            'bestSeller' => $this->bestSeller->bestSeller(),
            'pendingSellers' => $this->pendingSellers->summary(),
            'topProducts' => $this->topProducts->products(),
            'sellerRankings' => [
                AdminDashboardSellerRankingService::TOP => $this->sellerRankings->ranking(AdminDashboardSellerRankingService::TOP, $period),
                AdminDashboardSellerRankingService::BOTTOM => $this->sellerRankings->ranking(AdminDashboardSellerRankingService::BOTTOM, $period),
            ],
            'supplierDetails' => $this->supplierDetails->suppliers($period),
        ]);
    }

    public function totalSales(AdminDashboardTotalSalesRequest $request): JsonResponse
    {
        return response()
            ->json($this->totalSales->chart($request->period()))
            ->header('Cache-Control', 'private, no-store');
    }

    public function profit(AdminDashboardProfitRequest $request): JsonResponse
    {
        return response()
            ->json($this->profit->chart($request->period()))
            ->header('Cache-Control', 'private, no-store');
    }
}
