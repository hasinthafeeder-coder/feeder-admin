@extends('layout_main.app')

@section('content')
    <div class="main-content-container overflow-hidden">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4 mt-1">
            <div>
                <h3 class="mb-1">Meeting compliance</h3>
                <p class="fs-15 text-body mb-0">
                    Calendar-year summary (January–December). More than 3 counted absences flags for admin review only —
                    accounts are never auto-suspended.
                </p>
            </div>
            <a href="{{ route('meetings.index') }}" class="btn btn-outline-secondary">Back</a>
        </div>

        <div class="card bg-white rounded-10 border border-white p-20 mb-4">
            <form method="GET" action="{{ route('meetings.compliance') }}" class="row g-3 align-items-end">
                <div class="col-6 col-md-3">
                    <label for="complianceYear" class="label fs-14 mb-2">Year</label>
                    <input type="number" class="form-control" id="complianceYear" name="year" value="{{ $year }}" min="2020" max="2100">
                </div>
                <div class="col-auto">
                    <button type="submit" class="btn btn-primary text-white">Load</button>
                </div>
            </form>
        </div>

        <div class="card bg-white rounded-10 border border-white p-20 mb-4">
            <h4 class="fs-16 mb-2">Review flagged ({{ $flagged->count() }})</h4>
            <p class="fs-14 text-body mb-0">Absent count greater than 3 in {{ $year }}.</p>
            @if ($flagged->isEmpty())
                <p class="mb-0 mt-3 text-body">No resellers currently flagged for review.</p>
            @else
                <ul class="mb-0 mt-3">
                    @foreach ($flagged as $row)
                        <li>{{ $row['company_name'] }} — {{ $row['absent'] }} absences</li>
                    @endforeach
                </ul>
            @endif
        </div>

        <div class="card bg-white rounded-10 border border-white mb-4">
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Reseller</th>
                            <th>Eligible from</th>
                            <th>Eligible meetings</th>
                            <th>Present</th>
                            <th>Excused</th>
                            <th>Absent</th>
                            <th>Review</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($summaries as $row)
                            <tr @class(['table-warning' => $row['review_flagged']])>
                                <td>
                                    <div>{{ $row['company_name'] }}</div>
                                    <div class="fs-12 text-secondary">{{ $row['company_uuid'] }}</div>
                                </td>
                                <td>{{ $row['eligible_from'] ?? '—' }}</td>
                                <td>{{ $row['meetings_eligible'] }}</td>
                                <td>{{ $row['present'] }}</td>
                                <td>{{ $row['excused'] }}</td>
                                <td>{{ $row['absent'] }}</td>
                                <td>{{ $row['review_flagged'] ? 'FLAGGED' : '—' }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="p-20 text-body">No eligible attendance data for {{ $year }}.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
@endsection
