@extends('layout_main.app')

@section('content')
    <div class="main-content-container overflow-hidden">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4 mt-1">
            <div>
                <h3 class="mb-1">Record expense</h3>
                <p class="fs-15 text-body mb-0">Record a company expense in its own currency. Courier remittance, supplier invoices, reseller settlements, and bank-transfer fees are not entered here.</p>
            </div>
            <a href="{{ route('expenses.index') }}" class="btn btn-light border">Back to expenses</a>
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

            @if ($currencies->isEmpty())
                <p class="text-body mb-0">No active currency is available. An expense cannot be recorded until a currency exists.</p>
            @else
                <form method="POST" action="{{ route('expenses.store') }}" enctype="multipart/form-data" class="row g-3">
                    @csrf
                    <div class="col-md-4">
                        <label for="expenseDate" class="label fs-14 mb-2">Expense date</label>
                        <input type="date" class="form-control" id="expenseDate" name="expense_date"
                            value="{{ old('expense_date') }}" required>
                    </div>
                    <div class="col-md-4">
                        <label for="expenseCategory" class="label fs-14 mb-2">Category</label>
                        <select class="form-select form-control" id="expenseCategory" name="category" required>
                            <option value="">Select a category</option>
                            @foreach ($categories as $category)
                                <option value="{{ $category->value }}" @selected(old('category') === $category->value)>
                                    {{ $category->label() }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label for="expensePayee" class="label fs-14 mb-2">Vendor / payee</label>
                        <input type="text" class="form-control" id="expensePayee" name="payee" maxlength="200"
                            value="{{ old('payee') }}">
                    </div>
                    <div class="col-12">
                        <label for="expenseDescription" class="label fs-14 mb-2">Description</label>
                        <textarea class="form-control" id="expenseDescription" name="description" rows="3" maxlength="2000" required>{{ old('description') }}</textarea>
                    </div>
                    <div class="col-md-4">
                        <label for="expenseAmount" class="label fs-14 mb-2">Amount</label>
                        <input type="text" class="form-control" id="expenseAmount" name="amount" inputmode="decimal"
                            value="{{ old('amount') }}" placeholder="0.00" required>
                    </div>
                    <div class="col-md-4">
                        <label for="expenseCurrency" class="label fs-14 mb-2">Currency</label>
                        <select class="form-select form-control" id="expenseCurrency" name="currency_id" required>
                            <option value="">Select a currency</option>
                            @foreach ($currencies as $currency)
                                <option value="{{ $currency->id }}" @selected((string) old('currency_id') === (string) $currency->id)>
                                    {{ $currency->iso_code }} — {{ $currency->name }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label for="expenseDocument" class="label fs-14 mb-2">Supporting document</label>
                        <input type="file" class="form-control" id="expenseDocument" name="supporting_document"
                            accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png">
                        <div class="fs-13 text-body mt-1">Optional. PDF, JPG, or PNG up to 10 MB.</div>
                    </div>
                    <div class="col-12">
                        <label for="expenseCorrection" class="label fs-14 mb-2">Replaces voided expense</label>
                        <input type="text" class="form-control" id="expenseCorrection" name="corrects_expense_reference"
                            value="{{ old('corrects_expense_reference') }}" maxlength="40"
                            placeholder="EXP-YYYYMMDD-0001">
                        <div class="fs-13 text-body mt-1">Leave blank for a new expense. To correct a posted amount, void the original first. The original amount is kept, and this record points at it.</div>
                    </div>
                    <div class="col-12 d-flex gap-2">
                        <button type="submit" class="btn btn-primary text-white">Record expense</button>
                        <a href="{{ route('expenses.index') }}" class="btn btn-light border">Cancel</a>
                    </div>
                </form>
            @endif
        </div>
    </div>
@endsection
