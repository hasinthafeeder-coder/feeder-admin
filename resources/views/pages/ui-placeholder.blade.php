@extends('layout_main.app')

@php
    $pageTitle = $pageTitle ?? 'Coming soon';
    $pageCopy = $pageCopy ?? 'This page will be available in a later Phase 2B step.';
@endphp

@section('content')
    <div class="main-content-container overflow-hidden">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-2 mt-1">
            <div>
                <h3 class="mb-1">{{ $pageTitle }}</h3>
                <p class="fs-15 text-body mb-0">{{ $pageCopy }}</p>
            </div>
        </div>

        <div class="card bg-white rounded-10 border border-white mb-4">
            <div class="p-20 text-center py-5">
                <span class="material-symbols-outlined d-block mb-2" style="font-size: 42px; color: #94a3b8;" aria-hidden="true">construction</span>
                <h4 class="fs-18 mb-2">Coming soon</h4>
                <p class="fs-14 text-body mb-0">{{ $pageCopy }}</p>
            </div>
        </div>
    </div>
@endsection
