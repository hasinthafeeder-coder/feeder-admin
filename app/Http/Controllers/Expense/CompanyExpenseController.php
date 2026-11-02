<?php

namespace App\Http\Controllers\Expense;

use App\Http\Controllers\Controller;
use App\Http\Requests\Expense\IndexCompanyExpenseRequest;
use App\Http\Requests\Expense\StoreCompanyExpenseRequest;
use App\Http\Requests\Expense\VoidCompanyExpenseRequest;
use App\Services\Expense\AdminCompanyExpenseListService;
use Feeder\Core\Enums\CompanyExpenseCategory;
use Feeder\Core\Models\CompanyExpense;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Expense\CompanyExpenseLedgerService;
use Feeder\Core\Services\Expense\RecordCompanyExpenseData;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class CompanyExpenseController extends Controller
{
    public function __construct(
        private readonly CompanyExpenseLedgerService $ledger,
        private readonly AdminCompanyExpenseListService $expenses,
    ) {}

    public function index(IndexCompanyExpenseRequest $request): View
    {
        return view('pages.expenses.index', [
            'expenses' => $this->expenses->paginate($request),
            'filters' => $this->expenses->filters($request),
            'categories' => CompanyExpenseCategory::cases(),
            'currencies' => $this->ledger->currenciesForFilter(),
            'postedTotals' => $this->ledger->postedTotalsByCurrency(),
        ]);
    }

    public function create(): View
    {
        return view('pages.expenses.create', [
            'categories' => CompanyExpenseCategory::cases(),
            'currencies' => $this->ledger->activeCurrencies(),
        ]);
    }

    public function store(StoreCompanyExpenseRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $expense = $this->ledger->record(
            $actor,
            new RecordCompanyExpenseData(
                expenseDate: $validated['expense_date'],
                category: CompanyExpenseCategory::from($validated['category']),
                description: $validated['description'],
                amount: $validated['amount'],
                currencyId: (int) $validated['currency_id'],
                payee: $validated['payee'] ?? null,
                correctsExpenseReference: $validated['corrects_expense_reference'] ?? null,
            ),
            $request->file('supporting_document'),
        );

        return redirect()
            ->route('expenses.show', $expense)
            ->with('success', 'Expense recorded.');
    }

    public function show(CompanyExpense $expense): View
    {
        return view('pages.expenses.show', [
            'expense' => $this->ledger->loadForDisplay($expense),
        ]);
    }

    public function voidExpense(VoidCompanyExpenseRequest $request, CompanyExpense $expense): RedirectResponse
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $this->ledger->void($expense, $actor, (string) $request->validated('void_reason'));

        return redirect()
            ->route('expenses.show', $expense)
            ->with('success', 'Expense voided. The original amount is unchanged and is excluded from posted totals.');
    }
}
