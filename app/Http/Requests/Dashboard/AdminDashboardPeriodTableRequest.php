<?php

namespace App\Http\Requests\Dashboard;

use App\Services\Dashboard\AdminDashboardPeriod;
use App\Services\Dashboard\AdminDashboardSellerRankingService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Period and page of the seller ranking and Supplier Details tables.
 */
class AdminDashboardPeriodTableRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission('dashboard.view') ?? false;
    }

    public function rules(): array
    {
        return [
            'period' => ['nullable', 'string', Rule::enum(AdminDashboardPeriod::class)],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'ranking' => [
                Rule::requiredIf($this->routeIs('dashboard.seller-ranking')),
                'string',
                Rule::in(AdminDashboardSellerRankingService::RANKINGS),
            ],
        ];
    }

    public function period(): AdminDashboardPeriod
    {
        return AdminDashboardPeriod::tryFrom((string) $this->validated('period')) ?? AdminDashboardPeriod::DEFAULT;
    }

    public function page(): int
    {
        return (int) ($this->validated('page') ?? 1);
    }

    public function ranking(): string
    {
        return (string) $this->validated('ranking');
    }
}
