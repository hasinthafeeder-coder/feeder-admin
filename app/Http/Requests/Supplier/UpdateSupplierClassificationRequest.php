<?php

namespace App\Http\Requests\Supplier;

use Feeder\Core\Enums\CompanyClassification;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSupplierClassificationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'company_classification' => [
                'required',
                Rule::enum(CompanyClassification::class),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'company_classification.required' => 'Company classification is required.',
            'company_classification.enum' => 'The selected company classification is invalid.',
        ];
    }
}
