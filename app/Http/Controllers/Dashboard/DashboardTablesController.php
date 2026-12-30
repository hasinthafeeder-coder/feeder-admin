<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Http\Requests\Dashboard\AdminDashboardPeriodTableRequest;
use App\Http\Requests\Dashboard\AdminDashboardTopProductsRequest;
use App\Services\Dashboard\AdminDashboardSellerRankingService;
use App\Services\Dashboard\AdminDashboardSupplierDetailsService;
use App\Services\Dashboard\AdminDashboardTopProductsService;
use Illuminate\Http\JsonResponse;

/**
 * Filtered and paged table contents for the Admin dashboard.
 */
class DashboardTablesController extends Controller
{
    public function topProducts(
        AdminDashboardTopProductsRequest $request,
        AdminDashboardTopProductsService $topProducts,
    ): JsonResponse {
        return $this->table('top-products', [
            'products' => $topProducts->products($request->dateFrom(), $request->dateTo(), $request->page()),
        ]);
    }

    public function sellerRanking(
        AdminDashboardPeriodTableRequest $request,
        AdminDashboardSellerRankingService $rankings,
    ): JsonResponse {
        $ranking = $request->ranking();

        return $this->table('seller-ranking', [
            'ranking' => $ranking,
            'sellers' => $rankings->ranking($ranking, $request->period(), $request->page()),
        ], $request->period()->label());
    }

    public function supplierDetails(
        AdminDashboardPeriodTableRequest $request,
        AdminDashboardSupplierDetailsService $supplierDetails,
    ): JsonResponse {
        return $this->table('supplier-details', [
            'suppliers' => $supplierDetails->suppliers($request->period(), $request->page()),
        ], $request->period()->label());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function table(string $partial, array $data, ?string $periodLabel = null): JsonResponse
    {
        return response()
            ->json([
                'html' => view('pages.main.partials.'.$partial, $data)->render(),
                'period_label' => $periodLabel,
            ])
            ->header('Cache-Control', 'private, no-store');
    }
}
