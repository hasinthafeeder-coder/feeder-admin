<?php

namespace App\Http\Requests\Employee;

use App\Services\Employee\EmployeeService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;

class StoreEmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'first_name' => trim((string) $this->input('first_name')),
            'last_name' => trim((string) $this->input('last_name')),
            'email' => strtolower(trim((string) $this->input('email'))),
            'phone' => ($phone = trim((string) $this->input('phone', ''))) === '' ? null : $phone,
            'nic' => ($nic = trim((string) $this->input('nic', ''))) === '' ? null : $nic,
        ]);
    }

    public function rules(): array
    {
        return [
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:150', Rule::unique('users', 'email')],
            'phone' => ['nullable', 'string', 'max:20'],
            'nic' => ['nullable', 'string', 'max:12', Rule::unique('user_profiles', 'nic')],
            'password' => ['required', 'confirmed', Password::defaults()],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', 'max:191'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            foreach ((array) $this->input('permissions', []) as $permission) {
                $slug = (string) $permission;
                if (
                    str_starts_with($slug, 'employees.')
                    || in_array($slug, EmployeeService::MANAGEMENT_PERMISSION_SLUGS, true)
                ) {
                    $validator->errors()->add(
                        'permissions',
                        'Employee management permissions cannot be assigned to employees.'
                    );

                    return;
                }
            }
        });
    }

    /**
     * @return array{
     *     first_name: string,
     *     last_name: string,
     *     email: string,
     *     phone: string|null,
     *     password: string,
     *     nic: string|null,
     *     permissions: list<string>
     * }
     */
    public function employeePayload(): array
    {
        $validated = $this->validated();

        return [
            'first_name' => $validated['first_name'],
            'last_name' => $validated['last_name'],
            'email' => $validated['email'],
            'phone' => $validated['phone'] ?? null,
            'password' => $validated['password'],
            'nic' => $validated['nic'] ?? null,
            'permissions' => array_values($validated['permissions'] ?? []),
        ];
    }
}
