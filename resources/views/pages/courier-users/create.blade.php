@extends('layout_main.app')

@section('content')
    <div class="main-content-container overflow-hidden">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-2 mt-1">
            <div>
                <h3 class="mb-1">Add Courier User</h3>
                <p class="fs-15 text-body mb-0">Create a restricted courier account assigned to one courier service.</p>
            </div>
            <a href="{{ route('ui.courier-users.index') }}" class="btn btn-light border">Back to Courier Users</a>
        </div>

        <div class="card bg-white rounded-10 border border-white mb-4">
            <div class="p-20">
                <form method="POST" action="{{ route('ui.courier-users.store') }}">
                    @csrf
                    <div class="row g-3">
                        <div class="col-12 col-md-6">
                            <label class="label fs-14 mb-2" for="first_name">First Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control @error('first_name') is-invalid @enderror"
                                id="first_name" name="first_name" value="{{ old('first_name') }}" required>
                            @error('first_name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="label fs-14 mb-2" for="last_name">Last Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control @error('last_name') is-invalid @enderror"
                                id="last_name" name="last_name" value="{{ old('last_name') }}" required>
                            @error('last_name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="label fs-14 mb-2" for="email">Login Email <span class="text-danger">*</span></label>
                            <input type="email" class="form-control @error('email') is-invalid @enderror"
                                id="email" name="email" value="{{ old('email') }}" required>
                            @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="label fs-14 mb-2" for="courier_service_id">Assigned Courier Service <span class="text-danger">*</span></label>
                            <select class="form-select form-control @error('courier_service_id') is-invalid @enderror"
                                id="courier_service_id" name="courier_service_id" required>
                                <option value="">Select a courier service</option>
                                @foreach ($courierServices as $service)
                                    <option value="{{ $service->id }}" @selected((int) old('courier_service_id') === (int) $service->id)>
                                        {{ $service->courier?->name ? $service->courier->name.' — ' : '' }}{{ $service->name }}
                                    </option>
                                @endforeach
                            </select>
                            @error('courier_service_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="label fs-14 mb-2" for="password">Password <span class="text-danger">*</span></label>
                            <input type="password" class="form-control @error('password') is-invalid @enderror"
                                id="password" name="password" required minlength="8">
                            @error('password')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="label fs-14 mb-2" for="password_confirmation">Confirm Password <span class="text-danger">*</span></label>
                            <input type="password" class="form-control" id="password_confirmation"
                                name="password_confirmation" required minlength="8">
                        </div>
                        <div class="col-12">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="is_active" name="is_active" value="1"
                                    @checked(old('is_active', '1') == '1')>
                                <label class="form-check-label" for="is_active">Active account (can log in immediately)</label>
                            </div>
                        </div>
                        <div class="col-12 pt-2">
                            <button type="submit" class="btn btn-primary text-white">Create Courier User</button>
                            <a href="{{ route('ui.courier-users.index') }}" class="btn btn-light border ms-2">Cancel</a>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endsection
