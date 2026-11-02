<?php

namespace App\Http\Requests\Expense;

use Feeder\Core\Enums\CompanyExpenseCategory;
use Feeder\Core\Enums\CompanyExpenseStatus;
use Feeder\Core\Services\Expense\CompanyExpenseLedgerService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexCompanyExpenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission(CompanyExpenseLedgerService::PERMISSION_VIEW) ?? false;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', Rule::enum(CompanyExpenseCategory::class)],
            'currency_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'string', Rule::enum(CompanyExpenseStatus::class)],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
