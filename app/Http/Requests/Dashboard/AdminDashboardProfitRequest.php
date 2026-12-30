<?php

namespace App\Http\Requests\Dashboard;

use App\Services\Dashboard\AdminDashboardProfitService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdminDashboardProfitRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null
            && $user->hasPermission('dashboard.view')
            && $user->hasPermission(AdminDashboardProfitService::PERMISSION_VIEW);
    }

    public function rules(): array
    {
        return [
            'period' => ['nullable', 'string', Rule::in(array_keys(AdminDashboardProfitService::PERIOD_LABELS))],
        ];
    }

    public function period(): string
    {
        return $this->validated('period') ?? AdminDashboardProfitService::DEFAULT_PERIOD;
    }
}
