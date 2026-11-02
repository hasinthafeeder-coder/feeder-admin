@extends('layout_main.app')

@php
    $introducers = $introducers ?? collect();
    $paymentStatus = $batch->status === 'PAID' ? 'Paid' : 'Generated, unpaid';
    $generationMethod = $batch->generation_source === 'SCHEDULED'
        ? 'Automatic'
        : ($batch->generation_source === 'MANUAL' ? 'Manual' : ($batch->generation_source ?: 'Not recorded'));
@endphp

@push('styles')
    @include('pages.settlements.suppliers.partials.styles')
@endpush

@section('content')
    <div class="main-content-container overflow-hidden supplier-settlement-ui" id="introducerBonusBatchDetailPage">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-2 mt-1">
            <div>
                <h3 class="mb-1">{{ $batch->batch_number }}</h3>
                <p class="fs-15 text-body mb-0">
                    {{ $batch->market_code_snapshot }}
                    {{ sprintf('%04d-%02d', $batch->period_year, $batch->period_month) }}
                    · {{ $batch->currency_code_snapshot }}
                    · {{ $paymentStatus }}
                </p>
            </div>
            <a href="{{ route('settlements.introducer-bonus.batches') }}" class="btn btn-outline-secondary">Back to Bonus Settlements</a>
        </div>

        @if (session('success'))
            <div class="alert alert-success border mb-3" role="alert">{{ session('success') }}</div>
        @endif
        @if ($errors->any())
            <div class="alert alert-danger border mb-3" role="alert">
                <ul class="mb-0">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="card bg-white rounded-10 border border-white mb-4">
            <div class="p-20">
                <div class="row g-3">
                    <div class="col-md-3">
                        <div class="text-muted fs-14">Snapshotted rate</div>
                        <div class="fw-semibold">{{ $batch->bonus_rate_snapshot }} {{ $batch->currency_code_snapshot }}</div>
                    </div>
                    <div class="col-md-3">
                        <div class="text-muted fs-14">Payable total</div>
                        <div class="fw-semibold">{{ $batch->payable_total }} {{ $batch->currency_code_snapshot }}</div>
                    </div>
                    <div class="col-md-3">
                        <div class="text-muted fs-14">Lines</div>
                        <div class="fw-semibold">{{ $batch->line_count }}</div>
                    </div>
                    <div class="col-md-3">
                        <div class="text-muted fs-14">Generated</div>
                        <div class="fw-semibold">{{ $batch->generated_at?->format('Y-m-d H:i') }}</div>
                        <div class="fs-13 text-body">{{ $generationMethod }}</div>
                    </div>
                    <div class="col-md-3">
                        <div class="text-muted fs-14">Settlement</div>
                        <div class="fw-semibold">
                            <span class="status-badge {{ $batch->status === 'PAID' ? 'is-paid' : 'is-unpaid' }}">{{ $paymentStatus }}</span>
                        </div>
                    </div>
                </div>
                @if ($batch->rebuilt_at)
                    <p class="fs-14 text-muted mt-3 mb-0">
                        Rebuilt {{ $batch->rebuild_count }} time(s). Last rebuild {{ $batch->rebuilt_at->format('Y-m-d H:i') }}.
                    </p>
                @endif
            </div>
        </div>

        <div class="card bg-white rounded-10 border border-white mb-4" id="introducerBonusBatchIntroducers">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-0">Introducers</h4>
            </div>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Introducer</th>
                            <th>Own qualifying orders</th>
                            <th>Target eligibility</th>
                            <th>Direct-child orders</th>
                            <th>Rate</th>
                            <th>Amount</th>
                            <th>Payment</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($introducers as $introducer)
                            <tr>
                                <td>
                                    @if ($introducer['uuid'] !== '')
                                        <a href="{{ route('settlements.introducer-bonus.resellers.show', $introducer['uuid']) }}">{{ $introducer['name'] }}</a>
                                    @else
                                        {{ $introducer['name'] }}
                                    @endif
                                </td>
                                <td>{{ $introducer['own_qualifying_order_count'] === null ? 'Not recorded' : number_format((int) $introducer['own_qualifying_order_count']) }}</td>
                                <td>{{ $introducer['target_eligibility'] }}</td>
                                <td>{{ number_format((int) $introducer['direct_child_order_count']) }}</td>
                                <td>{{ $introducer['bonus_rate'] }} {{ $introducer['currency_code'] }}</td>
                                <td>{{ $introducer['amount'] }} {{ $introducer['currency_code'] }}</td>
                                <td>{{ $introducer['payment_status'] }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="text-muted">No introducers on this batch.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        @if ($batch->payment)
            <div class="card bg-white rounded-10 border border-white mb-4" id="introducerBonusPaymentRecord">
                <div class="p-20">
                    <h4 class="fs-18 mb-2">Full payment recorded</h4>
                    <p class="mb-1">{{ $batch->payment->amount }} {{ $batch->payment->currency_code_snapshot }}</p>
                    <p class="mb-1">Paid on {{ $batch->payment->paid_on?->format('Y-m-d') }}</p>
                    <p class="mb-1">Reference {{ $batch->payment->reference }}</p>
                    <p class="mb-0 text-muted fs-14">
                        Recorded {{ $batch->payment->recorded_at?->format('Y-m-d H:i') }}
                        @if ($batch->payment->recordedBy)
                            by {{ $batch->payment->recordedBy->email }}
                        @endif
                    </p>
                </div>
            </div>
        @endif

        @if (! $batch->payment && $canGenerate)
            <div class="card bg-white rounded-10 border border-white mb-4">
                <div class="p-20">
                    <h4 class="fs-18 mb-2">Rebuild unpaid batch</h4>
                    <p class="fs-14 text-body">
                        Rebuild replaces every line from the current qualifying orders and the current market rate.
                        A recorded payment makes this batch immutable.
                    </p>
                    <form id="introducerBonusRebuildForm" method="POST"
                        action="{{ route('settlements.introducer-bonus.batches.rebuild', $batch) }}"
                        onsubmit="return window.confirm('Rebuild this unpaid batch from the current qualifying orders? A paid batch cannot be rebuilt.');">
                        @csrf
                        <div class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" name="confirm_rebuild" value="1" id="confirmIntroducerBonusRebuild" required>
                            <label class="form-check-label" for="confirmIntroducerBonusRebuild">
                                Replace the unpaid lines for this market and month.
                            </label>
                        </div>
                        <button type="submit" class="btn btn-outline-primary">Rebuild batch</button>
                    </form>
                </div>
            </div>
        @endif

        @if (! $batch->payment && $canRecordPayment)
            <div class="card bg-white rounded-10 border border-white mb-4">
                <div class="p-20">
                    <h4 class="fs-18 mb-2">Record full payment</h4>
                    <p class="fs-14 text-body">
                        The amount and currency must match the batch total exactly. Partial payment is rejected, and the batch cannot be paid twice.
                    </p>
                    <form id="introducerBonusPaymentForm" method="POST"
                        action="{{ route('settlements.introducer-bonus.batches.payment', $batch) }}" class="row g-3"
                        onsubmit="return window.confirm('Record the full payment for this generated batch? This cannot be recorded twice.');">
                        @csrf
                        <div class="col-md-3">
                            <label class="form-label" for="introducerBonusPaymentAmount">Amount</label>
                            <input class="form-control" id="introducerBonusPaymentAmount" name="amount"
                                value="{{ old('amount', $batch->payable_total) }}" required>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label" for="introducerBonusPaymentCurrency">Currency</label>
                            <input class="form-control" id="introducerBonusPaymentCurrency" name="currency_code"
                                value="{{ old('currency_code', $batch->currency_code_snapshot) }}" maxlength="3" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="introducerBonusPaidOn">Paid date</label>
                            <input class="form-control" id="introducerBonusPaidOn" type="date" name="paid_on"
                                value="{{ old('paid_on') }}" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label" for="introducerBonusPaymentReference">Reference</label>
                            <input class="form-control" id="introducerBonusPaymentReference" name="reference" maxlength="100"
                                value="{{ old('reference') }}" required>
                        </div>
                        <div class="col-12">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="confirm_payment" value="1" id="confirmIntroducerBonusPayment" required>
                                <label class="form-check-label" for="confirmIntroducerBonusPayment">
                                    This is the full {{ $batch->payable_total }} {{ $batch->currency_code_snapshot }} payment for the batch.
                                </label>
                            </div>
                        </div>
                        <div class="col-12">
                            <button type="submit" class="btn btn-primary text-white">Record full payment</button>
                        </div>
                    </form>
                </div>
            </div>
        @endif

        <div class="card bg-white rounded-10 border border-white mb-4">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-0">Bonus lines</h4>
            </div>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Order</th>
                            <th>Introducer</th>
                            <th>Relationship</th>
                            <th>Business date</th>
                            <th>Rate</th>
                            <th>Amount</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($lines as $line)
                            <tr>
                                <td>{{ $line->order_number_snapshot ?: ('#'.$line->order_id) }}</td>
                                <td>
                                    {{ trim(($line->introducer?->profile?->first_name ?? '').' '.($line->introducer?->profile?->last_name ?? '')) ?: ('#'.$line->introducer_user_id) }}
                                </td>
                                <td>#{{ $line->referral_relationship_id }}</td>
                                <td>{{ $line->business_date?->format('Y-m-d') }}</td>
                                <td>{{ $line->bonus_rate_snapshot }} {{ $line->currency_code_snapshot }}</td>
                                <td>{{ $line->amount }} {{ $line->currency_code_snapshot }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="text-muted">No bonus lines.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($lines->hasPages())
                <div class="p-20">{{ $lines->links() }}</div>
            @endif
        </div>

        <div class="card bg-white rounded-10 border border-white mb-4">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-0">Audit</h4>
            </div>
            <ul class="list-group list-group-flush">
                @forelse ($batch->events as $event)
                    <li class="list-group-item">
                        <span class="fw-semibold">{{ str_replace('_', ' ', $event->event_type) }}</span>
                        <span class="text-muted fs-14">
                            {{ $event->created_at?->format('Y-m-d H:i') }}
                            @if ($event->actor)
                                by {{ $event->actor->email }}
                            @endif
                        </span>
                    </li>
                @empty
                    <li class="list-group-item text-muted">No audit events.</li>
                @endforelse
            </ul>
        </div>
    </div>
@endsection
