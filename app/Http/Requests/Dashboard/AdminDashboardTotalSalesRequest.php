<?php

namespace App\Http\Requests\Dashboard;

use App\Services\Dashboard\AdminDashboardTotalSalesService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdminDashboardTotalSalesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission('dashboard.view') ?? false;
    }

    public function rules(): array
    {
        return [
            'period' => ['nullable', 'string', Rule::in(AdminDashboardTotalSalesService::PERIODS)],
        ];
    }

    public function period(): string
    {
        $period = $this->validated('period');

        return app(AdminDashboardTotalSalesService::class)->normalizePeriod(
            is_string($period) ? $period : null
        );
    }
}
