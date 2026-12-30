<div class="table-responsive">
    <table class="table align-middle">
        <tbody>
            @forelse ($sellers as $seller)
                @php
                    $returnTone = match (true) {
                        $seller['return_rate'] < 3 => 'success',
                        $seller['return_rate'] < 7 => 'warning',
                        default => 'danger',
                    };
                @endphp
                <tr @class(['last-child-border-none' => $loop->last])>
                    <td class="text-body fw-medium">{{ sprintf('%02d', $sellers->firstItem() + $loop->index) }}.</td>
                    <td class="ps-0">
                        <div class="d-flex align-items-center text-decoration-none">
                            <div class="flex-shrink-0">
                                <img src="{{ $seller['photo_uuid'] !== null ? route('files.thumbnail', ['uuid' => $seller['photo_uuid'], 'size' => 'md']) : asset('assets/images/profile.jpg') }}"
                                    class="rounded-circle" style="width: 50px; height: 50px" alt="{{ $seller['name'] }}"
                                    onerror="this.onerror=null;this.src='{{ asset('assets/images/profile.jpg') }}'" />
                            </div>
                            <div class="flex-grow-1 ms-12">
                                <h3 class="fw-normal mb-1">{{ $seller['name'] }}
                                    @if ($seller['company_name'] !== null)
                                        <span class="fs-13 text-body">({{ $seller['company_name'] }})</span>
                                    @endif
                                </h3>
                                <span class="fs-14 text-body fw-normal">{{ number_format($seller['completed_orders']) }} {{ $seller['completed_orders'] === 1 ? 'Order' : 'Orders' }}</span>
                            </div>
                        </div>
                    </td>
                    <td class="text-end">
                        <h3 class="fs-16 fw-medium text-secondary mb-1 text-nowrap">{{ $seller['sales_label'] }}</h3>
                        <span
                            class="text-{{ $returnTone }} bg-{{ $returnTone }} bg-opacity-10 fs-13 fw-medium d-inline-block default-badge">Return:
                            {{ $seller['return_rate'] }}%</span>
                    </td>
                </tr>
            @empty
                <tr class="last-child-border-none">
                    <td colspan="3" class="text-center text-body py-5">No completed sales in this period.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>

@include('pages.main.partials.table-pagination', [
    'paginator' => $sellers,
    'label' => $ranking === 'bottom' ? 'Bottom sellers pagination' : 'Top sellers pagination',
])
