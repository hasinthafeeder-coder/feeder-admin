@extends('layout_main.app')

@php
    use App\Services\Product\AdminProductApprovalListService;
    use Feeder\Core\Enums\ProductApprovalStatus;

    $pendingCount = (int) ($counts[AdminProductApprovalListService::FILTER_PENDING] ?? 0);
    $approvedCount = (int) ($counts[AdminProductApprovalListService::FILTER_APPROVED] ?? 0);
    $rejectedCount = (int) ($counts[AdminProductApprovalListService::FILTER_REJECTED] ?? 0);
@endphp

@section('content')
    <div class="main-content-container overflow-hidden">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4 mt-1">
            <div>
                <h3 class="mb-1">Product Approvals</h3>
                <p class="fs-15 text-body mb-0">Review supplier product submissions before they become available to resellers.</p>
            </div>
        </div>

        <nav aria-label="breadcrumb" class="mb-4">
            <ol class="breadcrumb align-items-center mb-0 lh-1">
                <li class="breadcrumb-item">
                    <a href="{{ route('dashboard') }}" class="d-flex align-items-center text-decoration-none">
                        <i class="ri-home-8-line fs-15 text-primary me-1"></i>
                        <span class="text-body fs-14 hover">Dashboard</span>
                    </a>
                </li>
                <li class="breadcrumb-item">
                    <span class="text-body fs-14">Products</span>
                </li>
                <li class="breadcrumb-item active" aria-current="page">
                    <span class="text-secondary">Product Approvals</span>
                </li>
            </ol>
        </nav>

        @if (session('success'))
            <div class="alert alert-success" role="alert">
                {{ session('success') }}
            </div>
        @endif

        <div class="card bg-white border border-white rounded-10 mb-4">
            <div class="card-body p-20">
                <div class="d-flex flex-wrap gap-2 mb-4" aria-label="Product approval filters">
                    <a href="{{ route('products.approvals.index', ['filter' => AdminProductApprovalListService::FILTER_PENDING]) }}"
                        class="btn btn-sm {{ $filter === AdminProductApprovalListService::FILTER_PENDING ? 'btn-primary text-white' : 'btn-light border' }}">
                        Pending Review
                        <span class="ms-1">({{ $pendingCount }})</span>
                    </a>
                    <a href="{{ route('products.approvals.index', ['filter' => AdminProductApprovalListService::FILTER_APPROVED]) }}"
                        class="btn btn-sm {{ $filter === AdminProductApprovalListService::FILTER_APPROVED ? 'btn-primary text-white' : 'btn-light border' }}">
                        Approved
                        <span class="ms-1">({{ $approvedCount }})</span>
                    </a>
                    <a href="{{ route('products.approvals.index', ['filter' => AdminProductApprovalListService::FILTER_REJECTED]) }}"
                        class="btn btn-sm {{ $filter === AdminProductApprovalListService::FILTER_REJECTED ? 'btn-primary text-white' : 'btn-light border' }}">
                        Rejected
                        <span class="ms-1">({{ $rejectedCount }})</span>
                    </a>
                </div>

                @if ($products->count() > 0)
                    <div class="default-table-area mb-2">
                        <div class="table-responsive">
                            <table class="table align-middle w-100">
                                <thead>
                                    <tr>
                                        <th scope="col" class="fw-medium">Product</th>
                                        <th scope="col" class="fw-medium">Supplier</th>
                                        <th scope="col" class="fw-medium">Market</th>
                                        <th scope="col" class="fw-medium">Submitted</th>
                                        <th scope="col" class="fw-medium">Status</th>
                                        <th scope="col" class="fw-medium text-end">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($products as $product)
                                        @php
                                            $approvalStatus = $product->approval_status instanceof ProductApprovalStatus
                                                ? $product->approval_status
                                                : ProductApprovalStatus::tryFrom((string) $product->approval_status);
                                            $supplierName = $product->supplier?->company?->name
                                                ?: ($product->supplier?->email ?? '—');
                                            $image = $product->images->firstWhere('is_primary', true) ?? $product->images->first();
                                            $imageUuid = $image?->file_uuid;
                                            $badge = match ($approvalStatus) {
                                                ProductApprovalStatus::PENDING_REVIEW => ['Pending Review', 'text-warning bg-warning'],
                                                ProductApprovalStatus::APPROVED => ['Approved', 'text-success bg-success'],
                                                ProductApprovalStatus::REJECTED => ['Rejected', 'text-danger bg-danger'],
                                                default => ['—', 'text-secondary bg-secondary'],
                                            };
                                        @endphp
                                        <tr>
                                            <td class="text-body">
                                                <div class="d-flex align-items-center gap-2">
                                                    @if ($imageUuid)
                                                        <img src="{{ route('files.thumbnail', ['uuid' => $imageUuid, 'size' => 'md']) }}"
                                                            style="width: 42px; height: 42px; object-fit: cover;"
                                                            class="rounded" alt="{{ $product->name }}">
                                                    @endif
                                                    <div>
                                                        <div class="fw-medium">{{ $product->name }}</div>
                                                        <small class="text-muted">#{{ $product->id }} · {{ $product->category?->name ?? '—' }}</small>
                                                    </div>
                                                </div>
                                            </td>
                                            <td class="text-body">{{ $supplierName }}</td>
                                            <td class="text-body">{{ $product->market?->country?->name ?? $product->market?->name ?? '—' }}</td>
                                            <td class="text-body">
                                                {{ optional($product->submitted_for_review_at)->format('M j, Y · g:i A') ?? '—' }}
                                            </td>
                                            <td>
                                                <span class="{{ $badge[1] }} bg-opacity-10 fs-14 fw-normal d-inline-block default-badge">
                                                    {{ $badge[0] }}
                                                </span>
                                            </td>
                                            <td class="text-end">
                                                <a href="{{ route('products.approvals.show', $product) }}"
                                                    class="btn btn-sm btn-outline-primary">Review</a>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>

                    @include('partials.pagination', [
                        'paginator' => $products,
                        'ariaLabel' => 'Product approvals pagination',
                    ])
                @else
                    <div class="text-center text-muted py-5">
                        No products in this review filter.
                    </div>
                @endif
            </div>
        </div>
    </div>
@endsection
