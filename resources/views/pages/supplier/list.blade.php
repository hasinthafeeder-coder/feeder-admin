@extends('layout_main.app')

@section('content')
    <div class="main-content-container overflow-hidden">
        <div class="row">
            <div class="col-lg-12">
                <div class="card bg-white border border-white rounded-10 mb-4">
                    <div class="card-body p-20">
                        <h4 class="fs-18 fw-medium mb-20">Supplier Management</h4>

                        <div class="card bg-light border-0 rounded-10 p-20 mb-4" id="supplierRegistrationUrlCard">
                            <h5 class="fs-16 fw-medium mb-2">Supplier Registration URL</h5>
                            <p class="text-muted fs-14 mb-3">
                                Share this invitation link with suppliers. It uses a dedicated four-digit invitation key and is not part of the reseller referral system.
                            </p>
                            @if ($supplierRegistrationConfigured && filled($supplierRegistrationUrl))
                                <label class="form-label text-muted small mb-1" for="supplierRegistrationUrlInput">Invitation URL</label>
                                <div class="input-group">
                                    <input type="text"
                                           id="supplierRegistrationUrlInput"
                                           class="form-control"
                                           readonly
                                           value="{{ $supplierRegistrationUrl }}">
                                    <button type="button"
                                            class="btn btn-outline-secondary"
                                            id="copySupplierRegistrationUrlBtn">
                                        Copy URL
                                    </button>
                                </div>
                                <div id="supplierRegistrationUrlCopyFeedback" class="fs-13 mt-2 text-muted" aria-live="polite"></div>
                            @else
                                <div class="alert alert-warning mb-0" role="alert">
                                    Configure <code>SUPPLIER_PORTAL_PUBLIC_URL</code> and
                                    <code>SUPPLIER_REGISTRATION_INVITATION_CODE</code> to enable the supplier invitation URL.
                                </div>
                            @endif
                        </div>

                        <!-- Search Bar -->
                        <div class="mb-4">
                            @php
                                use Feeder\Core\Enums\CompanyClassification;
                                $selectedClassification = request('company_classification');
                            @endphp
                            <form method="GET" action="{{ route('suppliers.index') }}" class="d-flex flex-wrap gap-2">
                                <div class="flex-grow-1">
                                    <input type="text" name="search" class="form-control"
                                           placeholder="Search by name, email, phone or company"
                                           value="{{ request('search') }}" />
                                </div>
                                <div style="min-width: 180px;">
                                    <select name="company_classification" class="form-select">
                                        <option value="">All Classifications</option>
                                        @foreach (CompanyClassification::cases() as $classification)
                                            <option value="{{ $classification->value }}"
                                                @selected($selectedClassification === $classification->value)>
                                                {{ $classification->label() }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                                <button type="submit" class="btn btn-primary text-white">Search</button>
                                @if(request('search') || filled(request('company_classification')))
                                    <a href="{{ route('suppliers.index') }}" class="btn btn-outline-secondary">Clear</a>
                                @endif
                            </form>
                        </div>

                        <!-- Tabs Navigation -->
                        <ul class="nav nav-tabs mb-4" id="supplierTabs" role="tablist">
                            <li class="nav-item" role="presentation">
                                <button class="nav-link active" id="active-tab" data-bs-toggle="tab"
                                    data-bs-target="#active-tab-pane" type="button" role="tab"
                                    aria-controls="active-tab-pane" aria-selected="true">
                                    Active
                                    <span class="badge ms-1 align-middle text-white" 
                                        style="background-color: #EF4923; border-radius:50%;">
                                        {{ $active->total() }}
                                    </span>
                                </button>
                            </li>
                            <li class="nav-item" role="presentation">
                                <button class="nav-link" id="pending-tab" data-bs-toggle="tab" 
                                    data-bs-target="#pending-tab-pane" type="button" role="tab" 
                                    aria-controls="pending-tab-pane" aria-selected="false">
                                    Pending
                                    <span class="badge ms-1 align-middle text-white" 
                                        style="background-color: #EF4923; border-radius:50%;">
                                        {{ $pending->total() }}
                                    </span>
                                </button>
                            </li>
                            <li class="nav-item" role="presentation">
                                <button class="nav-link" id="rejected-tab" data-bs-toggle="tab" 
                                    data-bs-target="#rejected-tab-pane" type="button" role="tab" 
                                    aria-controls="rejected-tab-pane" aria-selected="false">
                                    Rejected
                                    <span class="badge ms-1 align-middle text-white" 
                                        style="background-color: #EF4923; border-radius:50%;">
                                        {{ $rejected->total() }}
                                    </span>
                                </button>
                            </li>
                            <li class="nav-item" role="presentation">
                                <button class="nav-link" id="suspended-tab" data-bs-toggle="tab" 
                                    data-bs-target="#suspended-tab-pane" type="button" role="tab" 
                                    aria-controls="suspended-tab-pane" aria-selected="false">
                                    Suspended
                                    <span class="badge ms-1 align-middle text-white" 
                                        style="background-color: #EF4923; border-radius:50%;">
                                        {{ $suspended->total() }}
                                    </span>
                                </button>
                            </li>
                        </ul>

                        <!-- Tab Content -->
                        <div class="tab-content" id="supplierTabContent">
                            <!-- Active Tab -->
                            <div class="tab-pane fade show active" id="active-tab-pane" role="tabpanel"
                                aria-labelledby="active-tab" tabindex="0">
                                @include('pages.supplier.table', [
                                    'suppliers' => $active,
                                    'status' => 'ACTIVE'
                                ])
                            </div>

                            <!-- Pending Tab -->
                            <div class="tab-pane fade" id="pending-tab-pane" role="tabpanel"
                                aria-labelledby="pending-tab" tabindex="0">
                                @include('pages.supplier.table', [
                                    'suppliers' => $pending,
                                    'status' => 'PENDING'
                                ])
                            </div>

                            <!-- Rejected Tab -->
                            <div class="tab-pane fade" id="rejected-tab-pane" role="tabpanel"
                                aria-labelledby="rejected-tab" tabindex="0">
                                @include('pages.supplier.table', [
                                    'suppliers' => $rejected,
                                    'status' => 'REJECTED'
                                ])
                            </div>

                            <!-- Suspended Tab -->
                            <div class="tab-pane fade" id="suspended-tab-pane" role="tabpanel"
                                aria-labelledby="suspended-tab" tabindex="0">
                                @include('pages.supplier.table', [
                                    'suppliers' => $suspended,
                                    'status' => 'SUSPENDED'
                                ])
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="flex-grow-1"></div>
@endsection

<style>
    .default-table-area .d-flex .bg-transparent[data-bs-toggle="tooltip"] i[style*="color: #EF4923"]:hover {
        color: #D43D1F !important;
    }

    .default-table-area .d-flex .bg-transparent:hover i[style*="color: #EF4923"] {
        color: #D43D1F !important;
    }

    .search-input-group .form-control {
        border: 1px solid var(--feeder-border);
        padding: 0.375rem 0.75rem;
        border-radius: 0.5rem;
    }

    .search-input-group .form-control:focus {
        border-color: #EF4923;
        box-shadow: 0 0 0 0.2rem rgba(239, 73, 35, 0.25);
    }
</style>

<script>
    document.addEventListener('DOMContentLoaded', function() {
        // Tooltip initialization
        const tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'));
        tooltipTriggerList.map(function(tooltipTriggerEl) {
            return new bootstrap.Tooltip(tooltipTriggerEl);
        });

        const copyBtn = document.getElementById('copySupplierRegistrationUrlBtn');
        const urlInput = document.getElementById('supplierRegistrationUrlInput');
        const feedback = document.getElementById('supplierRegistrationUrlCopyFeedback');

        if (copyBtn && urlInput) {
            copyBtn.addEventListener('click', async function() {
                const value = urlInput.value || '';

                if (!value) {
                    if (feedback) {
                        feedback.textContent = 'Registration URL is unavailable.';
                        feedback.classList.add('text-danger');
                        feedback.classList.remove('text-success');
                    }
                    return;
                }

                try {
                    if (navigator.clipboard && navigator.clipboard.writeText) {
                        await navigator.clipboard.writeText(value);
                    } else {
                        urlInput.focus();
                        urlInput.select();
                        document.execCommand('copy');
                    }

                    if (feedback) {
                        feedback.textContent = 'URL copied.';
                        feedback.classList.add('text-success');
                        feedback.classList.remove('text-danger');
                    }
                } catch (error) {
                    if (feedback) {
                        feedback.textContent = 'Unable to copy URL. Copy it manually from the field.';
                        feedback.classList.add('text-danger');
                        feedback.classList.remove('text-success');
                    }
                }
            });
        }
    });
</script>



