@extends('layout_main.app')

@php
    use Feeder\Core\Support\DecimalAmount;
@endphp

@section('content')
    <div class="main-content-container overflow-hidden" id="companyExpensesPage">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4 mt-1">
            <div>
                <h3 class="mb-1">Expenses</h3>
                <p class="fs-15 text-body mb-0">Posted company expenses. Voided records stay on the ledger and are left out of the totals.</p>
            </div>
            <div class="d-flex align-items-center flex-wrap gap-2">
                @can('expenses.create')
                    <a href="{{ route('expenses.create') }}" class="btn btn-primary text-white">Record expense</a>
                @endcan
                <nav aria-label="breadcrumb">
                    <ol class="breadcrumb align-items-center mb-0 lh-1">
                        <li class="breadcrumb-item">
                            <a href="{{ route('dashboard') }}" class="d-flex align-items-center text-decoration-none">
                                <i class="ri-home-8-line fs-15 text-primary me-1"></i>
                                <span class="text-body fs-14 hover">Dashboard</span>
                            </a>
                        </li>
                        <li class="breadcrumb-item active" aria-current="page">
                            <span class="text-secondary">Expenses</span>
                        </li>
                    </ol>
                </nav>
            </div>
        </div>

        @if (session('success'))
            <div class="alert alert-success border mb-3" role="alert">{{ session('success') }}</div>
        @endif

        <div class="card bg-white rounded-10 border border-white mb-4">
            <div class="p-20 border-bottom">
                <h4 class="fs-16 mb-2">Posted totals</h4>
                <p class="fs-14 text-body mb-3">Each currency is totaled on its own. Voided expenses are excluded.</p>
                @if ($postedTotals === [])
                    <div class="text-body">No posted expenses.</div>
                @else
                    <div class="d-flex flex-wrap gap-3">
                        @foreach ($postedTotals as $currencyCode => $total)
                            <div class="border rounded-10 px-3 py-2" data-posted-total="{{ $currencyCode }}:{{ $total }}">
                                <div class="fs-12 text-uppercase text-secondary">{{ $currencyCode }}</div>
                                <div class="fw-medium">{{ $currencyCode }} {{ DecimalAmount::format($total) }}</div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>

            <div class="p-20 border-bottom">
                <form method="GET" action="{{ route('expenses.index') }}" class="row g-3 align-items-end">
                    <div class="col-12 col-lg-3">
                        <label for="expenseSearch" class="label fs-14 mb-2">Search</label>
                        <input type="text" class="form-control" id="expenseSearch" name="search"
                            value="{{ $filters['search'] }}"
                            placeholder="Reference, description, or payee">
                    </div>
                    <div class="col-6 col-md-4 col-lg-2">
                        <label for="expenseDateFrom" class="label fs-14 mb-2">From</label>
                        <input type="date" class="form-control" id="expenseDateFrom" name="date_from"
                            value="{{ $filters['date_from'] }}">
                    </div>
                    <div class="col-6 col-md-4 col-lg-2">
                        <label for="expenseDateTo" class="label fs-14 mb-2">To</label>
                        <input type="date" class="form-control" id="expenseDateTo" name="date_to"
                            value="{{ $filters['date_to'] }}">
                    </div>
                    <div class="col-6 col-md-4 col-lg-2">
                        <label for="expenseCategory" class="label fs-14 mb-2">Category</label>
                        <select class="form-select form-control" id="expenseCategory" name="category">
                            <option value="">All categories</option>
                            @foreach ($categories as $category)
                                <option value="{{ $category->value }}" @selected($filters['category'] === $category->value)>
                                    {{ $category->label() }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-6 col-md-4 col-lg-1">
                        <label for="expenseCurrency" class="label fs-14 mb-2">Currency</label>
                        <select class="form-select form-control" id="expenseCurrency" name="currency_id">
                            <option value="">All</option>
                            @foreach ($currencies as $currency)
                                <option value="{{ $currency->id }}" @selected($filters['currency_id'] === (string) $currency->id)>
                                    {{ $currency->iso_code }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-6 col-md-4 col-lg-2">
                        <label for="expenseStatus" class="label fs-14 mb-2">Status</label>
                        <select class="form-select form-control" id="expenseStatus" name="status">
                            <option value="">All statuses</option>
                            <option value="POSTED" @selected($filters['status'] === 'POSTED')>Posted</option>
                            <option value="VOIDED" @selected($filters['status'] === 'VOIDED')>Voided</option>
                        </select>
                    </div>
                    <div class="col-12 col-lg-12 d-flex flex-wrap gap-2">
                        <button type="submit" class="btn btn-primary text-white">Apply</button>
                        <a href="{{ route('expenses.index') }}" class="btn btn-light border">Reset</a>
                    </div>
                </form>
            </div>

            <div class="default-table-area mx-minus-1">
                <div class="table-responsive">
                    <table class="table align-middle">
                        <thead>
                            <tr>
                                <th scope="col" class="fw-medium">Reference</th>
                                <th scope="col" class="fw-medium">Date</th>
                                <th scope="col" class="fw-medium">Category</th>
                                <th scope="col" class="fw-medium">Description</th>
                                <th scope="col" class="fw-medium">Payee</th>
                                <th scope="col" class="fw-medium">Amount</th>
                                <th scope="col" class="fw-medium">Status</th>
                                <th scope="col" class="fw-medium">Document</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($expenses as $expense)
                                <tr>
                                    <td class="text-body">
                                        <a href="{{ route('expenses.show', $expense) }}" class="fw-medium text-decoration-none">
                                            {{ $expense->expense_reference }}
                                        </a>
                                    </td>
                                    <td class="text-body">{{ $expense->expense_date?->toDateString() }}</td>
                                    <td class="text-body">{{ $expense->category->label() }}</td>
                                    <td class="text-body">{{ \Illuminate\Support\Str::limit($expense->description, 80) }}</td>
                                    <td class="text-body">{{ $expense->payee ?: '—' }}</td>
                                    <td class="text-body">{{ $expense->currency_code }} {{ DecimalAmount::format($expense->amountString()) }}</td>
                                    <td class="text-body">
                                        <span class="text-secondary bg-secondary bg-opacity-10 fs-14 fw-normal d-inline-block default-badge">
                                            {{ $expense->status->label() }}
                                        </span>
                                    </td>
                                    <td class="text-body">{{ $expense->supporting_document_original_name ?: '—' }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="8" class="text-center text-muted py-5">No expenses recorded.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                @include('partials.pagination', [
                    'paginator' => $expenses,
                    'ariaLabel' => 'Expenses pagination',
                ])
            </div>
        </div>
    </div>
@endsection
