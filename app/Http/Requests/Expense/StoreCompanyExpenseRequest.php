<?php

namespace App\Http\Requests\Expense;

use Feeder\Core\Enums\CompanyExpenseCategory;
use Feeder\Core\Services\Expense\CompanyExpenseLedgerService;
use Feeder\Core\Support\DecimalAmount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StoreCompanyExpenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission(CompanyExpenseLedgerService::PERMISSION_CREATE) ?? false;
    }

    public function rules(): array
    {
        return [
            'expense_date' => ['required', 'date_format:Y-m-d'],
            'category' => ['required', 'string', Rule::enum(CompanyExpenseCategory::class)],
            'description' => ['required', 'string', 'max:2000'],
            'amount' => ['required', 'string', function (string $attribute, mixed $value, \Closure $fail): void {
                try {
                    DecimalAmount::normalizePositive($value, $attribute);
                } catch (ValidationException $exception) {
                    $fail($exception->errors()[$attribute][0] ?? 'Amount must be a positive number with up to 2 decimal places.');
                }
            }],
            'currency_id' => ['required', 'integer', Rule::exists('currencies', 'id')->where(
                fn ($query) => $query->where('is_active', true)->whereNull('deleted_at')
            )],
            'payee' => ['nullable', 'string', 'max:200'],
            'corrects_expense_reference' => ['nullable', 'string', 'max:40'],
            'supporting_document' => ['nullable', 'file', 'extensions:pdf,jpg,jpeg,png', 'max:10240'],
        ];
    }
}
