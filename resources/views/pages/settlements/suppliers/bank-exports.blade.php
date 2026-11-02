@extends('layout_main.app')

@php
    $exports = $exports ?? null;
    $displayActor = $displayActor ?? static fn (?object $user): string => '—';
    $isExportDownloadable = $isExportDownloadable ?? static fn ($export): bool => false;
@endphp

@push('styles')
    @include('pages.settlements.suppliers.partials.styles')
@endpush

@section('content')
    <div class="main-content-container overflow-hidden supplier-settlement-ui" id="adminSupplierSettlementBankExportsPage">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-2 mt-1">
            <div>
                <h3 class="mb-1">Bank Exports</h3>
                <p class="fs-15 text-body mb-0">
                    Export history, status, version, exceptions, and workbook availability. An export is not a confirmed transfer.
                </p>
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
                    <span class="text-body fs-14">Settlements</span>
                </li>
                <li class="breadcrumb-item active" aria-current="page">
                    <span class="text-secondary">Bank Exports</span>
                </li>
            </ol>
        </nav>

        <div class="card bg-white rounded-10 border border-white mb-4">
            <div class="p-20 border-bottom d-flex justify-content-between align-items-start flex-wrap gap-2">
                <div>
                    <h4 class="fs-18 mb-1">Export History</h4>
                    <div class="fs-13 text-body">Currency-scoped workbook attempts linked to settlement batches.</div>
                </div>
            </div>
            <div class="p-20">
                @if ($exports && $exports->total() > 0)
                    <div class="default-table-area table-contact-list mb-4">
                        <div class="table-responsive">
                        <table class="table align-middle w-100">
                            <thead>
                                <tr>
                                    <th scope="col" class="fw-medium">Batch</th>
                                    <th scope="col" class="fw-medium">Currency</th>
                                    <th scope="col" class="fw-medium">Status</th>
                                    <th scope="col" class="fw-medium">Version</th>
                                    <th scope="col" class="fw-medium">Attempt</th>
                                    <th scope="col" class="fw-medium">Exceptions</th>
                                    <th scope="col" class="fw-medium">Generated</th>
                                    <th scope="col" class="fw-medium text-end">Workbook</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($exports as $export)
                                    @php
                                        $canDownload = $isExportDownloadable($export) && $export->batch !== null;
                                        $downloadUrl = $canDownload
                                            ? route('settlements.suppliers.batches.exports.download', [$export->batch, $export])
                                            : null;
                                    @endphp
                                    <tr>
                                        <td class="text-body">
                                            <a href="{{ route('settlements.suppliers.bank-exports.show', $export) }}" class="text-decoration-none">
                                                {{ $export->batch?->batch_number ?? '—' }}
                                            </a>
                                        </td>
                                        <td class="text-body">{{ $export->currency_code_snapshot }}</td>
                                        <td><span class="status-badge is-{{ strtolower((string) $export->status) }}">{{ $export->status }}</span></td>
                                        <td class="text-body">{{ $export->ready_version ?? '—' }}</td>
                                        <td class="text-body">{{ $export->attempt_number }}</td>
                                        <td class="text-body">{{ number_format((int) $export->exceptions_count) }}</td>
                                        <td class="text-body">{{ optional($export->generated_at)->format('Y-m-d H:i') ?? '—' }}</td>
                                        <td class="text-end">
                                            @if ($downloadUrl)
                                                <a
                                                    href="{{ $downloadUrl }}"
                                                    class="btn btn-sm btn-light border"
                                                    title="Download READY {{ $export->currency_code_snapshot }} bank workbook"
                                                    aria-label="Download READY {{ $export->currency_code_snapshot }} bank workbook for {{ $export->batch?->batch_number ?? 'batch' }}"
                                                >
                                                    Download
                                                </a>
                                            @elseif ($export->status === 'FAILED')
                                                <span class="text-muted fs-12" title="Failed export workbooks cannot be downloaded. Export status is not payment confirmation.">Not downloadable</span>
                                            @elseif ($export->status === 'SUPERSEDED' || $export->superseded_at !== null)
                                                <span class="text-muted fs-12" title="Superseded exports cannot be downloaded. Export status is not payment confirmation.">Not downloadable</span>
                                            @else
                                                <span class="text-muted fs-12" title="No READY workbook file is available for download.">No valid workbook file</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    </div>
                    @include('partials.system-list-pagination', [
                        'paginator' => $exports,
                        'ariaLabel' => 'Supplier bank export pages',
                    ])
                @else
                    <div class="text-center text-muted py-4">No bank exports found</div>
                @endif
            </div>
        </div>
    </div>
@endsection
