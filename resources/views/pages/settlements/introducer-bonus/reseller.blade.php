@extends('layout_main.app')

@php
    $batches = $batches ?? [];
    $lines = $lines ?? null;
    $totals = $totals_by_currency ?? [];
    $name = trim(($reseller->profile?->first_name ?? '').' '.($reseller->profile?->last_name ?? ''));
    $name = $name !== '' ? $name : ($reseller->email ?: '#'.$reseller->id);
@endphp

@push('styles')
    @include('pages.settlements.suppliers.partials.styles')
@endpush

@section('content')
    <div class="main-content-container overflow-hidden supplier-settlement-ui" id="introducerBonusResellerDetailPage">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-2 mt-1">
            <div>
                <h3 class="mb-1">{{ $name }}</h3>
                <p class="fs-15 text-body mb-0">
                    {{ $reseller->uuid }}
                    @if ($reseller->email)
                        · {{ $reseller->email }}
                    @endif
                </p>
            </div>
            <a href="{{ route('settlements.introducer-bonus.batches') }}" class="btn btn-outline-secondary">Back to Bonus Settlements</a>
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
                    <a href="{{ route('settlements.introducer-bonus.batches') }}" class="text-decoration-none">
                        <span class="text-body fs-14 hover">Bonus Settlements</span>
                    </a>
                </li>
                <li class="breadcrumb-item active" aria-current="page">
                    <span class="text-secondary">{{ $name }}</span>
                </li>
            </ol>
        </nav>

        <div class="d-flex flex-wrap gap-3 mb-4" id="introducerBonusResellerDetailTotals">
            @forelse ($totals as $total)
                <div class="border rounded-10 p-3 bg-white">
                    <div class="detail-label">{{ $total['currency'] }}</div>
                    <div class="fs-14">Generated {{ $total['generated'] }}</div>
                    <div class="fs-14">Paid {{ $total['paid'] }}</div>
                    <div class="fs-14">Outstanding {{ $total['outstanding'] }}</div>
                </div>
            @empty
                <div class="alert alert-warning border mb-0" role="status">This reseller has no persisted introducer bonus lines.</div>
            @endforelse
        </div>

        <div class="card bg-white rounded-10 border border-white mb-4" id="introducerBonusResellerBatchHistory">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-0">Bonus settlement history</h4>
            </div>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Batch</th>
                            <th>Month</th>
                            <th>Generated</th>
                            <th>Own orders</th>
                            <th>Target</th>
                            <th>Direct-child orders</th>
                            <th>Rate</th>
                            <th>Amount</th>
                            <th>Currency</th>
                            <th>Payment</th>
                            <th>Paid on</th>
                            <th>Reference</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($batches as $batch)
                            <tr>
                                <td><a href="{{ route('settlements.introducer-bonus.batches.show', $batch['batch_uuid']) }}">{{ $batch['batch_number'] }}</a></td>
                                <td>{{ $batch['period'] }}</td>
                                <td>
                                    {{ $batch['generated_at'] }}
                                    <div class="fs-13 text-body">{{ $batch['generation_source'] }} · {{ $batch['generation_timezone'] }}</div>
                                </td>
                                <td>{{ $batch['own_qualifying_order_count'] === null ? 'Not recorded' : number_format((int) $batch['own_qualifying_order_count']) }}</td>
                                <td>{{ $batch['target_eligibility'] }}</td>
                                <td>{{ number_format((int) $batch['direct_child_order_count']) }}</td>
                                <td>{{ $batch['bonus_rate'] }}</td>
                                <td>{{ $batch['amount'] }}</td>
                                <td>{{ $batch['currency_code'] }}</td>
                                <td>
                                    <span class="status-badge {{ $batch['payment_status'] === 'Paid' ? 'is-paid' : 'is-unpaid' }}" id="introducerBonusResellerBatchStatus-{{ $batch['batch_number'] }}">
                                        {{ $batch['payment_status'] }}
                                    </span>
                                </td>
                                <td>{{ $batch['paid_on'] ?: 'Not recorded' }}</td>
                                <td>{{ $batch['payment_reference'] ?: 'Not recorded' }}</td>
                            </tr>
                        @empty
                            <tr id="introducerBonusResellerHistoryEmpty">
                                <td colspan="12" class="text-muted">No generated bonus batches for this reseller.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card bg-white rounded-10 border border-white mb-4">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-0">Bonus lines</h4>
            </div>
            <div class="table-responsive">
                <table class="table align-middle mb-0" id="introducerBonusResellerLines">
                    <thead>
                        <tr>
                            <th>Batch</th>
                            <th>Order</th>
                            <th>Business date</th>
                            <th>Rate</th>
                            <th>Amount</th>
                            <th>Currency</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($lines as $line)
                            <tr>
                                <td>
                                    @if ($line->batch)
                                        <a href="{{ route('settlements.introducer-bonus.batches.show', $line->batch) }}">{{ $line->batch->batch_number }}</a>
                                    @else
                                        #{{ $line->batch_id }}
                                    @endif
                                </td>
                                <td>{{ $line->order_number_snapshot ?: ('#'.$line->order_id) }}</td>
                                <td>{{ $line->business_date?->format('Y-m-d') }}</td>
                                <td>{{ $line->bonus_rate_snapshot }}</td>
                                <td>{{ $line->amount }}</td>
                                <td>{{ $line->currency_code_snapshot }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="text-muted">No bonus lines.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($lines instanceof \Illuminate\Contracts\Pagination\Paginator && $lines->hasPages())
                <div class="p-20">{{ $lines->links() }}</div>
            @endif
        </div>
    </div>
@endsection
