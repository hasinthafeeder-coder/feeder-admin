<?php

namespace App\Http\Requests\Expense;

use Feeder\Core\Services\Expense\CompanyExpenseLedgerService;
use Illuminate\Foundation\Http\FormRequest;

class VoidCompanyExpenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission(CompanyExpenseLedgerService::PERMISSION_VOID) ?? false;
    }

    public function rules(): array
    {
        return [
            'void_reason' => ['required', 'string', 'min:3', 'max:1000'],
        ];
    }
}
