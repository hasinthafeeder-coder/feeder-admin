@extends('layout_main.app')

@push('styles')
    @include('partials.courier-badges-styles')
@endpush

@section('content')
    <div class="main-content-container overflow-hidden">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-2 mt-1">
            <div>
                <h3 class="mb-1">Courier Management</h3>
                <p class="fs-15 text-body mb-0">Manage courier portal user accounts and their assigned courier services.</p>
            </div>
            @if (auth()->user()?->hasPermission('courier_users.create'))
                <a href="{{ route('ui.courier-users.create') }}" class="btn btn-primary text-white">Add Courier User</a>
            @endif
        </div>

        @if (session('status'))
            <div class="alert alert-success alert-dismissible fade show mb-3" role="alert">
                {{ session('status') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        @endif

        <div class="card bg-white rounded-10 border border-white mb-4">
            <div class="p-20 border-bottom">
                <form method="GET" action="{{ route('ui.courier-users.index') }}" class="row g-3 align-items-end">
                    <div class="col-12 col-md-4">
                        <label class="label fs-14 mb-2" for="courierUserSearch">Search</label>
                        <input type="text" class="form-control" id="courierUserSearch" name="search"
                            value="{{ $filters['search'] ?? '' }}" placeholder="Search by name or email">
                    </div>
                    <div class="col-12 col-md-3">
                        <label class="label fs-14 mb-2" for="courierServiceFilter">Courier Service</label>
                        <select class="form-select form-control" id="courierServiceFilter" name="courier_service_id">
                            <option value="">All courier services</option>
                            @foreach ($courierServices as $service)
                                <option value="{{ $service->id }}" @selected((int) ($filters['courier_service_id'] ?? 0) === (int) $service->id)>
                                    {{ $service->courier?->name ? $service->courier->name.' — ' : '' }}{{ $service->name }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-12 col-md-2">
                        <label class="label fs-14 mb-2" for="courierStatusFilter">Status</label>
                        <select class="form-select form-control" id="courierStatusFilter" name="status">
                            <option value="">All</option>
                            <option value="active" @selected(($filters['status'] ?? '') === 'active')>Active</option>
                            <option value="inactive" @selected(($filters['status'] ?? '') === 'inactive')>Inactive</option>
                        </select>
                    </div>
                    <div class="col-12 col-md-3 d-flex flex-wrap gap-2">
                        <button type="submit" class="btn btn-primary text-white">Filter</button>
                        <a href="{{ route('ui.courier-users.index') }}" class="btn btn-light border">Clear</a>
                    </div>
                </form>
            </div>

            @if ($users->isEmpty())
                <div class="p-20 text-center py-5">
                    <h4 class="fs-18 fw-medium mb-2">No courier users found</h4>
                    <p class="fs-15 text-body mb-4">Create a courier user account and assign it to an existing courier service.</p>
                    @if (auth()->user()?->hasPermission('courier_users.create'))
                        <a href="{{ route('ui.courier-users.create') }}" class="btn btn-primary text-white">Add Courier User</a>
                    @endif
                </div>
            @else
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Login Email</th>
                                <th>Assigned Courier Service</th>
                                <th>Status</th>
                                <th>Last Login</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($users as $courierUser)
                                @php
                                    $fullName = trim(($courierUser->profile?->first_name ?? '').' '.($courierUser->profile?->last_name ?? ''));
                                    $service = $courierUser->courierAssignment?->courierService;
                                    $isActive = ($courierUser->status instanceof \Feeder\Core\Enums\UserStatus
                                        ? $courierUser->status
                                        : \Feeder\Core\Enums\UserStatus::tryFrom((string) $courierUser->status)) === \Feeder\Core\Enums\UserStatus::ACTIVE;
                                @endphp
                                <tr>
                                    <td class="fw-medium">{{ $fullName !== '' ? $fullName : $courierUser->email }}</td>
                                    <td>{{ $courierUser->email }}</td>
                                    <td>
                                        @if ($service)
                                            <span class="courier-badge courier-badge-service">
                                                {{ $service->courier?->name ? $service->courier->name.' — ' : '' }}{{ $service->name }}
                                            </span>
                                        @else
                                            <span class="text-muted">Unassigned</span>
                                        @endif
                                    </td>
                                    <td>
                                        @if ($isActive)
                                            <span class="courier-badge courier-badge-active">Active</span>
                                        @else
                                            <span class="courier-badge courier-badge-inactive">Inactive</span>
                                        @endif
                                    </td>
                                    <td>{{ $courierUser->last_login_at ? $courierUser->last_login_at->format('M j, Y g:i A') : 'Never' }}</td>
                                    <td class="text-end">
                                        @if (auth()->user()?->hasPermission('courier_users.update'))
                                            <a href="{{ route('ui.courier-users.edit', $courierUser->uuid) }}" class="btn btn-sm btn-outline-primary me-1">Edit</a>
                                        @endif
                                        @if ($isActive && auth()->user()?->hasPermission('courier_users.deactivate'))
                                            <form method="POST" action="{{ route('ui.courier-users.deactivate', $courierUser->uuid) }}" class="d-inline">
                                                @csrf
                                                <button type="submit" class="btn btn-sm btn-outline-danger">Deactivate</button>
                                            </form>
                                        @elseif (! $isActive && auth()->user()?->hasPermission('courier_users.activate'))
                                            <form method="POST" action="{{ route('ui.courier-users.activate', $courierUser->uuid) }}" class="d-inline">
                                                @csrf
                                                <button type="submit" class="btn btn-sm btn-outline-success">Activate</button>
                                            </form>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="px-20">
                    @include('partials.pagination', [
                        'paginator' => $users,
                        'ariaLabel' => 'Courier users pagination',
                    ])
                </div>
            @endif
        </div>
    </div>
@endsection
