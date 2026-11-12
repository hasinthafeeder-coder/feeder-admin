@php
    $meeting = $meeting ?? null;
@endphp

<div class="row g-3 mb-4">
    <div class="col-12">
        <label for="meetingTitle" class="label fs-14 mb-2">Title</label>
        <input type="text" class="form-control @error('title') is-invalid @enderror" id="meetingTitle" name="title"
            value="{{ old('title', $meeting?->title) }}" required maxlength="200">
        @error('title') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>
    <div class="col-12 col-md-6">
        <label for="meetingScheduledAt" class="label fs-14 mb-2">Scheduled at</label>
        <input type="datetime-local" class="form-control @error('scheduled_at') is-invalid @enderror" id="meetingScheduledAt"
            name="scheduled_at"
            value="{{ old('scheduled_at', \Feeder\Core\Support\BusinessTimezone::formatForDateTimeLocal($meeting?->scheduled_at)) }}"
            required>
        @error('scheduled_at') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>
    <div class="col-12 col-md-6">
        <label for="meetingLocation" class="label fs-14 mb-2">Location</label>
        <input type="text" class="form-control @error('location') is-invalid @enderror" id="meetingLocation" name="location"
            value="{{ old('location', $meeting?->location) }}" maxlength="255">
        @error('location') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>
    <div class="col-12">
        <label for="meetingDescription" class="label fs-14 mb-2">Description</label>
        <textarea class="form-control @error('description') is-invalid @enderror" id="meetingDescription" name="description"
            rows="4" maxlength="5000">{{ old('description', $meeting?->description) }}</textarea>
        @error('description') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>
    <div class="col-12 col-md-8">
        <label for="meetingBanner" class="label fs-14 mb-2">Banner image</label>
        <input type="file" class="form-control @error('banner') is-invalid @enderror" id="meetingBanner" name="banner"
            accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
        <div class="fs-13 text-body mt-1">
            Optional. Shown on the reseller dashboard until the meeting scheduled time.
            @if ($meeting?->banner_file_uuid)
                Current: {{ $meeting->bannerFile?->original_name ?: $meeting->banner_file_uuid }}
            @endif
        </div>
        @error('banner') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>
    @if ($meeting?->banner_file_uuid)
        <div class="col-12 col-md-4 d-flex align-items-end">
            <div class="form-check mb-2">
                <input class="form-check-input" type="checkbox" value="1" id="meetingRemoveBanner" name="remove_banner"
                    @checked(old('remove_banner'))>
                <label class="form-check-label" for="meetingRemoveBanner">Remove current banner</label>
            </div>
        </div>
    @endif
</div>
