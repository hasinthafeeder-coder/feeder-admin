<?php

namespace App\Services\Product;

use Feeder\Core\Enums\ProductApprovalStatus;
use Feeder\Core\Models\Product;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

class AdminProductApprovalListService
{
    public const FILTER_PENDING = 'PENDING_REVIEW';

    public const FILTER_APPROVED = 'APPROVED';

    public const FILTER_REJECTED = 'REJECTED';

    private const PER_PAGE = 20;

    public function normalizeFilter(?string $filter): string
    {
        return match ($filter) {
            self::FILTER_APPROVED, self::FILTER_REJECTED => $filter,
            default => self::FILTER_PENDING,
        };
    }

    /**
     * @return array{PENDING_REVIEW: int, APPROVED: int, REJECTED: int}
     */
    public function counts(): array
    {
        return [
            self::FILTER_PENDING => Product::query()
                ->where('approval_status', ProductApprovalStatus::PENDING_REVIEW)
                ->count(),
            self::FILTER_APPROVED => Product::query()
                ->where('approval_status', ProductApprovalStatus::APPROVED)
                ->count(),
            self::FILTER_REJECTED => Product::query()
                ->where('approval_status', ProductApprovalStatus::REJECTED)
                ->count(),
        ];
    }

    public function paginate(string $filter): LengthAwarePaginator
    {
        $filter = $this->normalizeFilter($filter);

        return $this->baseQuery($filter)
            ->with([
                'supplier.company',
                'supplier.profile',
                'category',
                'market.country',
                'images.file',
            ])
            ->when(
                $filter === self::FILTER_PENDING,
                fn (Builder $query) => $query->orderByDesc('submitted_for_review_at'),
                fn (Builder $query) => $query->latest('updated_at')
            )
            ->paginate(self::PER_PAGE)
            ->withQueryString();
    }

    public function loadForReview(Product $product): Product
    {
        return $product->load([
            'supplier.company',
            'supplier.profile',
            'category',
            'market.country',
            'market.currency',
            'descriptions',
            'variants',
            'images.file',
            'guidelineFile',
            'approvalLogs.actor.profile',
            'approvedByUser.profile',
            'rejectedByUser.profile',
        ]);
    }

    private function baseQuery(string $filter): Builder
    {
        $status = match ($filter) {
            self::FILTER_APPROVED => ProductApprovalStatus::APPROVED,
            self::FILTER_REJECTED => ProductApprovalStatus::REJECTED,
            default => ProductApprovalStatus::PENDING_REVIEW,
        };

        return Product::query()->where('approval_status', $status);
    }
}
