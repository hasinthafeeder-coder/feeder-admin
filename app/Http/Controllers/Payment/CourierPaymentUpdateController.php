<?php

namespace App\Http\Controllers\Payment;

use App\Http\Controllers\Controller;
use App\Http\Requests\Payment\SummarizeCourierReceiptFileRequest;
use App\Http\Requests\Payment\UploadCourierReceiptImportRequest;
use Feeder\Core\Models\CourierReceiptImport;
use Feeder\Core\Models\CourierService;
use Feeder\Core\Services\Courier\ReceiptImport\CourierReceiptImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Phase 2B — Courier Payment Update (upload, reconciliation preview, confirmation).
 */
class CourierPaymentUpdateController extends Controller
{
    private const SUMMARY_ROWS_PER_PAGE = 25;

    public function __construct(
        private readonly CourierReceiptImportService $importService,
    ) {}

    public function index(): View
    {
        $courierServices = $this->importService->listCourierServicesForUi();
        $importHistory = $this->importService->paginateImportHistory();

        return view('pages.payments.courier-update', [
            'courierServices' => $courierServices,
            'importHistory' => $importHistory,
            'summaryCounts' => [
                'rows_in_file' => 0,
                'matched' => 0,
                'unmatched' => 0,
                'duplicate' => 0,
            ],
            'previewRows' => [],
            'uploadUrl' => route('payments.courier.preview'),
            'fileSummaryUrl' => route('payments.courier.file-summary'),
            'templateUrl' => route('payments.courier.template'),
            'previewShowUrlTemplate' => url('/payments/courier-update/imports/__IMPORT__'),
            'confirmUrlTemplate' => url('/payments/courier-update/imports/__IMPORT__/confirm'),
            'applyUrlTemplate' => url('/payments/courier-update/imports/__IMPORT__/rows/__ROW__/apply'),
            'summaryUrlTemplate' => url('/payments/courier-update/imports/__IMPORT__/summary'),
        ]);
    }

    public function summary(CourierReceiptImport $import): View
    {
        $summary = $this->importService->getSummaryPageData(Auth::user(), $import);
        $filter = strtoupper(trim((string) request()->query('result', '')));
        $allowed = [
            'MATCHED',
            'UNMATCHED',
            'DUPLICATE',
            'INVALID',
            'ALREADY_APPLIED',
            'AMBIGUOUS',
            'SKIPPED',
            'PREVIOUSLY_PROCESSED',
            'SERVICE_MISMATCH',
        ];

        if (! in_array($filter, $allowed, true)) {
            $filter = '';
        }

        $rows = is_array($summary['rows'] ?? null) ? $summary['rows'] : [];
        if ($filter !== '') {
            $rows = array_values(array_filter(
                $rows,
                static fn (array $row): bool => ($row['match_result'] ?? '') === $filter
            ));
        }

        $perPage = self::SUMMARY_ROWS_PER_PAGE;
        $total = count($rows);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($lastPage, max(1, (int) request()->query('page', 1)));
        $pageRows = array_slice($rows, ($page - 1) * $perPage, $perPage);

        $rowPaginator = new LengthAwarePaginator(
            $pageRows,
            $total,
            $perPage,
            $page,
            [
                'path' => route('payments.courier.imports.summary', $import),
                'pageName' => 'page',
            ]
        );
        $rowPaginator->withQueryString()->fragment('courierImportSummaryRows');

        $summary['rows'] = $pageRows;
        $summary['rowPaginator'] = $rowPaginator;
        $summary['result_filter'] = $filter;

        return view('pages.payments.courier-import-summary', $summary);
    }

    public function downloadOriginal(CourierReceiptImport $import): BinaryFileResponse
    {
        $resolved = $this->importService->resolveOriginalInvoiceDownload($import);

        if ($resolved === null) {
            abort(404, 'The original invoice file could not be found.');
        }

        return response()->download(
            $resolved['absolute_path'],
            $resolved['download_filename']
        );
    }

    public function template(): StreamedResponse
    {
        $serviceUuid = (string) request()->query('courier_service', '');
        $service = CourierService::query()
            ->with('courier')
            ->where('uuid', $serviceUuid)
            ->first();

        if ($service === null) {
            throw ValidationException::withMessages([
                'courier_service' => ['Select a courier service before downloading a template.'],
            ]);
        }

        $csv = $this->importService->templateCsvForService($service);
        $slug = preg_replace('/[^a-z0-9\-]+/i', '-', (string) ($service->courier?->code ?? $service->code)) ?: 'courier';

        return response()->streamDownload(
            static function () use ($csv): void {
                echo $csv;
            },
            'feeder-courier-payment-template-'.$slug.'.csv',
            [
                'Content-Type' => 'text/csv; charset=UTF-8',
            ]
        );
    }

    public function fileSummary(SummarizeCourierReceiptFileRequest $request): JsonResponse
    {
        $service = CourierService::query()
            ->where('uuid', $request->string('courier_service')->toString())
            ->first();

        if ($service === null) {
            throw ValidationException::withMessages([
                'courier_service' => ['The selected courier service was not found.'],
            ]);
        }

        return response()->json([
            'data' => $this->importService->summarizeUploadedFile($service, $request->file('file')),
        ]);
    }

    public function preview(UploadCourierReceiptImportRequest $request): JsonResponse
    {
        $service = CourierService::query()
            ->where('uuid', $request->string('courier_service')->toString())
            ->first();

        if ($service === null) {
            throw ValidationException::withMessages([
                'courier_service' => ['The selected courier service was not found.'],
            ]);
        }

        $result = $this->importService->uploadAndPreview(
            Auth::user(),
            $service,
            $request->file('file'),
            (int) $request->integer('order_count'),
            $request->input('total_collected_cod'),
            $request->input('delivery_charge'),
            $request->input('net_income'),
        );

        return response()->json([
            'data' => $result,
            'message' => 'Courier payment file previewed. No order statuses were changed.',
        ]);
    }

    public function show(CourierReceiptImport $import): JsonResponse
    {
        $result = $this->importService->getPreview(Auth::user(), $import);

        return response()->json([
            'data' => $result,
        ]);
    }

    public function apply(CourierReceiptImport $import, int $rowNumber): JsonResponse|RedirectResponse
    {
        $result = $this->importService->applyRow(Auth::user(), $import, $rowNumber);
        $applied = (bool) ($result['applied'] ?? false);
        $outcome = (string) ($result['application']['outcome'] ?? '');
        $message = (string) ($result['application']['message'] ?? 'Remittance row was not applied.');
        $status = $applied || in_array($outcome, ['already_applied', 'blocked'], true) ? 200 : 422;

        if (! request()->expectsJson()) {
            return redirect()
                ->route('payments.courier.imports.summary', $import)
                ->with($applied ? 'status' : 'warning', $message);
        }

        return response()->json([
            'data' => $result,
            'message' => $message,
        ], $status);
    }

    public function confirm(CourierReceiptImport $import): JsonResponse
    {
        $result = $this->importService->confirm(Auth::user(), $import);

        $delivered = (int) ($result['confirmation']['delivered_count'] ?? 0);
        $returned = (int) ($result['confirmation']['returned_count'] ?? 0);
        $skipped = (int) ($result['confirmation']['skipped_count'] ?? 0);
        $ineligible = (int) ($result['confirmation']['ineligible_count'] ?? 0);
        $summaryUrl = route('payments.courier.imports.summary', $import);

        $result['summary_url'] = $summaryUrl;

        return response()->json([
            'data' => $result,
            'redirect_url' => $summaryUrl,
            'message' => sprintf(
                'Courier receipt import confirmed. Delivered: %d. Returned: %d. Skipped: %d. Ineligible at confirmation: %d.',
                $delivered,
                $returned,
                $skipped,
                $ineligible
            ),
        ]);
    }
}
