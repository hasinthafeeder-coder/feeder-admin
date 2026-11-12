@extends('layout_main.app')

@section('content')
    <div class="main-content-container overflow-hidden">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4 mt-1">
            <div>
                <h3 class="mb-1">{{ $meeting->title }}</h3>
                <p class="fs-15 text-body mb-0">
                    {{ $meeting->scheduled_at?->format('Y-m-d H:i') }}
                    · {{ $meeting->status?->label() ?? $meeting->status }}
                    @if ($meeting->location)
                        · {{ $meeting->location }}
                    @endif
                </p>
            </div>
            <div class="d-flex flex-wrap gap-2">
                @can('meetings.check_in')
                    @if ($meeting->isScheduled())
                        <a href="{{ route('meetings.check-in', ['meeting' => $meeting->uuid]) }}" class="btn btn-outline-primary">Open scanner</a>
                    @endif
                @endcan
                @can('meetings.manage')
                    @if ($meeting->isScheduled())
                        <a href="{{ route('meetings.edit', $meeting) }}" class="btn btn-outline-secondary">Edit</a>
                    @endif
                @endcan
                <a href="{{ route('meetings.index') }}" class="btn btn-outline-secondary">Back</a>
            </div>
        </div>

        @if (session('success'))
            <div class="alert alert-success border mb-3" role="alert">{{ session('success') }}</div>
        @endif

        @if ($meeting->isCancelled())
            <div class="alert alert-warning border mb-3" role="alert">
                Cancelled{{ $meeting->cancelled_at ? ' at '.$meeting->cancelled_at->format('Y-m-d H:i') : '' }}.
                Cancelled meetings never count as absences.
                @if ($meeting->cancel_reason)
                    Reason: {{ $meeting->cancel_reason }}
                @endif
            </div>
        @endif

        <div class="row g-3 mb-4">
            <div class="col-6 col-md-3">
                <div class="card bg-white rounded-10 border border-white p-20">
                    <div class="fs-12 text-secondary text-uppercase">Eligible</div>
                    <div class="fs-24 fw-medium">{{ $report['eligible_count'] }}</div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="card bg-white rounded-10 border border-white p-20">
                    <div class="fs-12 text-secondary text-uppercase">Present</div>
                    <div class="fs-24 fw-medium">{{ $report['present_count'] }}</div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="card bg-white rounded-10 border border-white p-20">
                    <div class="fs-12 text-secondary text-uppercase">Excused</div>
                    <div class="fs-24 fw-medium">{{ $report['excused_count'] }}</div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="card bg-white rounded-10 border border-white p-20">
                    <div class="fs-12 text-secondary text-uppercase">Absent</div>
                    <div class="fs-24 fw-medium">{{ $report['absent_count'] }}</div>
                </div>
            </div>
        </div>

        @can('meetings.manage')
            @if ($meeting->isScheduled())
                <div class="card bg-white rounded-10 border border-white p-20 mb-4">
                    <h4 class="fs-16 mb-3">Cancel meeting</h4>
                    <form method="POST" action="{{ route('meetings.cancel', $meeting) }}" class="row g-3 align-items-end">
                        @csrf
                        <div class="col-12 col-lg-8">
                            <label for="cancelReason" class="label fs-14 mb-2">Cancel reason</label>
                            <input type="text" class="form-control" id="cancelReason" name="cancel_reason" maxlength="500">
                        </div>
                        <div class="col-auto">
                            <button type="submit" class="btn btn-danger text-white"
                                onclick="return confirm('Cancel this meeting? It will not count as an absence.')">
                                Cancel meeting
                            </button>
                        </div>
                    </form>
                </div>
            @endif
        @endcan

        @can('meetings.excuses.manage')
            @if ($meeting->isScheduled())
                <div class="card bg-white rounded-10 border border-white p-20 mb-4">
                    <h4 class="fs-16 mb-3">Approve excuse</h4>
                    <form method="POST" action="{{ route('meetings.excuses.store', $meeting) }}" class="row g-3 align-items-end">
                        @csrf
                        <div class="col-12 col-md-4">
                            <label for="excuseCompanyUuid" class="label fs-14 mb-2">Company UUID</label>
                            <input type="text" class="form-control @error('company_uuid') is-invalid @enderror"
                                id="excuseCompanyUuid" name="company_uuid" value="{{ old('company_uuid') }}" required>
                            @error('company_uuid') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                        <div class="col-12 col-md-5">
                            <label for="excuseReason" class="label fs-14 mb-2">Reason</label>
                            <input type="text" class="form-control @error('reason') is-invalid @enderror"
                                id="excuseReason" name="reason" value="{{ old('reason') }}" required maxlength="2000">
                            @error('reason') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                        <div class="col-auto">
                            <button type="submit" class="btn btn-primary text-white">Approve excuse</button>
                        </div>
                    </form>
                </div>
            @endif
        @endcan

        <div class="card bg-white rounded-10 border border-white mb-4">
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Reseller</th>
                            <th>Eligible from</th>
                            <th>Status</th>
                            <th>Check-in</th>
                            <th>Excuse</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($report['rows'] as $row)
                            <tr>
                                <td>
                                    <div>{{ $row['company_name'] }}</div>
                                    <div class="fs-12 text-secondary">{{ $row['company_uuid'] }}</div>
                                </td>
                                <td>{{ $row['eligible_from'] ?? '—' }}</td>
                                <td>{{ $row['status'] }}</td>
                                <td>
                                    @if ($row['checked_in_at'])
                                        {{ \Illuminate\Support\Carbon::parse($row['checked_in_at'])->format('Y-m-d H:i') }}
                                        ({{ is_object($row['check_in_method']) ? $row['check_in_method']->value : $row['check_in_method'] }})
                                    @else
                                        —
                                    @endif
                                </td>
                                <td>{{ $row['excuse_reason'] ?? '—' }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="p-20 text-body">No eligible resellers for this meeting.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
@endsection
