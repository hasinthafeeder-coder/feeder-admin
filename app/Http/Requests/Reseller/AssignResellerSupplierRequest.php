<?php

namespace App\Http\Requests\Reseller;

use Feeder\Core\Enums\CompanyClassification;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AssignResellerSupplierRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('resellers.suppliers.assign') ?? false;
    }

    public function rules(): array
    {
        return [
            'company_classification' => [
                'required',
                Rule::enum(CompanyClassification::class),
            ],
            'supplier' => ['required', 'string', 'max:50'],
        ];
    }

    public function messages(): array
    {
        return [
            'company_classification.required' => 'Please select a classification before assigning suppliers.',
            'company_classification.enum' => 'The selected company classification is invalid.',
            'supplier.required' => 'Please select a supplier.',
        ];
    }
}
