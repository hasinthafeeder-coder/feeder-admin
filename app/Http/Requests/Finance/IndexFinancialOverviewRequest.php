<?php

namespace App\Http\Requests\Finance;

use App\Services\Finance\AdminFinancialOverviewService;
use App\Services\Finance\FinancialOverviewPeriod;
use Illuminate\Foundation\Http\FormRequest;

class IndexFinancialOverviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission(AdminFinancialOverviewService::PERMISSION_VIEW) ?? false;
    }

    public function rules(): array
    {
        return [
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'page' => ['nullable', 'integer', 'min:1'],
            'report_only' => ['nullable', 'in:0,1,true,false'],
        ];
    }

    public function period(): FinancialOverviewPeriod
    {
        $validated = $this->validated();
        $from = $validated['date_from'] ?? null;
        $to = $validated['date_to'] ?? null;

        return new FinancialOverviewPeriod(
            is_string($from) && $from !== '' ? $from : null,
            is_string($to) && $to !== '' ? $to : null,
        );
    }
}
