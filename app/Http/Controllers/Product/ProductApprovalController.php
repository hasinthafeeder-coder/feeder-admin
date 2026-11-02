<?php

namespace App\Http\Controllers\Product;

use App\Http\Controllers\Controller;
use App\Http\Requests\Product\RejectProductApprovalRequest;
use App\Services\Product\AdminProductApprovalListService;
use Feeder\Core\Enums\ProductApprovalStatus;
use Feeder\Core\Models\Product;
use Feeder\Core\Services\ProductApprovalService;
use Feeder\Core\Services\ProductMarketLanguageService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ProductApprovalController extends Controller
{
    public function __construct(
        private readonly AdminProductApprovalListService $listService,
        private readonly ProductApprovalService $approvalService,
        private readonly ProductMarketLanguageService $productLanguageService,
    ) {}

    public function index(Request $request): View
    {
        $filter = $this->listService->normalizeFilter($request->query('filter'));

        return view('pages.products.approvals.index', [
            'filter' => $filter,
            'counts' => $this->listService->counts(),
            'products' => $this->listService->paginate($filter),
        ]);
    }

    public function show(Product $product): View
    {
        $product = $this->listService->loadForReview($product);
        $approvalStatus = $product->approval_status instanceof ProductApprovalStatus
            ? $product->approval_status
            : ProductApprovalStatus::tryFrom((string) $product->approval_status);

        return view('pages.products.approvals.show', [
            'product' => $product,
            'productLanguages' => $this->productLanguageService->languagesForMarket($product->market),
            'isPendingReview' => $approvalStatus === ProductApprovalStatus::PENDING_REVIEW,
            'canApprove' => request()->user()?->hasPermission(ProductApprovalService::PERMISSION_APPROVE) ?? false,
            'canReject' => request()->user()?->hasPermission(ProductApprovalService::PERMISSION_REJECT) ?? false,
        ]);
    }

    public function approve(Product $product): RedirectResponse
    {
        try {
            $this->approvalService->approve($product, request()->user());
        } catch (ValidationException $e) {
            return redirect()
                ->route('products.approvals.show', $product)
                ->withErrors($e->errors());
        }

        return redirect()
            ->route('products.approvals.show', $product)
            ->with('success', 'Product approved successfully. It is now eligible for reseller availability.');
    }

    public function reject(RejectProductApprovalRequest $request, Product $product): RedirectResponse
    {
        try {
            $this->approvalService->reject(
                $product,
                $request->user(),
                (string) $request->validated('rejection_reason'),
            );
        } catch (ValidationException $e) {
            return redirect()
                ->route('products.approvals.show', $product)
                ->withErrors($e->errors())
                ->withInput();
        }

        return redirect()
            ->route('products.approvals.show', $product)
            ->with('success', 'Product rejected. The supplier can edit and resubmit.');
    }
}
