<?php

namespace App\Services\Expense;

use App\Http\Requests\Expense\IndexCompanyExpenseRequest;
use Feeder\Core\Models\CompanyExpense;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Admin expense list. Totals are calculated by the ledger service so a
 * filtered or voided row cannot be added into a currency total here.
 */
class AdminCompanyExpenseListService
{
    public const PER_PAGE = 15;

    public function paginate(IndexCompanyExpenseRequest $request): LengthAwarePaginator
    {
        return $this->filtered($this->filters($request))
            ->with(['currency', 'creator'])
            ->orderByDesc('expense_date')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();
    }

    /**
     * @return array{search: string, category: string, currency_id: string, status: string, date_from: string, date_to: string}
     */
    public function filters(IndexCompanyExpenseRequest $request): array
    {
        $validated = $request->validated();

        return [
            'search' => trim((string) ($validated['search'] ?? '')),
            'category' => (string) ($validated['category'] ?? ''),
            'currency_id' => (string) ($validated['currency_id'] ?? ''),
            'status' => (string) ($validated['status'] ?? ''),
            'date_from' => (string) ($validated['date_from'] ?? ''),
            'date_to' => (string) ($validated['date_to'] ?? ''),
        ];
    }

    /**
     * @param  array{search: string, category: string, currency_id: string, status: string, date_from: string, date_to: string}  $filters
     * @return Builder<CompanyExpense>
     */
    private function filtered(array $filters): Builder
    {
        $query = CompanyExpense::query();

        if ($filters['search'] !== '') {
            $term = '%'.addcslashes($filters['search'], '%_\\').'%';
            $query->where(function (Builder $inner) use ($term): void {
                $inner->where('expense_reference', 'like', $term)
                    ->orWhere('description', 'like', $term)
                    ->orWhere('payee', 'like', $term);
            });
        }

        if ($filters['category'] !== '') {
            $query->where('category', $filters['category']);
        }

        if ($filters['currency_id'] !== '') {
            $query->where('currency_id', (int) $filters['currency_id']);
        }

        if ($filters['status'] !== '') {
            $query->where('status', $filters['status']);
        }

        if ($filters['date_from'] !== '') {
            $query->whereDate('expense_date', '>=', $filters['date_from']);
        }

        if ($filters['date_to'] !== '') {
            $query->whereDate('expense_date', '<=', $filters['date_to']);
        }

        return $query;
    }
}
