@extends('layout_main.app')

@section('content')
    <div class="main-content-container overflow-hidden" id="adminMeetingsPage">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4 mt-1">
            <div>
                <h3 class="mb-1">Reseller Meetings</h3>
                <p class="fs-15 text-body mb-0">Monthly meetings, attendance, excuses, and compliance review flags.</p>
            </div>
            <div class="d-flex align-items-center flex-wrap gap-2">
                @can('meetings.check_in')
                    <a href="{{ route('meetings.check-in') }}" class="btn btn-outline-primary">Check-in scanner</a>
                @endcan
                @can('meetings.reports.view')
                    <a href="{{ route('meetings.compliance') }}" class="btn btn-outline-secondary">Year compliance</a>
                @endcan
                @can('meetings.manage')
                    <a href="{{ route('meetings.create') }}" class="btn btn-primary text-white">Schedule meeting</a>
                @endcan
            </div>
        </div>

        @if (session('success'))
            <div class="alert alert-success border mb-3" role="alert">{{ session('success') }}</div>
        @endif

        <div class="card bg-white rounded-10 border border-white mb-4">
            <div class="p-20 border-bottom">
                <form method="GET" action="{{ route('meetings.index') }}" class="row g-3 align-items-end">
                    <div class="col-6 col-md-3">
                        <label for="meetingStatus" class="label fs-14 mb-2">Status</label>
                        <select class="form-select form-control" id="meetingStatus" name="status">
                            <option value="">All</option>
                            <option value="SCHEDULED" @selected($filters['status'] === 'SCHEDULED')>Scheduled</option>
                            <option value="CANCELLED" @selected($filters['status'] === 'CANCELLED')>Cancelled</option>
                        </select>
                    </div>
                    <div class="col-auto">
                        <button type="submit" class="btn btn-primary text-white">Filter</button>
                    </div>
                </form>
            </div>

            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Title</th>
                            <th>Scheduled</th>
                            <th>Month</th>
                            <th>Status</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($meetings as $meeting)
                            <tr>
                                <td>{{ $meeting->title }}</td>
                                <td>{{ $meeting->scheduled_at?->format('Y-m-d H:i') }}</td>
                                <td>{{ $meeting->calendar_month }}</td>
                                <td>{{ $meeting->status?->label() ?? $meeting->status }}</td>
                                <td class="text-end">
                                    <a href="{{ route('meetings.show', $meeting) }}" class="btn btn-sm btn-outline-primary">View</a>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="text-body p-20">No meetings yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if ($meetings->hasPages())
                <div class="p-20">{{ $meetings->links() }}</div>
            @endif
        </div>
    </div>
@endsection
