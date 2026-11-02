@extends('layout_main.app')

@php
    $page = $page ?? [];
    $result = $result ?? null;
    $history = $history ?? null;
    $markets = $page['markets'] ?? [];
    $resultMarkets = is_array($result) ? ($result['markets'] ?? []) : [];
    $outcome = is_array($result) ? (string) ($result['outcome'] ?? '') : '';
    $alertClass = match ($outcome) {
        'success' => 'alert-success',
        'failed' => 'alert-danger',
        'busy' => 'alert-warning',
        default => 'alert-warning',
    };
    $totals = $page['totals_by_currency'] ?? [];
    $resultTotals = is_array($result) ? ($result['totals_by_currency'] ?? []) : [];
    $lastAutomatic = $page['last_automatic_generation'] ?? null;
@endphp

@push('styles')
    @include('pages.settlements.suppliers.partials.styles')
@endpush

@section('content')
    <div class="main-content-container overflow-hidden supplier-settlement-ui" id="adminIntroducerBonusMonthlyGenerationPage">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-2 mt-1">
            <div>
                <h3 class="mb-1">{{ $page['generation_type'] ?? 'Monthly introducer bonus' }}</h3>
                <p class="fs-15 text-body mb-0">Bonus Generation for the previous completed month in each market.</p>
            </div>
            <a href="{{ route('settlements.introducer-bonus.batches') }}" class="btn btn-outline-secondary">Bonus Settlements</a>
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
                    <span class="text-body fs-14">Introducer Bonus</span>
                </li>
                <li class="breadcrumb-item active" aria-current="page">
                    <span class="text-secondary">Bonus Generation</span>
                </li>
            </ol>
        </nav>

        @if ($errors->any())
            <div class="alert alert-danger border mb-3" role="alert">
                <ul class="mb-0">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if (is_array($result))
            <div class="alert {{ $alertClass }} border mb-3" role="alert" id="adminIntroducerBonusMonthlyGenerationPageResult">
                <div class="fw-semibold mb-1">{{ $result['message'] ?? 'Generation finished.' }}</div>
                <div class="fs-14">
                    Success {{ (int) ($result['success_market_count'] ?? 0) }},
                    skipped {{ (int) ($result['skipped_market_count'] ?? 0) }},
                    failed {{ (int) ($result['failed_market_count'] ?? 0) }}.
                    @if (array_key_exists('generated_batch_count', $result))
                        Generated batches {{ (int) $result['generated_batch_count'] }},
                        eligible introducers {{ (int) ($result['eligible_introducer_count'] ?? 0) }},
                        bonus lines {{ (int) ($result['bonus_line_count'] ?? 0) }}.
                    @endif
                </div>
                @if ($resultTotals !== [])
                    <div class="fs-14 mt-1" id="introducerBonusGenerationResultTotals">
                        Totals:
                        @foreach ($resultTotals as $index => $total)
                            @if ($index > 0)<span class="text-muted"> · </span>@endif
                            <span>{{ $total['currency'] }} {{ number_format((float) $total['amount'], 2) }}</span>
                        @endforeach
                    </div>
                @endif
            </div>

            @if ($resultMarkets !== [])
                <div class="card bg-white rounded-10 border border-white mb-4">
                    <div class="p-20 border-bottom">
                        <h4 class="fs-18 mb-0">Generation result</h4>
                    </div>
                    <div class="default-table-area table-contact-list mx-0 p-20">
                        <div class="table-responsive">
                            <table class="table align-middle w-100">
                                <thead>
                                    <tr>
                                        <th scope="col" class="fw-medium">Market</th>
                                        <th scope="col" class="fw-medium">Period</th>
                                        <th scope="col" class="fw-medium">Status</th>
                                        <th scope="col" class="fw-medium">Detail</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($resultMarkets as $row)
                                        <tr>
                                            <td>{{ $row['market_code'] ?? '' }}</td>
                                            <td>{{ $row['period'] ?? '' }}</td>
                                            <td>{{ $row['status'] ?? '' }}</td>
                                            <td>
                                                <div>{{ $row['detail'] ?? '' }}</div>
                                                @if (($row['error_code'] ?? '') !== '' || ($row['error_message'] ?? '') !== '')
                                                    <div class="fs-13 text-danger">{{ trim(($row['error_code'] ?? '').' '.($row['error_message'] ?? '')) }}</div>
                                                @endif
                                                @foreach (array_slice($row['exceptions'] ?? [], 0, 20) as $exceptionLine)
                                                    <div class="fs-13">{{ $exceptionLine }}</div>
                                                @endforeach
                                                @if (count($row['exceptions'] ?? []) > 20)
                                                    <div class="fs-13 text-body">{{ count($row['exceptions']) - 20 }} more exceptions were omitted from this page.</div>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            @endif
        @endif

        <div class="alert alert-light border mb-3" role="note">
            <div class="fw-semibold fs-14 mb-1">{{ $page['schedule'] ?? '' }}</div>
            <p class="fs-13 text-body mb-0">{{ $page['warning'] ?? '' }}</p>
        </div>

        <div class="card bg-white rounded-10 border border-white mb-4" id="introducerBonusEligibleSummary">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-1">Eligible bonus preview</h4>
                <div class="fs-13 text-body">
                    Calculated by the monthly introducer bonus service for the previous completed month in each market timezone.
                    LKR and MYR stay separate. Opening this page does not generate a batch or record a payment.
                </div>
            </div>
            <div class="p-20">
                <div class="row g-3 mb-3">
                    <div class="col-sm-6 col-xl-3">
                        <div class="border rounded-10 p-3 h-100">
                            <div class="detail-label">Eligible introducers</div>
                            <div class="detail-value" id="introducerBonusEligibleIntroducerCount">
                                {{ number_format((int) ($page['eligible_introducer_count'] ?? 0)) }}
                            </div>
                        </div>
                    </div>
                    <div class="col-sm-6 col-xl-3">
                        <div class="border rounded-10 p-3 h-100">
                            <div class="detail-label">Qualifying direct-child orders</div>
                            <div class="detail-value" id="introducerBonusDirectChildOrderCount">
                                {{ number_format((int) ($page['direct_child_order_count'] ?? 0)) }}
                            </div>
                        </div>
                    </div>
                    <div class="col-sm-6 col-xl-3">
                        <div class="border rounded-10 p-3 h-100">
                            <div class="detail-label">Total bonus payable</div>
                            <div class="detail-value text-break" id="introducerBonusEligibleTotals">
                                @forelse ($totals as $index => $total)
                                    @if ($index > 0)<span class="text-muted"> · </span>@endif
                                    <span>{{ $total['currency'] }} {{ number_format((float) $total['amount'], 2) }}</span>
                                @empty
                                    <span>No payable amount</span>
                                @endforelse
                            </div>
                        </div>
                    </div>
                    <div class="col-sm-6 col-xl-3">
                        <div class="border rounded-10 p-3 h-100">
                            <div class="detail-label">Last automatic generation</div>
                            <div class="detail-value text-break" id="introducerBonusLastAutomaticGeneration">
                                @if (is_array($lastAutomatic) && ($lastAutomatic['generated_at'] ?? '') !== '')
                                    {{ $lastAutomatic['generated_at'] }}
                                    <span class="fs-13 text-body">({{ $lastAutomatic['timezone'] ?? '' }})</span>
                                @else
                                    Not recorded
                                @endif
                            </div>
                        </div>
                    </div>
                </div>

                @if ($markets === [])
                    <div class="alert alert-warning border mb-0" id="introducerBonusGenerationMarketsEmpty" role="status">
                        No eligible markets.
                    </div>
                @endif
            </div>
        </div>

        @foreach ($markets as $market)
            <div class="card bg-white rounded-10 border border-white mb-4" id="introducerBonusGenerationMarket-{{ $market['market_code'] ?? 'market' }}">
                <div class="p-20 border-bottom">
                    <h4 class="fs-18 mb-1">{{ $market['market_name'] ?? $market['market_code'] ?? 'Market' }} · {{ $market['period'] ?? '' }}</h4>
                    <div class="fs-13 text-body">
                        {{ $market['market_code'] ?? '' }} · {{ $market['timezone'] ?? '' }}
                        · Eligible introducers {{ number_format((int) ($market['eligible_introducer_count'] ?? 0)) }}
                        · Direct-child orders {{ number_format((int) ($market['direct_child_order_count'] ?? 0)) }}
                        · Payable {{ $market['currency_code'] ?? '' }} {{ number_format((float) ($market['payable_total'] ?? 0), 2) }}
                        · Batch {{ $market['batch_status'] ?? 'Unknown' }}
                        · Payment {{ $market['payment_status'] ?? 'Unknown' }}
                    </div>
                </div>
                <div class="p-20">
                    <p class="fs-13 text-body mb-3">{{ $market['summary'] ?? '' }} Existing batch: {{ $market['existing'] ?? '' }}</p>
                    @if (($market['error'] ?? null) !== null && $market['error'] !== '')
                        <div class="alert alert-danger border" role="alert">{{ $market['error'] }}</div>
                    @endif
                    @if ((int) ($market['below_target_count'] ?? 0) > 0)
                        <p class="fs-13 text-body">
                            {{ number_format((int) $market['below_target_count']) }} introducer(s) are below the
                            {{ number_format((int) ($page['monthly_target'] ?? 1000)) }} own-order target and are not payable.
                        </p>
                    @endif

                    @if (! array_key_exists('introducers', $market))
                        {{-- Shared generation-page fixtures may omit the detailed rows. --}}
                    @elseif ($market['introducers'] === [])
                        <div class="alert alert-warning border mb-0" role="status">
                            No eligible introducers are payable for {{ $market['market_code'] ?? 'this market' }} in {{ $market['period'] ?? 'this month' }}.
                        </div>
                    @else
                        <div class="table-responsive">
                            <table class="table align-middle mb-0" id="introducerBonusEligiblePreviewTable-{{ $market['market_code'] ?? 'market' }}">
                                <thead>
                                    <tr>
                                        <th>Introducer reseller</th>
                                        <th>Market</th>
                                        <th>Own qualifying orders</th>
                                        <th>Monthly target</th>
                                        <th>Direct-child orders</th>
                                        <th>Bonus rate</th>
                                        <th>Bonus amount</th>
                                        <th>Currency</th>
                                        <th>Batch / payment</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($market['introducers'] as $introducer)
                                        <tr>
                                            <td>
                                                <div class="fw-semibold">{{ $introducer['introducer_name'] }}</div>
                                                <div class="fs-13 text-body">#{{ $introducer['introducer_user_id'] }}</div>
                                            </td>
                                            <td>{{ $introducer['market_code'] }}</td>
                                            <td>{{ number_format((int) $introducer['own_qualifying_order_count']) }}</td>
                                            <td>{{ $introducer['target_eligibility'] }}</td>
                                            <td>{{ number_format((int) $introducer['direct_child_order_count']) }}</td>
                                            <td>{{ $introducer['bonus_rate'] }}</td>
                                            <td>{{ number_format((float) $introducer['amount'], 2) }}</td>
                                            <td>{{ $introducer['currency_code'] }}</td>
                                            <td>{{ $introducer['batch_status'] }} · {{ $introducer['payment_status'] }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </div>
        @endforeach

        <div class="card bg-white rounded-10 border border-white mb-4" id="introducerBonusManualGenerationCard">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-1">Generate Monthly Bonuses</h4>
                <div class="fs-13 text-body">
                    No date is selected. Each market uses its previous completed business month.
                    An existing batch for that month is left unchanged. Resellers are not marked as paid.
                </div>
            </div>
            <div class="p-20">
                <form
                    id="introducerBonusMonthlyGenerationForm"
                    method="POST"
                    action="{{ route('settlements.introducer-bonus.monthly-generation.run') }}"
                    onsubmit="return window.feederIntroducerBonusConfirmGenerate(this);"
                >
                    @csrf
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="confirm_generate" value="1" id="introducerBonusMonthlyGenerationConfirm" required>
                        <label class="form-check-label" for="introducerBonusMonthlyGenerationConfirm">
                            I confirm generation of the previous completed month for every eligible market.
                            Expected eligible introducers: {{ number_format((int) ($page['eligible_introducer_count'] ?? 0)) }}.
                            Direct-child orders: {{ number_format((int) ($page['direct_child_order_count'] ?? 0)) }}.
                            @if ($totals !== [])
                                Totals:
                                @foreach ($totals as $total)
                                    {{ $total['currency'] }} {{ number_format((float) $total['amount'], 2) }}
                                @endforeach.
                            @endif
                            This does not record a payment.
                        </label>
                    </div>
                    @error('confirm_generate')
                        <div class="text-danger fs-13 mb-2">{{ $message }}</div>
                    @enderror
                    <button type="submit" class="btn btn-primary text-white" id="introducerBonusMonthlyGenerationButton" data-generate-now>
                        Generate Monthly Bonuses
                    </button>
                </form>
            </div>
        </div>

        <div class="card bg-white rounded-10 border border-white mb-4" id="introducerBonusGenerationHistory">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-1">Previous generation batches</h4>
                <div class="fs-13 text-body">Historical batches stay as they were generated. A later unpaid batch is not added to a new month.</div>
            </div>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Batch</th>
                            <th>Month</th>
                            <th>Market</th>
                            <th>Currency</th>
                            <th>Introducers</th>
                            <th>Lines</th>
                            <th>Bonus amount</th>
                            <th>Generated</th>
                            <th>Method</th>
                            <th>Payment</th>
                        </tr>
                    </thead>
                    <tbody>
                        @if ($history === null)
                            <tr id="introducerBonusGenerationHistoryUnavailable">
                                <td colspan="10" class="text-muted">Generation history is unavailable.</td>
                            </tr>
                        @elseif ($history->total() === 0)
                            <tr id="introducerBonusGenerationHistoryEmpty">
                                <td colspan="10" class="text-muted">No monthly introducer bonus batches have been generated.</td>
                            </tr>
                        @else
                            @foreach ($history as $batch)
                                <tr>
                                    <td><a href="{{ route('settlements.introducer-bonus.batches.show', $batch) }}">{{ $batch->batch_number }}</a></td>
                                    <td>{{ sprintf('%04d-%02d', $batch->period_year, $batch->period_month) }}</td>
                                    <td>{{ $batch->market_code_snapshot }}</td>
                                    <td>{{ $batch->currency_code_snapshot }}</td>
                                    <td>{{ number_format((int) ($batch->introducer_count ?? 0)) }}</td>
                                    <td>{{ number_format((int) $batch->line_count) }}</td>
                                    <td>{{ $batch->payable_total }}</td>
                                    <td>{{ $batch->generated_at?->timezone((string) ($batch->timezone_snapshot ?: 'UTC'))->format('Y-m-d H:i') }}</td>
                                    <td>{{ $batch->generation_source === 'SCHEDULED' ? 'Automatic' : ($batch->generation_source === 'MANUAL' ? 'Manual' : ($batch->generation_source ?: 'Not recorded')) }}</td>
                                    <td>
                                        <span class="status-badge {{ $batch->status === 'PAID' ? 'is-paid' : 'is-unpaid' }}">
                                            {{ $batch->status === 'PAID' ? 'Paid' : 'Generated, unpaid' }}
                                        </span>
                                    </td>
                                </tr>
                            @endforeach
                        @endif
                    </tbody>
                </table>
            </div>
            @if ($history instanceof \Illuminate\Contracts\Pagination\Paginator && $history->hasPages())
                <div class="p-20">{{ $history->links() }}</div>
            @endif
        </div>
    </div>
@endsection

@push('scripts')
    <script>
        window.feederIntroducerBonusConfirmGenerate = function (form) {
            const button = form.querySelector('[data-generate-now]');
            const confirmed = window.confirm('Generate monthly introducer bonuses for the previous completed month in each market? Existing batches stay unchanged, and no payment is recorded.');
            if (confirmed && button) {
                button.disabled = true;
            }
            return confirmed;
        };
    </script>
@endpush
