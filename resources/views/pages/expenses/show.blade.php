@extends('layout_main.app')

@php
    use Feeder\Core\Enums\CompanyExpenseStatus;
    use Feeder\Core\Support\DecimalAmount;
@endphp

@section('content')
    <div class="main-content-container overflow-hidden" id="companyExpenseShow">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4 mt-1">
            <div>
                <h3 class="mb-1">{{ $expense->expense_reference }}</h3>
                <p class="fs-15 text-body mb-0">Recorded expense. The posted amount is not edited in place.</p>
            </div>
            <a href="{{ route('expenses.index') }}" class="btn btn-light border">Back to expenses</a>
        </div>

        @if (session('success'))
            <div class="alert alert-success border mb-3" role="alert">{{ session('success') }}</div>
        @endif

        @if ($errors->any())
            <div class="alert alert-danger border mb-3" role="alert">
                <ul class="mb-0">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="card bg-white border border-white rounded-10 mb-4">
            <div class="p-20 border-bottom d-flex justify-content-between align-items-center flex-wrap gap-2">
                <h4 class="fs-18 mb-0">Expense</h4>
                <span class="text-secondary bg-secondary bg-opacity-10 fs-14 fw-normal d-inline-block default-badge">
                    {{ $expense->status->label() }}
                </span>
            </div>
            <div class="p-20">
                <div class="row g-3">
                    <div class="col-md-4">
                        <div class="fs-12 text-uppercase text-secondary mb-1">Reference</div>
                        <div class="fw-medium">{{ $expense->expense_reference }}</div>
                    </div>
                    <div class="col-md-4">
                        <div class="fs-12 text-uppercase text-secondary mb-1">Expense date</div>
                        <div class="fw-medium">{{ $expense->expense_date?->toDateString() }}</div>
                    </div>
                    <div class="col-md-4">
                        <div class="fs-12 text-uppercase text-secondary mb-1">Category</div>
                        <div class="fw-medium">{{ $expense->category->label() }}</div>
                    </div>
                    <div class="col-md-4">
                        <div class="fs-12 text-uppercase text-secondary mb-1">Amount</div>
                        <div class="fw-medium" id="expenseAmount">{{ $expense->currency_code }} {{ DecimalAmount::format($expense->amountString()) }}</div>
                    </div>
                    <div class="col-md-4">
                        <div class="fs-12 text-uppercase text-secondary mb-1">Currency</div>
                        <div class="fw-medium">{{ $expense->currency_code }}</div>
                    </div>
                    <div class="col-md-4">
                        <div class="fs-12 text-uppercase text-secondary mb-1">Vendor / payee</div>
                        <div class="fw-medium">{{ $expense->payee ?: '—' }}</div>
                    </div>
                    <div class="col-12">
                        <div class="fs-12 text-uppercase text-secondary mb-1">Description</div>
                        <div class="fw-medium">{{ $expense->description }}</div>
                    </div>
                    <div class="col-md-4">
                        <div class="fs-12 text-uppercase text-secondary mb-1">Recorded by</div>
                        <div class="fw-medium">{{ $expense->creator?->email ?: '—' }}</div>
                    </div>
                    <div class="col-md-4">
                        <div class="fs-12 text-uppercase text-secondary mb-1">Recorded at</div>
                        <div class="fw-medium">{{ $expense->created_at?->timezone(config('app.timezone'))->format('Y-m-d H:i') }}</div>
                    </div>
                    @if ($expense->correctsExpense)
                        <div class="col-md-4">
                            <div class="fs-12 text-uppercase text-secondary mb-1">Corrects</div>
                            <div class="fw-medium">
                                <a href="{{ route('expenses.show', $expense->correctsExpense) }}">
                                    {{ $expense->correctsExpense->expense_reference }}
                                </a>
                            </div>
                        </div>
                    @endif
                </div>
            </div>
        </div>

        <div class="card bg-white border border-white rounded-10 mb-4">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-0">Supporting document</h4>
            </div>
            <div class="p-20">
                @if ($expense->supporting_document_file_uuid)
                    <div class="fw-medium">{{ $expense->supporting_document_original_name }}</div>
                    <div class="fs-13 text-body mt-1">File reference {{ $expense->supporting_document_file_uuid }}</div>
                    <div class="d-flex flex-wrap gap-2 mt-3">
                        <a href="{{ route('files.view', $expense->supporting_document_file_uuid) }}"
                            class="btn btn-light border" target="_blank" rel="noopener">
                            View document
                        </a>
                        <a href="{{ route('files.download', $expense->supporting_document_file_uuid) }}"
                            class="btn btn-light border">
                            Download
                        </a>
                    </div>
                @else
                    <p class="text-body mb-0">No supporting document was attached.</p>
                @endif
            </div>
        </div>

        @if ($expense->status === CompanyExpenseStatus::VOIDED)
            <div class="card bg-white border border-white rounded-10 mb-4">
                <div class="p-20 border-bottom">
                    <h4 class="fs-18 mb-0">Void</h4>
                </div>
                <div class="p-20">
                    <div class="row g-3">
                        <div class="col-md-4">
                            <div class="fs-12 text-uppercase text-secondary mb-1">Voided by</div>
                            <div class="fw-medium">{{ $expense->voidedBy?->email ?: '—' }}</div>
                        </div>
                        <div class="col-md-4">
                            <div class="fs-12 text-uppercase text-secondary mb-1">Voided at</div>
                            <div class="fw-medium">{{ $expense->voided_at?->timezone(config('app.timezone'))->format('Y-m-d H:i') }}</div>
                        </div>
                        <div class="col-12">
                            <div class="fs-12 text-uppercase text-secondary mb-1">Reason</div>
                            <div class="fw-medium">{{ $expense->void_reason }}</div>
                        </div>
                    </div>
                </div>
            </div>
        @elseif (auth()->user()?->hasPermission('expenses.void'))
            <div class="card bg-white border border-white rounded-10 mb-4">
                <div class="p-20 border-bottom">
                    <h4 class="fs-18 mb-0">Void expense</h4>
                </div>
                <div class="p-20">
                    <p class="text-body">Voiding keeps this record, including the original amount and currency. It is removed from posted totals. Record a new expense if a replacement amount is required.</p>
                    <form method="POST" action="{{ route('expenses.void', $expense) }}" class="row g-3">
                        @csrf
                        <div class="col-12">
                            <label for="voidReason" class="label fs-14 mb-2">Reason</label>
                            <textarea class="form-control" id="voidReason" name="void_reason" rows="3" maxlength="1000" required>{{ old('void_reason') }}</textarea>
                        </div>
                        <div class="col-12">
                            <button type="submit" class="btn btn-danger text-white">Void this expense</button>
                        </div>
                    </form>
                </div>
            </div>
        @endif

        @if ($expense->corrections->isNotEmpty())
            <div class="card bg-white border border-white rounded-10 mb-4">
                <div class="p-20 border-bottom">
                    <h4 class="fs-18 mb-0">Correction</h4>
                </div>
                <div class="p-20">
                    <ul class="mb-0">
                        @foreach ($expense->corrections as $correction)
                            <li>
                                <a href="{{ route('expenses.show', $correction) }}">{{ $correction->expense_reference }}</a>
                                — {{ $correction->currency_code }} {{ DecimalAmount::format($correction->amountString()) }}
                            </li>
                        @endforeach
                    </ul>
                </div>
            </div>
        @endif
    </div>
@endsection
