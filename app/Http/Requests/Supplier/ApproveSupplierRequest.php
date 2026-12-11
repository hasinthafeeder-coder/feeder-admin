<?php

namespace App\Http\Requests\Supplier;

use Feeder\Core\Enums\CompanyClassification;
use Feeder\Core\Enums\SupplierType;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ApproveSupplierRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        /** @var User|null $user */
        $user = $this->route('user');

        if ($user && $user->status === UserStatus::PENDING) {
            return [
                'supplier_type' => [
                    'required',
                    Rule::enum(SupplierType::class),
                ],
                'company_classification' => [
                    'required',
                    Rule::enum(CompanyClassification::class),
                ],
            ];
        }

        return [];
    }

    public function messages(): array
    {
        return [
            'supplier_type.required' => 'Supplier type is required.',
            'supplier_type.enum' => 'The selected supplier type is invalid.',
            'company_classification.required' => 'Company classification is required.',
            'company_classification.enum' => 'The selected company classification is invalid.',
        ];
    }
}
