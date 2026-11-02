<?php

namespace App\Http\Requests\Payment;

use Feeder\Core\Services\Courier\ReceiptImport\CourierReceiptSpreadsheetReader;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * HTTP contract for Admin Courier Payment Update preview upload.
 *
 * Domain-layer money normalization and COD − delivery charge checks remain
 * authoritative in CourierReceiptImportService; this request rejects malformed
 * payloads before the import workflow runs.
 */
class UploadCourierReceiptImportRequest extends FormRequest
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
            'order_count' => ['required', 'integer', 'min:0'],
            'total_collected_cod' => ['required', 'numeric', 'min:0'],
            'delivery_charge' => ['required', 'numeric', 'min:0'],
            'net_income' => ['required', 'numeric'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $cod = $this->input('total_collected_cod');
            $charge = $this->input('delivery_charge');
            $netIncome = $this->input('net_income');

            if (! is_numeric($cod) || ! is_numeric($charge) || ! is_numeric($netIncome)) {
                return;
            }

            $codString = (string) $cod;
            $chargeString = (string) $charge;
            $netString = (string) $netIncome;

            if (
                str_contains($codString, 'e') || str_contains($codString, 'E')
                || str_contains($chargeString, 'e') || str_contains($chargeString, 'E')
                || str_contains($netString, 'e') || str_contains($netString, 'E')
            ) {
                $validator->errors()->add('net_income', 'Scientific notation is not allowed for monetary amounts.');

                return;
            }

            $expected = number_format(((float) $cod) - ((float) $charge), 2, '.', '');
            $provided = number_format((float) $netIncome, 2, '.', '');

            if ($expected !== $provided) {
                $validator->errors()->add(
                    'net_income',
                    'Net Income must equal Total Collected COD minus Delivery Charge.'
                );
            }
        });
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
            'order_count.required' => 'Order count is required.',
            'order_count.integer' => 'Order count must be a whole number greater than or equal to 0.',
            'order_count.min' => 'Order count must be a whole number greater than or equal to 0.',
            'total_collected_cod.required' => 'Total Collected COD is required.',
            'total_collected_cod.numeric' => 'Total Collected COD must be a valid numeric amount.',
            'total_collected_cod.min' => 'Total Collected COD cannot be negative.',
            'delivery_charge.required' => 'Delivery Charge is required.',
            'delivery_charge.numeric' => 'Delivery Charge must be a valid numeric amount.',
            'delivery_charge.min' => 'Delivery Charge cannot be negative.',
            'net_income.required' => 'Net Income is required.',
            'net_income.numeric' => 'Net Income must be a valid numeric amount.',
        ];
    }
}
