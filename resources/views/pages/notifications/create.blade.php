@extends('layout_main.app')

@section('content')
    <div class="main-content-container overflow-hidden" id="adminNotificationCreate">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4 mt-1">
            <div>
                <h3 class="mb-1">Create notification</h3>
                <p class="fs-15 text-body mb-0">Publish an announcement. Recipients are resolved automatically from the selected audience.</p>
            </div>
            <a href="{{ route('notifications.index') }}" class="btn btn-light border">Back to notifications</a>
        </div>

        <div class="card bg-white border border-white rounded-10 p-20 mb-4">
            @if ($errors->any())
                <div class="alert alert-danger border mb-3" role="alert">
                    <ul class="mb-0">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <form method="POST" action="{{ route('notifications.store') }}" enctype="multipart/form-data" class="row g-3" id="notificationCreateForm">
                @csrf
                <div class="col-md-6">
                    <label for="notificationAudience" class="label fs-14 mb-2">Audience</label>
                    <select class="form-select form-control" id="notificationAudience" name="audience_type" required>
                        <option value="">Select an audience</option>
                        @foreach ($audiences as $audience)
                            <option value="{{ $audience->value }}" @selected(old('audience_type') === $audience->value)>
                                {{ $audience->label() }}
                            </option>
                        @endforeach
                    </select>
                    <div class="fs-13 text-body mt-1">Recipients are resolved automatically. Individual users cannot be selected.</div>
                </div>
                <div class="col-md-6">
                    <label for="notificationBanner" class="label fs-14 mb-2">Banner image</label>
                    <input type="file" class="form-control" id="notificationBanner" name="banner"
                        accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
                    <div class="fs-13 text-body mt-1">Optional. JPG, PNG, or WebP up to 5 MB.</div>
                </div>
                <div class="col-12">
                    <label for="notificationTitle" class="label fs-14 mb-2">Title</label>
                    <input type="text" class="form-control" id="notificationTitle" name="title" maxlength="200"
                        value="{{ old('title') }}" required>
                </div>
                <div class="col-12">
                    <label for="notificationBody" class="label fs-14 mb-2">Message</label>
                    <textarea class="form-control" id="notificationBody" name="body" rows="5" maxlength="10000" required>{{ old('body') }}</textarea>
                </div>
                <div class="col-md-6">
                    <label for="notificationPublishAt" class="label fs-14 mb-2">Publish at</label>
                    <input type="datetime-local" class="form-control" id="notificationPublishAt" name="publish_at"
                        value="{{ old('publish_at') }}">
                    <div class="fs-13 text-body mt-1">Leave blank to publish immediately. Times use Asia/Colombo.</div>
                </div>
                <div class="col-md-6">
                    <label for="notificationExpiresAt" class="label fs-14 mb-2">Expires at</label>
                    <input type="datetime-local" class="form-control" id="notificationExpiresAt" name="expires_at"
                        value="{{ old('expires_at') }}">
                    <div class="fs-13 text-body mt-1">Optional. Asia/Colombo. Must be after the publish time.</div>
                </div>
                <div class="col-12 d-flex gap-2">
                    <button type="submit" class="btn btn-primary text-white">Publish notification</button>
                    <a href="{{ route('notifications.index') }}" class="btn btn-light border">Cancel</a>
                </div>
            </form>
        </div>
    </div>
@endsection
