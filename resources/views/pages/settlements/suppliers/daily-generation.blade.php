@extends('layout_main.app')

@section('content')
    @include('pages.settlements.partials.generation-run', [
        'pageId' => 'adminSupplierDailyGenerationPage',
        'breadcrumb' => 'Supplier Daily Generation',
        'formId' => 'supplierDailyGenerationForm',
        'buttonId' => 'supplierDailyGenerationButton',
        'formAction' => route('settlements.suppliers.daily-generation.run'),
        'confirmLabel' => 'Generate supplier daily settlements for every eligible market. This does not lock batches or record payments.',
    ])
@endsection
