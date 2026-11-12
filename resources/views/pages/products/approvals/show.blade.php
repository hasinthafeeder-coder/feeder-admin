@extends('layout_main.app')

@php
    use Feeder\Core\Enums\ProductApprovalStatus;
    use Feeder\Core\Support\CurrencyDisplay;

    $product = $product ?? null;
    $images = $product?->images ?? collect();
    $variants = $product?->variants ?? collect();
    $approvalLogs = $product?->approvalLogs ?? collect();
    $productCurrency = CurrencyDisplay::currencyFromMarket($product?->market);
    $fallbackImage = asset('assets/images/product-details1.jpg');
    $approvalStatus = $product?->approval_status instanceof ProductApprovalStatus
        ? $product->approval_status
        : ProductApprovalStatus::tryFrom((string) ($product?->approval_status ?? ''));
    $supplierName = $product?->supplier?->company?->name ?: ($product?->supplier?->email ?? '—');
    $productLanguages = $productLanguages ?? [];
    $primaryLanguage = $productLanguages[0] ?? ['code' => 'en', 'label' => 'English'];
    $primaryDescription = $product?->descriptionFor($primaryLanguage['code']) ?? '';
@endphp

@section('content')
    <div class="main-content-container overflow-hidden">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4 mt-1">
            <div>
                <h3 class="mb-1">Review Product</h3>
                <p class="fs-15 text-body mb-0">{{ $product->name }}</p>
            </div>
            <a href="{{ route('products.approvals.index') }}" class="btn btn-outline-secondary btn-sm">Back to queue</a>
        </div>

        @if (session('success'))
            <div class="alert alert-success">{{ session('success') }}</div>
        @endif

        @if ($errors->any())
            <div class="alert alert-danger">
                <ul class="mb-0">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="row g-4">
            <div class="col-lg-8">
                <div class="card bg-white border border-white rounded-10 mb-4">
                    <div class="card-body p-20">
                        <div class="row g-3 mb-4">
                            <div class="col-md-5">
                                @php $primaryImage = $images->firstWhere('is_primary', true) ?? $images->first(); @endphp
                                <img src="{{ $primaryImage?->file_uuid ? route('files.view', ['uuid' => $primaryImage->file_uuid]) : $fallbackImage }}"
                                    class="rounded-10 w-100" style="max-height: 320px; object-fit: cover;"
                                    alt="{{ $product->name }}">
                                @if ($images->count() > 1)
                                    <div class="d-flex flex-wrap gap-2 mt-2">
                                        @foreach ($images as $image)
                                            @if ($image->file_uuid)
                                                <img src="{{ route('files.thumbnail', ['uuid' => $image->file_uuid, 'size' => 'md']) }}"
                                                    class="rounded" style="width: 56px; height: 56px; object-fit: cover;"
                                                    alt="thumb">
                                            @endif
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                            <div class="col-md-7">
                                <div class="d-flex flex-wrap gap-2 mb-3">
                                    <span class="badge bg-light text-body border">#{{ $product->id }}</span>
                                    <span class="badge bg-light text-body border">{{ $product->category?->name ?? '—' }}</span>
                                    <span class="badge bg-light text-body border">{{ $product->market?->country?->name ?? '—' }}</span>
                                    <span class="badge bg-light text-body border">Lifecycle: {{ $product->status?->value ?? $product->status }}</span>
                                    <span class="badge bg-light text-body border">Approval: {{ $approvalStatus?->label() ?? '—' }}</span>
                                </div>
                                <h4 class="mb-2">{{ $product->name }}</h4>
                                <p class="text-body mb-3">{{ $primaryDescription !== '' ? $primaryDescription : 'No description provided.' }}</p>
                                <div class="small text-muted">
                                    <div>Supplier: {{ $supplierName }}</div>
                                    <div>Submitted: {{ optional($product->submitted_for_review_at)->format('M j, Y · g:i A') ?? '—' }}</div>
                                    <div>Review type: {{ $product->hasPendingEditChanges() ? 'Product edit' : 'Product creation' }}</div>
                                    <div>System visible: {{ $product->system_visible ? 'Yes' : 'No' }}</div>
                                    <div>Web visible: {{ $product->web_visible ? 'Yes' : 'No' }}</div>
                                </div>
                            </div>
                        </div>

                        @if ($product->hasPendingEditChanges())
                            @php
                                $pending = $product->pending_changes;
                                $pendingAttributes = is_array($pending['attributes'] ?? null) ? $pending['attributes'] : [];
                                $pendingVariants = is_array($pending['variants'] ?? null) ? $pending['variants'] : [];
                                $pendingDescriptions = is_array($pending['descriptions'] ?? null) ? $pending['descriptions'] : [];
                            @endphp
                            <div class="alert alert-info mb-4">
                                <strong>Pending edit review.</strong>
                                Live approved catalog data below stays sellable until you approve these changes.
                            </div>
                            <h5 class="mb-3">Proposed Changes</h5>
                            <div class="border rounded-10 p-3 mb-4 bg-light-subtle">
                                <div class="mb-2"><strong>Name:</strong> {{ $pendingAttributes['name'] ?? '—' }}</div>
                                <div class="mb-2"><strong>Category ID:</strong> {{ $pendingAttributes['category_id'] ?? '—' }}</div>
                                <div class="mb-2"><strong>YouTube URL:</strong> {{ $pendingAttributes['youtube_url'] ?? '—' }}</div>
                                <div class="mb-2">
                                    <strong>Warranty:</strong>
                                    {{ !empty($pendingAttributes['warranty_available']) ? ('Yes — '.($pendingAttributes['warranty_period'] ?? '—')) : 'No' }}
                                </div>
                                @if ($pendingDescriptions !== [])
                                    <div class="mb-2">
                                        <strong>Descriptions:</strong>
                                        <ul class="mb-0">
                                            @foreach ($pendingDescriptions as $description)
                                                <li>
                                                    {{ $description['language_code'] ?? $description['locale'] ?? '—' }}:
                                                    {{ \Illuminate\Support\Str::limit((string) ($description['description'] ?? ''), 160) }}
                                                </li>
                                            @endforeach
                                        </ul>
                                    </div>
                                @endif
                                @if ($pendingVariants !== [])
                                    <div class="table-responsive mt-2">
                                        <table class="table table-sm align-middle mb-0">
                                            <thead>
                                                <tr>
                                                    <th>Variant</th>
                                                    <th>Cost</th>
                                                    <th>Selling</th>
                                                    <th>Weight</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @foreach ($pendingVariants as $pendingVariant)
                                                    <tr>
                                                        <td>{{ $pendingVariant['name'] ?? '—' }}</td>
                                                        <td>{{ CurrencyDisplay::formatAmount($productCurrency, $pendingVariant['cost'] ?? null) }}</td>
                                                        <td>{{ CurrencyDisplay::formatAmount($productCurrency, $pendingVariant['selling_price'] ?? null) }}</td>
                                                        <td>{{ isset($pendingVariant['weight']) ? number_format((float) $pendingVariant['weight'], 3).' kg' : '—' }}</td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                @endif
                            </div>
                        @endif

                        <h5 class="mb-3">{{ $product->hasPendingEditChanges() ? 'Current Live Variants' : 'Variants' }}</h5>
                        <div class="table-responsive">
                            <table class="table align-middle">
                                <thead>
                                    <tr>
                                        <th>Name</th>
                                        <th>Barcode</th>
                                        <th>Cost</th>
                                        <th>Selling</th>
                                        <th>Commission</th>
                                        <th>Weight</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse ($variants as $variant)
                                        <tr>
                                            <td>{{ $variant->name }}</td>
                                            <td>{{ $variant->barcode ?? '—' }}</td>
                                            <td>{{ CurrencyDisplay::formatAmount($productCurrency, $variant->cost) }}</td>
                                            <td>{{ CurrencyDisplay::formatAmount($productCurrency, $variant->selling_price) }}</td>
                                            <td>{{ CurrencyDisplay::formatAmount($productCurrency, $variant->company_commission) }}</td>
                                            <td>{{ $variant->weight !== null ? number_format((float) $variant->weight, 3).' kg' : '—' }}</td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="6" class="text-muted">No variants.</td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="card bg-white border border-white rounded-10 mb-4">
                    <div class="card-body p-20">
                        <h5 class="mb-3">Approval History</h5>
                        @forelse ($approvalLogs as $log)
                            @php
                                $actorName = trim(($log->actor?->profile?->first_name ?? '').' '.($log->actor?->profile?->last_name ?? ''));
                                if ($actorName === '') {
                                    $actorName = $log->actor?->email ?? 'System';
                                }
                            @endphp
                            <div class="border rounded-10 p-3 mb-2">
                                <div class="d-flex justify-content-between gap-2 flex-wrap">
                                    <strong>{{ $log->action }}</strong>
                                    <span class="text-muted small">{{ optional($log->created_at)->format('M j, Y · g:i A') }}</span>
                                </div>
                                <div class="small text-muted">By {{ $actorName }}</div>
                                @if ($log->remarks)
                                    <div class="mt-1">{{ $log->remarks }}</div>
                                @endif
                            </div>
                        @empty
                            <p class="text-muted mb-0">No approval history yet.</p>
                        @endforelse
                    </div>
                </div>
            </div>

            <div class="col-lg-4">
                <div class="card bg-white border border-white rounded-10 mb-4">
                    <div class="card-body p-20">
                        <h5 class="mb-3">Review Actions</h5>

                        @if ($isPendingReview)
                            @if ($canApprove)
                                <form method="POST" action="{{ route('products.approvals.approve', $product) }}" class="mb-3">
                                    @csrf
                                    <button type="submit" class="btn btn-success text-white w-100"
                                        onclick="return confirm('{{ $product->hasPendingEditChanges() ? 'Approve these product edits and apply them to the live catalog?' : 'Approve this product for reseller availability?' }}')">
                                        {{ $product->hasPendingEditChanges() ? 'Approve Changes' : 'Approve Product' }}
                                    </button>
                                </form>
                            @endif

                            @if ($canReject)
                                <form method="POST" action="{{ route('products.approvals.reject', $product) }}">
                                    @csrf
                                    <label for="rejection_reason" class="form-label">Rejection remark</label>
                                    <textarea id="rejection_reason" name="rejection_reason" rows="4"
                                        class="form-control mb-2 @error('rejection_reason') is-invalid @enderror"
                                        required minlength="5"
                                        placeholder="Explain what the supplier must correct">{{ old('rejection_reason') }}</textarea>
                                    @error('rejection_reason')
                                        <div class="invalid-feedback d-block mb-2">{{ $message }}</div>
                                    @enderror
                                    <button type="submit" class="btn btn-outline-danger w-100"
                                        onclick="return confirm('{{ $product->hasPendingEditChanges() ? 'Reject these edits? The live approved product will stay unchanged.' : 'Reject this product submission?' }}')">
                                        {{ $product->hasPendingEditChanges() ? 'Reject Changes' : 'Reject Product' }}
                                    </button>
                                </form>
                            @endif

                            @if (! $canApprove && ! $canReject)
                                <p class="text-muted mb-0">You can view this submission but do not have approve/reject permission.</p>
                            @endif
                        @else
                            <p class="text-muted mb-0">
                                This product is not pending review.
                                @if ($approvalStatus === ProductApprovalStatus::REJECTED && $product->rejection_reason)
                                    <br><br><strong>Rejection reason:</strong> {{ $product->rejection_reason }}
                                @endif
                            </p>
                        @endif

                        <hr>
                        <a href="{{ route('products.show', $product) }}" class="btn btn-light border w-100">Open in Manage Products</a>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
