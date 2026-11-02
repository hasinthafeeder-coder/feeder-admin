@extends('layout_main.app')

@php
    $designations = $designations ?? null;
    $recentAccounts = $recentAccounts ?? collect();
    $maskAccountNumber = $maskAccountNumber ?? static fn (?string $number): string => '—';
    $displayActor = $displayActor ?? static fn (?object $user): string => '—';
@endphp

@push('styles')
    @include('pages.settlements.suppliers.partials.styles')
@endpush

@section('content')
    <div class="main-content-container overflow-hidden supplier-settlement-ui" id="adminSupplierSettlementBankAccountsPage">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-2 mt-1">
            <div>
                <h3 class="mb-1">Supplier Bank Accounts</h3>
                <p class="fs-15 text-body mb-0">
                    Supplier registered bank accounts used as beneficiaries on settlement payment-instruction workbooks.
                    Feeder does not hold or transfer funds; payments are completed manually outside the system.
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
                    <span class="text-secondary">Supplier Bank Accounts</span>
                </li>
            </ol>
        </nav>

        <div class="alert alert-light border mb-3" role="note">
            <div class="fw-semibold fs-14 mb-1">Manual settlement payments</div>
            <p class="fs-13 text-body mb-0">
                Settlement workbooks list supplier beneficiary details from each company's registered
                <code>company_bank_accounts</code> row. A platform/Admin origin account is not required.
                Historical <span class="role-chip">PLATFORM_ORIGIN</span> /
                <span class="role-chip is-beneficiary">SUPPLIER_BENEFICIARY</span> designation rows may still appear below for audit, but they do not block invoice generation or payment recording.
                Account numbers are masked in this view.
            </p>
        </div>

        <div class="card bg-white rounded-10 border border-white mb-4">
            <div class="p-20 border-bottom d-flex justify-content-between align-items-start flex-wrap gap-2">
                <div>
                    <h4 class="fs-18 mb-1">Settlement Account Designations</h4>
                    <div class="fs-13 text-body">Historical designation rows (read-only). Not required for the manual payment workflow.</div>
                </div>
            </div>
            <div class="p-20">
                @if ($designations && $designations->total() > 0)
                    <div class="default-table-area table-contact-list mb-4">
                        <div class="table-responsive">
                        <table class="table align-middle w-100">
                            <thead>
                                <tr>
                                    <th scope="col" class="fw-medium">Role</th>
                                    <th scope="col" class="fw-medium">Company</th>
                                    <th scope="col" class="fw-medium">Currency</th>
                                    <th scope="col" class="fw-medium">Bank</th>
                                    <th scope="col" class="fw-medium">Account Name</th>
                                    <th scope="col" class="fw-medium">Account Number</th>
                                    <th scope="col" class="fw-medium">Designated By</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($designations as $designation)
                                    @php $account = $designation->companyBankAccount; @endphp
                                    <tr>
                                        <td>
                                            <span class="role-chip {{ $designation->role === 'SUPPLIER_BENEFICIARY' ? 'is-beneficiary' : '' }}">
                                                {{ $designation->role }}
                                            </span>
                                        </td>
                                        <td class="text-body">{{ $designation->company?->name ?? '—' }}</td>
                                        <td class="text-body">{{ $designation->currency?->code ?? '—' }}</td>
                                        <td class="text-body">{{ $account?->bank_name ?? '—' }}</td>
                                        <td class="text-body">{{ $account?->account_name ?? '—' }}</td>
                                        <td class="text-body">{{ $maskAccountNumber($account?->account_number) }}</td>
                                        <td class="text-body">{{ $displayActor($designation->designatedByUser) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    </div>
                    @include('partials.system-list-pagination', [
                        'paginator' => $designations,
                        'ariaLabel' => 'Supplier bank account pages',
                    ])
                @else
                    <div class="text-center text-muted py-4">
                        No settlement account designations found
                    </div>
                @endif
            </div>
        </div>

        <div class="card bg-white rounded-10 border border-white mb-4">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-1">Company Bank Accounts On File</h4>
                <div class="fs-13 text-body">
                    Registered company bank accounts (masked). These supplier beneficiary details are used for workbook preparation.
                </div>
            </div>
            <div class="p-20">
                @if ($recentAccounts->count() > 0)
                    <div class="default-table-area table-contact-list mb-4">
                        <div class="table-responsive">
                        <table class="table align-middle w-100">
                            <thead>
                                <tr>
                                    <th scope="col" class="fw-medium">Company</th>
                                    <th scope="col" class="fw-medium">Bank</th>
                                    <th scope="col" class="fw-medium">Branch</th>
                                    <th scope="col" class="fw-medium">Account Name</th>
                                    <th scope="col" class="fw-medium">Account Number</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($recentAccounts as $account)
                                    <tr>
                                        <td class="text-body">{{ $account->company?->name ?? '—' }}</td>
                                        <td class="text-body">{{ $account->bank_name ?? '—' }}</td>
                                        <td class="text-body">{{ $account->branch_name ?? '—' }}</td>
                                        <td class="text-body">{{ $account->account_name ?? '—' }}</td>
                                        <td class="text-body">{{ $maskAccountNumber($account->account_number) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    </div>
                @else
                    <div class="text-center text-muted py-4">No company bank accounts found</div>
                @endif
            </div>
        </div>
    </div>
@endsection
