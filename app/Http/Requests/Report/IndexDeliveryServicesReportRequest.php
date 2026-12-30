<?php

namespace App\Http\Requests\Report;

use App\Services\Report\DeliveryServicesReportService;
use Illuminate\Foundation\Http\FormRequest;

class IndexDeliveryServicesReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission(DeliveryServicesReportService::PERMISSION) ?? false;
    }

    public function rules(): array
    {
        return [
            'market_id' => ['nullable', 'integer', 'min:1'],
            'courier_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function marketId(): ?int
    {
        $value = $this->validated('market_id');

        return $value !== null ? (int) $value : null;
    }

    public function courierId(): ?int
    {
        $value = $this->validated('courier_id');

        return $value !== null ? (int) $value : null;
    }
}
