<div class="table-responsive">
    <table class="table align-middle">
        <tbody>
            @forelse ($products as $product)
                <tr>
                    <td class="text-body fw-medium text-nowrap" style="padding-right: 0.35rem; width: 40px;">
                        {{ sprintf('%02d', $products->firstItem() + $loop->index) }}.
                    </td>
                    <td class="text-start" style="padding-left: 0.35rem;">
                        <a @can('products.view') href="{{ route('products.show', $product['uuid']) }}" @endcan
                            class="d-flex align-items-center text-decoration-none">
                            <div class="flex-shrink-0">
                                <img src="{{ $product['image_uuid'] !== null ? route('files.thumbnail', ['uuid' => $product['image_uuid'], 'size' => 'md']) : asset('assets/images/product6.png') }}"
                                    class="rounded-circle" style="width: 50px; height: 50px" alt="{{ $product['name'] }}"
                                    onerror="this.onerror=null;this.src='{{ asset('assets/images/product6.png') }}'" />
                            </div>
                            <div class="flex-grow-1 ms-12">
                                <h3 class="fw-normal hover-text">{{ $product['name'] }}</h3>
                                <span class="fs-14 text-body fw-normal">{{ number_format($product['units_sold']) }} {{ $product['units_sold'] === 1 ? 'Item' : 'Items' }} Sold</span>
                                <span class="fs-14 text-body fw-normal">&middot; {{ $product['supplier_company'] }}</span>
                            </div>
                        </a>
                    </td>
                    <td class="text-body text-nowrap">{{ $product['revenue_label'] }}</td>
                </tr>
            @empty
                <tr class="last-child-border-none">
                    <td colspan="3" class="text-center text-body py-5">No completed product sales for these dates.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>

@include('pages.main.partials.table-pagination', ['paginator' => $products, 'label' => 'Top selling products pagination'])
