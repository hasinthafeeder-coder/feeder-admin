<?php

namespace App\Http\Requests\Employee;

use Feeder\Core\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class UpdateEmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $password = $this->input('password');
        if ($password === null || (is_string($password) && trim($password) === '')) {
            $this->merge([
                'password' => null,
                'password_confirmation' => null,
            ]);
        }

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
        $employeeUserId = $this->routeEmployee()?->id;
        $employeeProfileId = $this->routeEmployee()?->profile?->id;

        return [
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => [
                'required',
                'email',
                'max:150',
                Rule::unique('users', 'email')->ignore($employeeUserId),
            ],
            'phone' => ['nullable', 'string', 'max:20'],
            'nic' => [
                'nullable',
                'string',
                'max:12',
                Rule::unique('user_profiles', 'nic')->ignore($employeeProfileId),
            ],
            'password' => ['nullable', 'confirmed', Password::defaults()],
        ];
    }

    /**
     * @return array{
     *     first_name: string,
     *     last_name: string,
     *     email: string,
     *     phone: string|null,
     *     nic: string|null,
     *     password?: string
     * }
     */
    public function employeePayload(): array
    {
        $validated = $this->validated();
        $payload = [
            'first_name' => $validated['first_name'],
            'last_name' => $validated['last_name'],
            'email' => $validated['email'],
            'phone' => $validated['phone'] ?? null,
            'nic' => $validated['nic'] ?? null,
        ];

        if (! empty($validated['password'])) {
            $payload['password'] = $validated['password'];
        }

        return $payload;
    }

    private function routeEmployee(): ?User
    {
        $uuid = (string) $this->route('employee');
        if ($uuid === '') {
            return null;
        }

        return User::query()->where('uuid', $uuid)->with('profile')->first();
    }
}
