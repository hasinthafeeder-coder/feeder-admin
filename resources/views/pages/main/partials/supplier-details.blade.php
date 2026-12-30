<div class="table-responsive">
    <table class="table align-middle">
        <thead>
            <tr>
                <th scope="col" class="fw-medium text-nowrap"></th>
                <th scope="col" class="fw-medium text-nowrap text-start" style="padding-left: 0px;">Name</th>
                <th scope="col" class="fw-medium text-nowrap">Orders</th>
                <th scope="col" class="fw-medium text-nowrap">Pending</th>
                <th scope="col" class="fw-medium text-nowrap">Dispatch</th>
                <th scope="col" class="fw-medium text-nowrap text-end">Revenue</th>
                <th scope="col" class="fw-medium text-nowrap"></th>
            </tr>
        </thead>
        <tbody>
            @forelse ($suppliers as $supplier)
                <tr @class(['last-child-border-none' => $loop->last])>
                    <td class="text-body fw-medium">{{ sprintf('%02d', $suppliers->firstItem() + $loop->index) }}.</td>
                    <td class="ps-0">
                        <h3 class="fw-normal mb-0">{{ $supplier['name'] }}</h3>
                    </td>
                    <td class="text-body">{{ number_format($supplier['orders']) }}</td>
                    <td class="text-body">{{ number_format($supplier['pending']) }}</td>
                    <td class="text-body">{{ number_format($supplier['dispatched']) }}</td>
                    <td class="text-end">
                        <h3 class="fs-16 fw-medium text-secondary mb-0 text-nowrap">{{ $supplier['revenue_label'] }}</h3>
                    </td>
                    <td class="text-end">
                        @can('suppliers.view')
                            <a href="{{ route('suppliers.show', $supplier['uuid']) }}"
                                class="text-decoration-none text-secondary hover-text"
                                aria-label="View details for {{ $supplier['name'] }}">
                                <i class="material-symbols-outlined fs-20">assessment</i>
                            </a>
                        @endcan
                    </td>
                </tr>
            @empty
                <tr class="last-child-border-none">
                    <td colspan="7" class="text-center text-body py-5">No suppliers found.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>

@include('pages.main.partials.table-pagination', ['paginator' => $suppliers, 'label' => 'Supplier details pagination'])
