<?php

namespace App\Http\Requests\Payment;

use Feeder\Core\Services\Courier\ReceiptImport\CourierReceiptSpreadsheetReader;
use Illuminate\Foundation\Http\FormRequest;

/**
 * File-only contract for loading Step 3 totals before preview.
 *
 * Operator-entered totals are not required here. Preview remains the step
 * that persists an import.
 */
class SummarizeCourierReceiptFileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxKilobytes = (int) ceil(CourierReceiptSpreadsheetReader::MAX_FILE_BYTES / 1024);

        return [
            'courier_service' => ['required', 'uuid', 'exists:courier_services,uuid'],
            'file' => [
                'required',
                'file',
                'max:'.$maxKilobytes,
                'extensions:csv,xlsx',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'courier_service.required' => 'Select a courier service before uploading a payment file.',
            'courier_service.exists' => 'The selected courier service was not found.',
            'file.required' => 'A courier payment file is required.',
            'file.max' => 'The import file must be 5 MB or smaller.',
            'file.extensions' => 'Unsupported file type. Upload a .csv or .xlsx file.',
        ];
    }
}
