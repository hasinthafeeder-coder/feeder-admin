@extends('layout_main.app')

@php
    use Feeder\Core\Enums\OrderStatus;

    $summary = $summary ?? ['all' => 0];
    $filters = $filters ?? [
        'search' => '',
        'status' => '',
        'market_id' => '',
        'reseller_id' => '',
        'supplier_id' => '',
    ];
    $statuses = $statuses ?? OrderStatus::cases();
@endphp

@section('content')
    <div class="main-content-container overflow-hidden" id="adminAllOrdersPage">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4 mt-1">
            <div>
                <h3 class="mb-1">All Orders</h3>
                <p class="fs-15 text-body mb-0">Orders across reseller and supplier companies.</p>
            </div>

            <nav aria-label="breadcrumb">
                <ol class="breadcrumb align-items-center mb-0 lh-1">
                    <li class="breadcrumb-item">
                        <a href="{{ route('dashboard') }}" class="d-flex align-items-center text-decoration-none">
                            <i class="ri-home-8-line fs-15 text-primary me-1"></i>
                            <span class="text-body fs-14 hover">Dashboard</span>
                        </a>
                    </li>
                    <li class="breadcrumb-item">
                        <span class="text-body fs-14">Orders</span>
                    </li>
                    <li class="breadcrumb-item active" aria-current="page">
                        <span class="text-secondary">All Orders</span>
                    </li>
                </ol>
            </nav>
        </div>

        <div class="card bg-white rounded-10 border border-white mb-4">
            <div class="p-20 border-bottom">
                <form method="GET" action="{{ route('orders.index') }}" class="row g-3 align-items-end">
                    <div class="col-12 col-lg-4">
                        <label for="adminOrderSearch" class="label fs-14 mb-2">Search</label>
                        <input type="text" class="form-control" id="adminOrderSearch" name="search"
                            value="{{ $filters['search'] }}"
                            placeholder="Order number, customer, reseller, supplier, or waybill">
                    </div>
                    <div class="col-6 col-md-4 col-lg-2">
                        <label for="adminOrderMarket" class="label fs-14 mb-2">Market</label>
                        <select class="form-select form-control" id="adminOrderMarket" name="market_id">
                            <option value="">All markets</option>
                            @foreach ($markets as $market)
                                <option value="{{ $market->id }}" @selected((string) $filters['market_id'] === (string) $market->id)>
                                    {{ $market->name }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-6 col-md-4 col-lg-2">
                        <label for="adminOrderReseller" class="label fs-14 mb-2">Reseller</label>
                        <select class="form-select form-control" id="adminOrderReseller" name="reseller_id">
                            <option value="">All resellers</option>
                            @foreach ($resellers as $reseller)
                                <option value="{{ $reseller->id }}" @selected((string) $filters['reseller_id'] === (string) $reseller->id)>
                                    {{ $reseller->company?->name ?? $formatter->partyName($reseller) ?? 'Reseller #'.$reseller->id }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-6 col-md-4 col-lg-2">
                        <label for="adminOrderSupplier" class="label fs-14 mb-2">Supplier</label>
                        <select class="form-select form-control" id="adminOrderSupplier" name="supplier_id">
                            <option value="">All suppliers</option>
                            @foreach ($suppliers as $supplier)
                                <option value="{{ $supplier->id }}" @selected((string) $filters['supplier_id'] === (string) $supplier->id)>
                                    {{ $supplier->company?->name ?? $formatter->partyName($supplier) ?? 'Supplier #'.$supplier->id }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-12 col-lg-2 d-flex flex-wrap gap-2">
                        @if ($filters['status'] !== '')
                            <input type="hidden" name="status" value="{{ $filters['status'] }}">
                        @endif
                        <button type="submit" class="btn btn-primary text-white">Apply</button>
                        <a href="{{ route('orders.index') }}" class="btn btn-light border">Reset</a>
                    </div>
                </form>
            </div>

            <div class="p-20 border-bottom">
                <div class="admin-order-filter-row" aria-label="Order status filters">
                    <a href="{{ route('orders.index', $formatter->preservedQuery($filters)) }}"
                        class="filter-chip {{ $filters['status'] === '' ? 'is-active' : '' }}">
                        All
                        <span class="tab-count">{{ $summary['all'] ?? 0 }}</span>
                    </a>
                    @foreach ($statuses as $status)
                        <a href="{{ route('orders.index', $formatter->preservedQuery($filters, $status->value)) }}"
                            class="filter-chip {{ $filters['status'] === $status->value ? 'is-active' : '' }}">
                            {{ $status->label() }}
                            <span class="tab-count">{{ $summary[$status->value] ?? 0 }}</span>
                        </a>
                    @endforeach
                </div>
            </div>

            <div class="default-table-area mx-minus-1">
                <div class="table-responsive">
                    <table class="table align-middle">
                        <thead>
                            <tr>
                                <th scope="col" class="fw-medium">Order</th>
                                <th scope="col" class="fw-medium">Date</th>
                                <th scope="col" class="fw-medium">Reseller</th>
                                <th scope="col" class="fw-medium">Supplier</th>
                                <th scope="col" class="fw-medium">Market</th>
                                <th scope="col" class="fw-medium">Customer</th>
                                <th scope="col" class="fw-medium">Amount</th>
                                <th scope="col" class="fw-medium">Status</th>
                                <th scope="col" class="fw-medium">Courier</th>
                                <th scope="col" class="fw-medium">Waybill</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($orders as $order)
                                <tr
                                    data-order-number="{{ $formatter->orderNumber($order) }}"
                                    data-supplier="{{ $formatter->supplierName($order) ?? '' }}"
                                    data-courier="{{ $formatter->courierName($order) ?? '' }}"
                                    data-waybill="{{ $formatter->waybill($order) ?? '' }}"
                                    data-amount="{{ $formatter->amountLabel($order) ?? '' }}"
                                    data-status="{{ $formatter->statusValue($order) }}">
                                    <td class="text-body">
                                        <div class="fw-medium">{{ $formatter->orderNumber($order) }}</div>
                                        @if ($legacy = $formatter->legacyOrderNumber($order))
                                            <small class="text-muted">{{ $legacy }}</small>
                                        @endif
                                    </td>
                                    <td class="text-body">{{ $formatter->orderDate($order) ?? '—' }}</td>
                                    <td class="text-body">{{ $formatter->resellerName($order) ?? '—' }}</td>
                                    <td class="text-body">{{ $formatter->supplierName($order) ?? '—' }}</td>
                                    <td class="text-body">{{ $formatter->marketLabel($order) ?? '—' }}</td>
                                    <td class="text-body">{{ $formatter->customerName($order) ?? '—' }}</td>
                                    <td class="text-body">{{ $formatter->amountLabel($order) ?? '—' }}</td>
                                    <td class="text-body">
                                        <span class="text-secondary bg-secondary bg-opacity-10 fs-14 fw-normal d-inline-block default-badge">
                                            {{ $formatter->statusLabel($order) }}
                                        </span>
                                    </td>
                                    <td class="text-body">{{ $formatter->courierName($order) ?? '—' }}</td>
                                    <td class="text-body">{{ $formatter->waybill($order) ?? '—' }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="10" class="text-center text-muted py-5">No orders found.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                @include('partials.pagination', [
                    'paginator' => $orders,
                    'ariaLabel' => 'All orders pagination',
                ])
            </div>
        </div>
    </div>
@endsection

<style>
    .admin-order-filter-row {
        display: flex;
        flex-wrap: wrap;
        gap: 0.45rem;
    }

    .admin-order-filter-row .filter-chip {
        display: inline-flex;
        align-items: center;
        gap: 0.4rem;
        border: 1px solid var(--feeder-border);
        background: var(--feeder-surface-muted);
        color: var(--feeder-text);
        border-radius: 999px;
        padding: 0.35rem 0.85rem;
        font-size: 13px;
        font-weight: 600;
        line-height: 1.2;
        text-decoration: none;
    }

    .admin-order-filter-row .filter-chip .tab-count {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 1.35rem;
        height: 1.35rem;
        padding: 0 0.35rem;
        border-radius: 999px;
        background: var(--feeder-chip-bg);
        font-size: 11px;
    }

    .admin-order-filter-row .filter-chip.is-active {
        background: #ef4923;
        border-color: #ef4923;
        color: #fff;
    }

    .admin-order-filter-row .filter-chip.is-active .tab-count {
        background: rgba(0, 0, 0, 0.22);
        color: #fff;
    }
</style>
