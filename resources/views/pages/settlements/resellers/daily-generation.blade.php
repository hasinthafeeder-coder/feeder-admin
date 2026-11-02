@extends('layout_main.app')

@section('content')
    @include('pages.settlements.partials.generation-run', [
        'pageId' => 'adminResellerDailyGenerationPage',
        'breadcrumb' => 'Reseller Daily Generation',
        'formId' => 'resellerDailyGenerationForm',
        'buttonId' => 'resellerDailyGenerationButton',
        'formAction' => route('settlements.resellers.daily-generation.run'),
        'confirmLabel' => 'Generate reseller daily settlements for every eligible market. This does not lock batches or record payments.',
    ])
@endsection
