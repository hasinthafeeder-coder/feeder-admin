@extends('layout_main.app')

@section('content')
    @php
        use Feeder\Core\Enums\CompanyClassification;
        use Feeder\Core\Enums\SupplierType;
        use Feeder\Core\Enums\UserStatus;
    @endphp

    <div class="main-content-container overflow-hidden">
        @php
            $profilePhoto = $supplier->profile?->profile_photo
                ? route('files.thumbnail', ['uuid' => $supplier->profile->profile_photo, 'size' => 'md'])
                : asset('assets/images/profile.jpg');

            $companyLogo = $supplier->company?->logo_uuid
                ? route('files.thumbnail', ['uuid' => $supplier->company->logo_uuid, 'size' => 'md'])
                : asset('assets/images/profile.jpg');
        @endphp

        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4 mt-1">
            <h3 class="mb-0">User Profile</h3>
            <a href="{{ route('suppliers.index') }}" class="btn btn-outline-secondary">Back to List</a>
        </div>

        @if (session('success'))
            <div class="alert alert-success">{{ session('success') }}</div>
        @endif
        @if (session('error'))
            <div class="alert alert-danger">{{ session('error') }}</div>
        @endif

        <div class="row">
            <div class="col-xxl-3 col-xxxl-3">
                <div class="card bg-white border border-white rounded-10 p-20 mb-4">
                    <h3 class="mb-20">Profile Information</h3>

                    <div class="d-flex align-items-center mb-3">
                        <div class="flex-shrink-0">
                            <img src="{{ $profilePhoto }}" class="rounded-circle border border-3"
                                style="width: 75px; height: 75px;" alt="profile">
                        </div>
                        <div class="flex-grow-1 ms-3">
                            <h3 class="fs-18" style="margin-bottom: 2px;">
                                {{ $supplier->profile?->first_name ?? '' }} {{ $supplier->profile?->last_name ?? '' }}
                            </h3>
                            <span class="fs-16 me-2">{{ $supplier->phone ?? 'N/A' }}</span>
                            @php
                                $status = $supplier->status->value;

                                $statusClass = match ($status) {
                                    'ACTIVE' => 'text-success bg-success',
                                    'PENDING' => 'text-danger bg-danger',
                                    'REJECTED' => 'text-danger bg-danger',
                                    'SUSPENDED' => 'text-warning bg-warning',
                                    default => 'text-secondary bg-secondary',
                                };

                                $statusText = ucfirst(strtolower($status));
                            @endphp
                            <span
                                class="{{ $statusClass }} bg-opacity-10 mt-2 fs-15 fw-normal d-inline-block default-badge">
                                {{ $statusText }}
                            </span>
                        </div>
                    </div>
                    <hr class="my-3">
                    <ul class="p-0 mb-0 list-unstyled last-child-none">
                        <li class="mb-10 fs-16 d-flex justify-content-between gap-2">ID: <span
                                class="text-secondary text-end">{{ $supplier->id }}</span></li>
                        <li class="mb-10 fs-16 d-flex justify-content-between gap-2">Email: <span
                                class="text-secondary text-end">{{ $supplier->email }}</span></li>
                        <li class="mb-10 fs-16 d-flex justify-content-between gap-2">NIC: <span
                                class="text-secondary text-end">{{ $supplier->profile?->nic ?? 'N/A' }}</span></li>
                        <li class="mb-10 fs-16 d-flex justify-content-between gap-2">Address: <span
                                class="text-secondary text-end">{{ $supplier->profile?->address ?? 'N/A' }}</span></li>
                        <li class="mb-10 fs-16 d-flex justify-content-between gap-2">Join Date: <span
                                class="text-secondary text-end">{{ $supplier->created_at->format('M d, Y') }}</span></li>
                    </ul>
                </div>

                <div class="card bg-white border border-white rounded-10 p-20 mb-4">
                    <h3 class="mb-20">Company Information</h3>

                    <div class="d-flex align-items-center mb-3">
                        <div class="flex-shrink-0">
                            <img src="{{ $companyLogo }}" class="rounded-circle border border-3"
                                style="width: 75px; height: 75px;" alt="profile">
                        </div>
                        <div class="flex-grow-1 ms-3">
                            <h3 class="fs-18" style="margin-bottom: 2px;">{{ $supplier->company?->name ?? 'N/A' }}</h3>
                            <span class="fs-16 me-2">{{ $supplier->company?->phone ?? 'N/A' }}</span>
                            @php
                                $companyStatus = $supplier->company?->status?->value;

                                $statusClass2 = match ($companyStatus) {
                                    'ACTIVE' => 'text-success bg-success',
                                    'PENDING' => 'text-danger bg-danger',
                                    'REJECTED' => 'text-danger bg-danger',
                                    'SUSPENDED' => 'text-warning bg-warning',
                                    default => 'text-secondary bg-secondary',
                                };

                                $statusText2 = $companyStatus ? ucfirst(strtolower($companyStatus)) : 'N/A';
                            @endphp

                            <span
                                class="{{ $statusClass2 }} bg-opacity-10 mt-2 fs-15 fw-normal d-inline-block default-badge">
                                {{ $statusText2 }}
                            </span>
                        </div>
                    </div>
                    <hr class="my-3">
                    <ul class="p-0 mb-0 list-unstyled last-child-none">
                        <li class="mb-10 fs-16 d-flex justify-content-between gap-2">ID: <span
                                class="text-secondary text-end">{{ $supplier->company?->id ?? 'N/A' }}</span></li>
                        <li class="mb-10 fs-16 d-flex justify-content-between gap-2">Email: <span
                                class="text-secondary text-end">{{ $supplier->company?->email ?? 'N/A' }}</span></li>
                        <li class="mb-10 fs-16 d-flex justify-content-between gap-2">Address: <span
                                class="text-secondary text-end">{{ $supplier->company?->address?->address ?? 'N/A' }}</span>
                        </li>
                        <li class="mb-10 fs-16 d-flex justify-content-between gap-2">BR: <span
                                class="text-secondary text-end"><a
                                    href="#">{{ $supplier->company?->registration_number ?? 'N/A' }}</a></span></li>
                        <li class="mb-10 fs-16 d-flex justify-content-between gap-2">Operation Country: <span
                                class="text-secondary text-end">{{ $supplier->company?->operationMarket?->country?->name ?? 'N/A' }}</span>
                        </li>
                    </ul>
                </div>

                @php
                    $currentSupplierType = $supplier->company?->supplier_type ?? SupplierType::STANDARD;
                    $currentClassification = $supplier->company?->company_classification
                        ?? CompanyClassification::FULL_TIME;
                @endphp

                @if ($supplier->status !== UserStatus::PENDING && $supplier->company)
                    <div class="card bg-white border border-white rounded-10 p-20 mb-4">
                        <h3 class="mb-20">Supplier Type</h3>

                        @can('suppliers.approve')
                            <form action="{{ route('suppliers.supplier-type.update', $supplier) }}" method="POST">
                                @csrf
                                @method('PUT')
                                <div class="d-flex flex-column gap-2 mb-3">
                                    @foreach (SupplierType::cases() as $supplierType)
                                        <label class="d-flex align-items-center gap-2 mb-0">
                                            <input type="radio" name="supplier_type" value="{{ $supplierType->value }}"
                                                @checked(old('supplier_type', $currentSupplierType->value) === $supplierType->value)>
                                            <span>{{ $supplierType->label() }}</span>
                                        </label>
                                    @endforeach
                                </div>
                                <div class="d-flex justify-content-end">
                                    <button type="submit" class="btn btn-primary text-white">Save Supplier Type</button>
                                </div>
                            </form>
                        @else
                            <p class="mb-0 fs-16 text-secondary">{{ $currentSupplierType->label() }}</p>
                        @endcan
                    </div>

                    <div class="card bg-white border border-white rounded-10 p-20 mb-4">
                        <h3 class="mb-20">Company Classification</h3>

                        @can('suppliers.approve')
                            <form action="{{ route('suppliers.company-classification.update', $supplier) }}" method="POST">
                                @csrf
                                @method('PUT')
                                <div class="d-flex flex-column gap-2 mb-3">
                                    @foreach (CompanyClassification::cases() as $classification)
                                        <label class="d-flex align-items-center gap-2 mb-0">
                                            <input type="radio" name="company_classification"
                                                value="{{ $classification->value }}"
                                                @checked(old('company_classification', $currentClassification->value) === $classification->value)>
                                            <span>{{ $classification->label() }}</span>
                                        </label>
                                    @endforeach
                                </div>
                                <div class="d-flex justify-content-end">
                                    <button type="submit" class="btn btn-primary text-white">Save Classification</button>
                                </div>
                            </form>
                        @else
                            <p class="mb-0 fs-16 text-secondary">{{ $currentClassification->label() }}</p>
                        @endcan
                    </div>
                @endif

                <div class="card bg-white border border-white rounded-10 p-20 mb-4">
                    <h3 class="">Introducer Information</h3>

                    <hr class="my-3">
                    <ul class="p-0 mb-0 list-unstyled last-child-none">
                        <li class="mb-10 fs-16 d-flex justify-content-between gap-2">ID: <span
                                class="text-secondary text-end">7001</span></li>

                        <li class="mb-10 fs-16 d-flex justify-content-between gap-2">Name: <span
                                class="text-secondary text-end">John Doe</span></li>
                        <li class="mb-10 fs-16 d-flex justify-content-between gap-2">Supplier Company: <span
                                class="text-secondary text-end">BuySmart</span></li>
                        <li class="mb-10 fs-16 d-flex justify-content-between gap-2">Active Member: <span
                                class="text-secondary text-end">05</span></li>
                    </ul>
                </div>
            </div>

            <div class="col-xxl-9 col-xxxl-9">
                <!-- Approval Card for Pending Users -->
                @if ($supplier->status === UserStatus::PENDING)
                    <div class="card bg-white rounded-10 border border-white mb-4">
                        <div class="p-20">
                            <div class="row">
                                <div class="col-lg-8">
                                    <h2>Supplier waiting for approval</h2>
                                    <p class="text-muted">Please review the supplier information and approve or reject their
                                        registration.</p>
                                </div>
                                <div class="col-lg-4 d-flex gap-2">
                                    <form action="{{ route('suppliers.approve', $supplier->uuid) }}" method="POST"
                                        style="flex: 1;">
                                        @csrf
                                        <button type="button" class="btn btn-primary text-white w-100 h-100"
                                            data-bs-toggle="modal" data-bs-target="#approveModal">
                                            Approve
                                        </button>
                                    </form>
                                    <form action="{{ route('suppliers.reject', $supplier->uuid) }}" method="POST"
                                        style="flex: 1;">
                                        @csrf
                                        <button type="button" class="btn btn-outline-secondary w-100 h-100"
                                            data-bs-toggle="modal" data-bs-target="#rejectModal">
                                            Reject
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                @endif

                @if ($supplier->status === UserStatus::SUSPENDED)
                    <div class="card bg-white rounded-10 border border-white mb-4">
                        <div class="p-20">
                            <div class="row">
                                <div class="col-lg-8">
                                    <h2>Reactivate this supplier</h2>
                                    <p class="text-muted">Please review the supplier information and reactivate their
                                        account.</p>
                                </div>
                                <div class="col-lg-4 d-flex gap-2">
                                    <form action="{{ route('suppliers.approve', $supplier->uuid) }}" method="POST"
                                        style="flex: 1;">
                                        @csrf
                                        <button type="button" class="btn btn-primary mt-2 text-white w-100 h-100"
                                            data-bs-toggle="modal" data-bs-target="#approveModal">
                                            Reactivate
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                @endif

                <!-- Bank Details Card -->
                <div class="card bg-white rounded-10 border border-white mb-4">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 p-20">
                        <h3>Bank Details</h3>
                        @if ($supplier->status === UserStatus::ACTIVE && $supplier->company)
                            <form class="mb-0"
                                action="{{ route('companies.bank-accounts.store', $supplier->company) }}" method="POST">
                                @csrf
                                <div class="row">
                                    <div class="col-lg-6">
                                        <div class="mb-20">
                                            <div class="form-floating">
                                                <input type="text" class="form-control" id="floatingInput1"
                                                    name="account_name" placeholder="First Name">
                                                <label for="floatingInput1">Account Name</label>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-lg-6">
                                        <div class="mb-20">
                                            <div class="form-floating">
                                                <input type="text" class="form-control" id="floatingInput2"
                                                    name="account_number" placeholder="Last Name">
                                                <label for="floatingInput2">Account Number</label>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-lg-6">
                                        <div class="mb-20">
                                            <div class="form-floating">
                                                <select class="form-select form-control" id="floatingSelect7"
                                                    name="bank_name" aria-label="Floating label select example">
                                                    <option selected disabled>Select</option>
                                                    <option value="Peoples'Bank">Peoples'Bank</option>
                                                    <option value="Bank of Ceylon">Bank of Ceylon</option>
                                                    <option value="Sampath Bank">Sampath Bank</option>
                                                    <option value="Commercial Bank">Commercial Bank</option>
                                                    <option value="Hatton National Bank">Hatton National Bank</option>
                                                </select>
                                                <label for="floatingSelect7">Bank Name</label>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-lg-6">
                                        <div class="mb-20">
                                            <div class="form-floating">
                                                <input type="text" class="form-control" id="floatingInput4"
                                                    name="bank_code" placeholder="Phone">
                                                <label for="floatingInput4">Bank Code</label>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-lg-6">
                                        <div class="mb-20">
                                            <div class="form-floating">
                                                <input type="text" class="form-control" id="floatingInput5"
                                                    name="branch_name" placeholder="Address">
                                                <label for="floatingInput5">Branch</label>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-lg-6">
                                        <div class="mb-20">
                                            <div class="form-floating">
                                                <input type="text" class="form-control" id="floatingInput6"
                                                    name="branch_code" placeholder="Country">
                                                <label for="floatingInput6">Branch Code</label>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="d-flex justify-content-end align-items-center gap-2 mb-20">
                                    <button type="submit" class="btn btn-primary text-white">Add</button>
                                    <button type="reset" class="btn btn-outline-secondary">Clear</button>
                                </div>
                            </form>
                        @endif
                    </div>

                    <div class="default-table-area mx-minus-1 table-all-projects">
                        <div class="table-responsive">
                            <table class="table align-middle">
                                <thead>
                                    <tr>
                                        <th scope="col" class="fw-medium">Account Name</th>
                                        <th scope="col" class="fw-medium">Account Number</th>
                                        <th scope="col" class="fw-medium">Bank</th>
                                        <th scope="col" class="fw-medium">Bank #</th>
                                        <th scope="col" class="fw-medium">Branch</th>
                                        <th scope="col" class="fw-medium">Branch #</th>
                                        <th scope="col" class="fw-medium text-end">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse($supplier->company?->bankAccounts ?? [] as $account)
                                        <tr>
                                            <td>{{ $account->account_name }}</td>
                                            <td>{{ $account->account_number }}</td>
                                            <td>{{ $account->bank_name }}</td>
                                            <td>{{ $account->bank_code }}</td>
                                            <td>{{ $account->branch_name }}</td>
                                            <td>{{ $account->branch_code }}</td>
                                            <td>
                                                <div class="d-flex justify-content-end" style="gap:12px;">
                                                    <button class="bg-transparent border-0" data-bs-toggle="tooltip"
                                                        title="Edit">
                                                        <i
                                                            class="material-symbols-outlined fs-16 fw-normal text-body">edit</i>
                                                    </button>
                                                    <form
                                                        action="{{ route('companies.bank-accounts.destroy', $account) }}"
                                                        method="POST">
                                                        @csrf
                                                        @method('DELETE')
                                                        <button class="bg-transparent mt-3 p-0 border-0 hover-text-danger"
                                                            onclick="return confirm('Delete this bank account?')">
                                                            <i
                                                                class="material-symbols-outlined fs-16 fw-normal text-body">delete</i>
                                                        </button>
                                                    </form>
                                                </div>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="7" class="text-center">
                                                No bank accounts found.
                                            </td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                @can('suppliers.courier_accounts.view')
                    @include('pages.supplier.partials.courier-accounts', [
                        'supplier' => $supplier,
                        'courierAccounts' => $supplier->courier_accounts_presented ?? [],
                    ])
                @endcan

                <div class="card bg-white rounded-10 border border-white mb-4">
                    <div class="ustify-content-between align-items-center flex-wrap gap-3 p-20">
                        <h3>Suppliers</h3>

                        <div class="row">
                            <form class="d-flex align-items-stretch justify-content-between mt-3 w-100">
                                <div class="col-lg-8">
                                    <div class="form-floating h-100">
                                        <select class="form-select form-control h-100" id="floatingSelectSupplier1"
                                            aria-label="Floating label select example">
                                            <option selected>Select</option>
                                            <option value="1">ABC Supplier</option>
                                            <option value="2">XYZ Supplier</option>
                                            <option value="3">LMN Supplier</option>
                                            <option value="4">OPQ Supplier</option>
                                            <option value="5">RST Supplier</option>
                                        </select>
                                        <label for="floatingSelectSupplier1">Supplier Name</label>
                                    </div>
                                </div>
                                <div class="col-lg-3">
                                    <button type="button" class="btn btn-primary text-white w-100 h-100">Add</button>
                                </div>
                            </form>
                        </div>
                    </div>

                    <div class="default-table-area mx-minus-1 table-all-projects">
                        <div class="table-responsive">
                            <table class="table align-middle">
                                <thead>
                                    <tr>
                                        <th scope="col" class="fw-medium">#</th>
                                        <th scope="col" class="fw-medium">Supplier Name</th>
                                        <th scope="col" class="fw-medium">Supplier #</th>
                                        <th scope="col" class="fw-medium">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr>
                                        <td class="text-body">#951</td>
                                        <td class="text-body">Hotel management system</td>
                                        <td class="text-secondary">12</td>
                                        <td>
                                            <div class="d-flex justify-content-end" style="gap: 12px;">
                                                <button class="bg-transparent p-0 border-0 hover-text-danger"
                                                    data-bs-toggle="tooltip" data-bs-placement="top"
                                                    data-bs-title="Delete">
                                                    <i
                                                        class="material-symbols-outlined fs-16 fw-normal text-body">delete</i>
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td class="text-body">#547</td>
                                        <td class="text-body">Product development</td>
                                        <td class="text-secondary">Beja Ltd</td>
                                        <td>
                                            <div class="d-flex justify-content-end" style="gap: 12px;">
                                                <button class="bg-transparent p-0 border-0 hover-text-danger"
                                                    data-bs-toggle="tooltip" data-bs-placement="top"
                                                    data-bs-title="Delete">
                                                    <i
                                                        class="material-symbols-outlined fs-16 fw-normal text-body">delete</i>
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td class="text-body">#658</td>
                                        <td class="text-body">Python upgrade</td>
                                        <td class="text-secondary">Aegis Industries</td>
                                        <td>
                                            <div class="d-flex justify-content-end" style="gap: 12px;">
                                                <button class="bg-transparent p-0 border-0 hover-text-danger"
                                                    data-bs-toggle="tooltip" data-bs-placement="top"
                                                    data-bs-title="Delete">
                                                    <i
                                                        class="material-symbols-outlined fs-16 fw-normal text-body">delete</i>
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td class="text-body">#658</td>
                                        <td class="text-body">Python upgrade</td>
                                        <td class="text-secondary">Aegis Industries</td>
                                        <td>
                                            <div class="d-flex justify-content-end" style="gap: 12px;">
                                                <button class="bg-transparent p-0 border-0 hover-text-danger"
                                                    data-bs-toggle="tooltip" data-bs-placement="top"
                                                    data-bs-title="Delete">
                                                    <i
                                                        class="material-symbols-outlined fs-16 fw-normal text-body">delete</i>
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td class="text-body">#658</td>
                                        <td class="text-body">Python upgrade</td>
                                        <td class="text-secondary">Aegis Industries</td>
                                        <td>
                                            <div class="d-flex justify-content-end" style="gap: 12px;">
                                                <button class="bg-transparent p-0 border-0 hover-text-danger"
                                                    data-bs-toggle="tooltip" data-bs-placement="top"
                                                    data-bs-title="Delete">
                                                    <i
                                                        class="material-symbols-outlined fs-16 fw-normal text-body">delete</i>
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td class="text-body">#658</td>
                                        <td class="text-body">Python upgrade</td>
                                        <td class="text-secondary">Aegis Industries</td>
                                        <td>
                                            <div class="d-flex justify-content-end" style="gap: 12px;">
                                                <button class="bg-transparent p-0 border-0 hover-text-danger"
                                                    data-bs-toggle="tooltip" data-bs-placement="top"
                                                    data-bs-title="Delete">
                                                    <i
                                                        class="material-symbols-outlined fs-16 fw-normal text-body">delete</i>
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td class="text-body">#658</td>
                                        <td class="text-body">Python upgrade</td>
                                        <td class="text-secondary">Aegis Industries</td>
                                        <td>
                                            <div class="d-flex justify-content-end" style="gap: 12px;">
                                                <button class="bg-transparent p-0 border-0 hover-text-danger"
                                                    data-bs-toggle="tooltip" data-bs-placement="top"
                                                    data-bs-title="Delete">
                                                    <i
                                                        class="material-symbols-outlined fs-16 fw-normal text-body">delete</i>
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- Action Card for Active Users -->
                @if ($supplier->status === 'ACTIVE')
                    <div class="card bg-white rounded-10 border border-white mb-4">
                        <div class="p-20">
                            <div class="row">
                                <div class="col-lg-8">
                                    <h2>Manage Active Supplier</h2>
                                    <p class="text-muted">You can suspend or delete this supplier account.</p>
                                </div>
                                <div class="col-lg-4 d-flex gap-2">
                                    <form style="flex: 1;">
                                        <button type="button" class="btn btn-outline-secondary w-100 h-100"
                                            data-bs-toggle="modal" data-bs-target="#suspendModal">
                                            Suspend
                                        </button>
                                    </form>
                                    <form style="flex: 1;">
                                        <button type="button" class="btn btn-primary text-white w-100 h-100"
                                            data-bs-toggle="modal" data-bs-target="#deleteModal">
                                            Delete
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                @endif
            </div>
        </div>
    </div>

    <!-- Modals -->
    <!-- Approve Modal -->
    <div class="modal fade" id="approveModal" tabindex="-1" aria-labelledby="approveModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h1 class="modal-title fs-5" id="approveModalLabel">Confirm Approval</h1>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p>Are you sure you want to approve this supplier?</p>
                    <p class="text-muted mb-4">Once approved, they will have access to the platform.</p>

                    <form id="approveSupplierForm" action="{{ route('suppliers.approve', $supplier->uuid) }}"
                        method="POST">
                        @csrf
                        @if ($supplier->status === UserStatus::PENDING)
                            <div class="mb-3">
                                <label class="form-label text-muted small">Supplier Type</label>
                                <div class="d-flex flex-column gap-2">
                                    @foreach (SupplierType::cases() as $supplierType)
                                        <label class="d-flex align-items-center gap-2 mb-0">
                                            <input type="radio" name="supplier_type" value="{{ $supplierType->value }}"
                                                @checked(old('supplier_type', $supplier->company?->supplier_type?->value ?? SupplierType::STANDARD->value) === $supplierType->value)>
                                            <span>{{ $supplierType->label() }}</span>
                                        </label>
                                    @endforeach
                                </div>
                            </div>
                            <div class="mb-0">
                                <label class="form-label text-muted small">Company Classification</label>
                                <div class="d-flex flex-column gap-2">
                                    @foreach (CompanyClassification::cases() as $classification)
                                        <label class="d-flex align-items-center gap-2 mb-0">
                                            <input type="radio" name="company_classification"
                                                value="{{ $classification->value }}"
                                                @checked(old('company_classification', CompanyClassification::FULL_TIME->value) === $classification->value)>
                                            <span>{{ $classification->label() }}</span>
                                        </label>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                    </form>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" form="approveSupplierForm" class="btn btn-primary text-white">Approve</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Reject Modal -->
    <div class="modal fade" id="rejectModal" tabindex="-1" aria-labelledby="rejectModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h1 class="modal-title fs-5" id="rejectModalLabel">Confirm Rejection</h1>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p>Are you sure you want to reject this supplier?</p>
                    <p class="text-muted">They will not be able to access the platform.</p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <form action="{{ route('suppliers.reject', $supplier->uuid) }}" method="POST"
                        style="display: inline;">
                        @csrf
                        <button type="submit" class="btn text-white btn-danger">Reject</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- Suspend Modal -->
    <div class="modal fade" id="suspendModal" tabindex="-1" aria-labelledby="suspendModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h1 class="modal-title fs-5" id="suspendModalLabel">Confirm Suspension</h1>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p>Are you sure you want to suspend this supplier?</p>
                    <p class="text-muted">They will not be able to access the platform until they are activated again.</p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <form action="{{ route('suppliers.suspend', $supplier->uuid) }}" method="POST"
                        style="display: inline;">
                        @csrf
                        <button type="submit" class="btn text-white btn-danger">Suspend</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- Delete Modal -->
    <div class="modal fade" id="deleteModal" tabindex="-1" aria-labelledby="deleteModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h1 class="modal-title fs-5" id="deleteModalLabel">Confirm Deletion</h1>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p><strong>Warning:</strong> Are you sure you want to delete this supplier?</p>
                    <p class="text-muted">This action cannot be undone. The supplier will be permanently removed from the system.</p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <form action="{{ route('suppliers.delete', $supplier->uuid) }}" method="POST"
                        style="display: inline;">
                        @csrf
                        <button type="submit" class="btn text-white btn-danger">Delete</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <div class="flex-grow-1"></div>
@endsection

<style>
    .card {
        box-shadow: 0 0 0.125rem rgba(0, 0, 0, 0.05);
    }

    .modal-content {
        border: 1px solid var(--feeder-border);
        border-radius: 0.625rem;
    }

    .btn-outline-secondary:hover {
        color: #6c757d;
    }
</style>



