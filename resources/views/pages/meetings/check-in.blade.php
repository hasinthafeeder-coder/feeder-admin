@extends('layout_main.app')

@section('content')
    <div class="main-content-container overflow-hidden" id="meetingCheckInPage">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4 mt-1">
            <div>
                <h3 class="mb-1">Meeting check-in</h3>
                <p class="fs-15 text-body mb-0">Scan a reseller QR token or look up a reseller manually. Duplicate scans do not create duplicate attendance.</p>
            </div>
            <a href="{{ route('meetings.index') }}" class="btn btn-outline-secondary">Back</a>
        </div>

        @if (session('success'))
            <div class="alert alert-success border mb-3" role="alert">{{ session('success') }}</div>
        @endif
        @if (session('info'))
            <div class="alert alert-info border mb-3" role="alert">{{ session('info') }}</div>
        @endif
        @if ($errors->any())
            <div class="alert alert-danger border mb-3" role="alert">
                {{ $errors->first() }}
            </div>
        @endif

        <div class="card bg-white rounded-10 border border-white p-20 mb-4">
            <form method="GET" action="{{ route('meetings.check-in') }}" class="row g-3 align-items-end">
                <div class="col-12 col-md-6">
                    <label for="selectedMeeting" class="label fs-14 mb-2">Meeting</label>
                    <select class="form-select form-control" id="selectedMeeting" name="meeting" onchange="this.form.submit()">
                        <option value="">Select meeting</option>
                        @foreach ($meetings as $item)
                            <option value="{{ $item->uuid }}" @selected(($meeting?->uuid ?? '') === $item->uuid)>
                                {{ $item->title }} — {{ $item->scheduled_at?->format('Y-m-d H:i') }}
                            </option>
                        @endforeach
                    </select>
                </div>
            </form>
        </div>

        <div class="row g-4">
            <div class="col-12 col-lg-6">
                <div class="card bg-white rounded-10 border border-white p-20 h-100">
                    <h4 class="fs-16 mb-3">QR / token scan</h4>
                    <form method="POST" action="{{ route('meetings.check-in.scan') }}">
                        @csrf
                        <label for="checkInToken" class="label fs-14 mb-2">Token</label>
                        <input type="text" class="form-control mb-3" id="checkInToken" name="token"
                            maxlength="64" minlength="64" pattern="[a-fA-F0-9]{64}" required
                            autocomplete="off" placeholder="Paste or scan 64-character token">
                        <button type="submit" class="btn btn-primary text-white">Record QR check-in</button>
                    </form>
                </div>
            </div>
            <div class="col-12 col-lg-6">
                <div class="card bg-white rounded-10 border border-white p-20 h-100">
                    <h4 class="fs-16 mb-3">Manual reseller lookup</h4>
                    <form method="POST" action="{{ route('meetings.check-in.manual') }}">
                        @csrf
                        <input type="hidden" name="meeting_uuid" value="{{ $meeting?->uuid }}">
                        <label for="manualReseller" class="label fs-14 mb-2">Company UUID, user UUID, email, or phone</label>
                        <input type="text" class="form-control mb-3" id="manualReseller" name="reseller" required
                            @disabled(! $meeting) placeholder="Lookup value">
                        <button type="submit" class="btn btn-outline-primary" @disabled(! $meeting)>
                            Record manual check-in
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
@endsection
