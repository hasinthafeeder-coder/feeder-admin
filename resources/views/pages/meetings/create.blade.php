@extends('layout_main.app')

@section('content')
    <div class="main-content-container overflow-hidden">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4 mt-1">
            <div>
                <h3 class="mb-1">Schedule meeting</h3>
                <p class="fs-15 text-body mb-0">Only one active meeting is allowed per calendar month.</p>
            </div>
            <a href="{{ route('meetings.index') }}" class="btn btn-outline-secondary">Back</a>
        </div>

        <div class="card bg-white rounded-10 border border-white p-20">
            <form method="POST" action="{{ route('meetings.store') }}" enctype="multipart/form-data">
                @csrf
                @include('pages.meetings._form')
                <button type="submit" class="btn btn-primary text-white">Create meeting</button>
            </form>
        </div>
    </div>
@endsection
