@extends('layout_main.app')

@push('styles')
    @include('partials.courier-badges-styles')
@endpush

@section('content')
    <div class="main-content-container overflow-hidden">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-2 mt-1">
            <div>
                <h3 class="mb-1">Courier Tickets</h3>
                @if ($isCourierUser && $assignedService)
                    <p class="fs-15 text-body mb-0">
                        Assigned Courier Service:
                        <strong class="text-dark">{{ $assignedService->courier?->name ? $assignedService->courier->name.' — ' : '' }}{{ $assignedService->name }}</strong>
                    </p>
                @else
                    <p class="fs-15 text-body mb-0">Monitor courier follow-up and dispute tickets across courier services.</p>
                @endif
            </div>
        </div>

        @if (session('status'))
            <div class="alert alert-success alert-dismissible fade show mb-3" role="alert">
                {{ session('status') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        @endif

        <div class="card bg-white rounded-10 border border-white mb-4">
            <div class="p-20 border-bottom">
                <form method="GET" action="{{ route('courier-tickets.index') }}" class="row g-3 align-items-end">
                    <div class="col-12 col-md-3">
                        <label class="label fs-14 mb-2" for="ticketSearch">Search</label>
                        <input type="text" class="form-control" id="ticketSearch" name="search"
                            value="{{ $filters['search'] ?? '' }}" placeholder="Ref, order #, tracking #, reseller">
                    </div>
                    <div class="col-12 col-md-2">
                        <label class="label fs-14 mb-2" for="ticketStatus">Status</label>
                        <select class="form-select form-control" id="ticketStatus" name="status">
                            <option value="">All statuses</option>
                            @foreach ($statuses as $val => $label)
                                <option value="{{ $val }}" @selected(($filters['status'] ?? '') === $val)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-12 col-md-2">
                        <label class="label fs-14 mb-2" for="ticketIssueType">Issue Type</label>
                        <select class="form-select form-control" id="ticketIssueType" name="issue_type">
                            <option value="">All types</option>
                            @foreach ($issueTypes as $val => $label)
                                <option value="{{ $val }}" @selected(($filters['issue_type'] ?? '') === $val)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="label fs-14 mb-2" for="dateFrom">From Date</label>
                        <input type="date" class="form-control" id="dateFrom" name="date_from" value="{{ $filters['date_from'] ?? '' }}">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="label fs-14 mb-2" for="dateTo">To Date</label>
                        <input type="date" class="form-control" id="dateTo" name="date_to" value="{{ $filters['date_to'] ?? '' }}">
                    </div>
                    @if (! $isCourierUser && $courierServices->isNotEmpty())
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
                    @endif
                    <div class="col-12 col-md-auto d-flex flex-wrap gap-2">
                        <button type="submit" class="btn btn-primary text-white">Filter</button>
                        <a href="{{ route('courier-tickets.index') }}" class="btn btn-light border">Clear</a>
                    </div>
                </form>
            </div>

            @if ($tickets->isEmpty())
                <div class="p-20 text-center py-5">
                    <h4 class="fs-18 fw-medium mb-2">No courier tickets found</h4>
                    <p class="fs-15 text-body mb-0">There are no tickets matching your current filters.</p>
                </div>
            @else
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Ticket Ref</th>
                                <th>Order #</th>
                                <th>Tracking #</th>
                                <th>Reseller / Company</th>
                                <th>Issue Type</th>
                                <th>Status</th>
                                <th>Created</th>
                                <th>Latest Update</th>
                                <th class="text-end">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($tickets as $ticket)
                                <tr>
                                    <td>
                                        <a href="{{ route('courier-tickets.show', $ticket->uuid) }}" class="fw-semibold text-decoration-none">
                                            {{ $ticket->reference }}
                                        </a>
                                    </td>
                                    <td>{{ $ticket->order?->order_number ?? '—' }}</td>
                                    <td>{{ $ticket->tracking_number ?: '—' }}</td>
                                    <td>{{ $ticket->resellerCompany?->name ?? '—' }}</td>
                                    <td>{{ $ticket->issue_type->label() }}</td>
                                    <td>
                                        <span class="courier-badge {{ $ticket->status->badgeClass() }}">
                                            {{ $ticket->status->label() }}
                                        </span>
                                    </td>
                                    <td>{{ $ticket->created_at?->format('M j, Y g:i A') }}</td>
                                    <td>{{ $ticket->last_activity_at?->diffForHumans() ?? '—' }}</td>
                                    <td class="text-end">
                                        <a href="{{ route('courier-tickets.show', $ticket->uuid) }}" class="btn btn-sm btn-outline-primary">Open</a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="px-20">
                    @include('partials.pagination', [
                        'paginator' => $tickets,
                        'ariaLabel' => 'Courier tickets pagination',
                    ])
                </div>
            @endif
        </div>
    </div>
@endsection
