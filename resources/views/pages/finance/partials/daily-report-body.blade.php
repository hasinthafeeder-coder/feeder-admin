@if ($reportError)
    <div class="p-20">
        <div class="alert alert-danger border mb-0" role="alert">{{ $reportError }}</div>
    </div>
@elseif (! is_array($report) || ! ($report['available'] ?? false))
    <div class="p-20">
        <div class="alert alert-danger border mb-0" role="alert">
            {{ is_array($report) ? ($report['unavailable_reason'] ?? 'The day report is not available. No amounts are shown.') : 'The day report is not available. No amounts are shown.' }}
        </div>
    </div>
@else
    @if (($report['partial_reasons'] ?? []) !== [] || ($report['notices'] ?? []) !== [])
        <div class="p-20 pb-0">
            @foreach ($report['partial_reasons'] as $reason)
                <p class="fs-13 text-body mb-2">{{ $reason }}</p>
            @endforeach
            @foreach ($report['notices'] as $notice)
                <p class="fs-13 text-body mb-2">{{ $notice }}</p>
            @endforeach
        </div>
    @endif

    <div class="default-table-area mx-minus-1" aria-busy="false" id="financialDailyReportTable">
        <div class="table-responsive">
            <table class="table align-middle mb-0 finance-daily-table">
                <thead>
                    <tr>
                        <th scope="col" class="fw-medium">Business date</th>
                        <th scope="col" class="fw-medium">
                            <span class="is-latest-details">Total income</span>
                            <span class="is-next-payment">Next payment income</span>
                        </th>
                        <th scope="col" class="fw-medium">
                            <span class="is-latest-details">Service charge</span>
                            <span class="is-next-payment">Next payment service charge</span>
                        </th>
                        <th scope="col" class="fw-medium">
                            <span class="is-latest-details">Fine charges</span>
                            <span class="is-next-payment">Next payment fine charges</span>
                        </th>
                        <th scope="col" class="fw-medium">
                            <span class="is-latest-details">Return charges</span>
                            <span class="is-next-payment">Next payment return charges</span>
                        </th>
                        <th scope="col" class="fw-medium">
                            <span class="is-latest-details">Courier charges</span>
                            <span class="is-next-payment">Next payment courier charges</span>
                        </th>
                        <th scope="col" class="fw-medium">
                            <span class="is-latest-details">Supplier settlement</span>
                            <span class="is-next-payment">Next payment supplier settlement</span>
                        </th>
                        <th scope="col" class="fw-medium">
                            <span class="is-latest-details">Reseller settlement</span>
                            <span class="is-next-payment">Next payment reseller settlement</span>
                        </th>
                        <th scope="col" class="fw-medium">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($days as $row)
                        @php
                            $businessDate = (string) $row['date'];
                            $businessDateLabel = preg_match('/^\d{4}-\d{2}-\d{2}$/', $businessDate) === 1
                                ? \Carbon\CarbonImmutable::createFromFormat('Y-m-d', $businessDate)->format('d M Y')
                                : $businessDate;
                        @endphp
                        <tr class="finance-day-row" data-business-date="{{ $businessDate }}">
                            <td class="fw-medium text-body text-nowrap" data-print-label-latest="Business date" data-print-label-next="Business date">
                                <div class="finance-print-source" title="{{ $businessDate }}">{{ $businessDateLabel }}</div>
                            </td>
                            <td data-print-label-latest="Total income" data-print-label-next="Next payment income">
                                @include('pages.finance.partials.metric-cell', ['row' => $row, 'metric' => 'income'])
                            </td>
                            <td data-print-label-latest="Service charge" data-print-label-next="Next payment service charge">
                                @include('pages.finance.partials.metric-cell', ['row' => $row, 'metric' => 'service_charge'])
                            </td>
                            <td data-print-label-latest="Fine charges" data-print-label-next="Next payment fine charges">
                                @include('pages.finance.partials.metric-cell', ['row' => $row, 'metric' => 'fine'])
                            </td>
                            <td data-print-label-latest="Return charges" data-print-label-next="Next payment return charges">
                                @include('pages.finance.partials.metric-cell', ['row' => $row, 'metric' => 'return_charge'])
                            </td>
                            <td data-print-label-latest="Courier charges" data-print-label-next="Next payment courier charges">
                                @include('pages.finance.partials.metric-cell', ['row' => $row, 'metric' => 'courier'])
                            </td>
                            <td data-print-label-latest="Supplier settlement" data-print-label-next="Next payment supplier settlement">
                                @include('pages.finance.partials.metric-cell', ['row' => $row, 'metric' => 'supplier', 'paid' => 'supplier'])
                            </td>
                            <td data-print-label-latest="Reseller settlement" data-print-label-next="Next payment reseller settlement">
                                @include('pages.finance.partials.metric-cell', ['row' => $row, 'metric' => 'reseller', 'paid' => 'reseller'])
                            </td>
                            <td class="finance-day-actions">
                                <div class="finance-day-action-group">
                                    <button type="button" class="btn btn-light border btn-sm finance-day-view" aria-label="View" title="View">
                                        <i class="ri-eye-line" aria-hidden="true"></i>
                                    </button>
                                    <button type="button" class="btn btn-light border btn-sm finance-day-print" aria-label="Print" title="Print">
                                        <i class="ri-printer-line" aria-hidden="true"></i>
                                    </button>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="text-center text-muted py-5">No records</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($days !== null)
            @include('partials.pagination', [
                'paginator' => $days,
                'ariaLabel' => 'Day-wise financial report pagination',
            ])
        @endif
    </div>
@endif
