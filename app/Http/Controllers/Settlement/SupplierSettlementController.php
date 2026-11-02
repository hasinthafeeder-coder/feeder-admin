<?php

namespace App\Http\Controllers\Settlement;

use App\Http\Controllers\Controller;
use App\Services\Settlement\AdminSupplierDailySettlementGenerationService;
use App\Services\Settlement\AdminSupplierSettlementAuthorizationService;
use App\Services\Settlement\AdminSupplierSettlementInvoicePdfService;
use App\Services\Settlement\AdminSupplierSettlementManualGenerationService;
use App\Services\Settlement\AdminSupplierSettlementMutationService;
use App\Services\Settlement\AdminSupplierSettlementOutstandingSummaryService;
use App\Services\Settlement\AdminSupplierSettlementReadService;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\SupplierPayment;
use Feeder\Core\Models\SupplierSettlementBankExport;
use Feeder\Core\Models\SupplierSettlementBatch;
use Feeder\Core\Models\SupplierSettlementInvoice;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Settlement\SupplierSettlementBankExportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Admin Supplier Settlement presentation and authorized financial mutations.
 *
 * Mutations implemented here: manual preview/generate, lock batch, prepare bank
 * export, record payment. Payment reversal, batch close, and batch void remain
 * out of scope.
 */
class SupplierSettlementController extends Controller
{
    public function __construct(
        private readonly AdminSupplierSettlementAuthorizationService $authorization,
        private readonly AdminSupplierSettlementReadService $readService,
        private readonly AdminSupplierSettlementInvoicePdfService $invoicePdfService,
        private readonly AdminSupplierSettlementMutationService $mutationService,
        private readonly AdminSupplierSettlementManualGenerationService $manualGenerationService,
        private readonly AdminSupplierDailySettlementGenerationService $dailyGenerationService,
        private readonly AdminSupplierSettlementOutstandingSummaryService $outstandingSummary,
        private readonly SupplierSettlementBankExportService $bankExportService,
    ) {}

    public function batches(Request $request): View
    {
        $actor = $this->actor($request);
        $this->authorization->assertCanReadSettlements($actor);

        return view('pages.settlements.suppliers.batches', $this->batchesViewData($actor));
    }

    public function previewGeneration(Request $request): View|RedirectResponse
    {
        $actor = $this->actor($request);
        $this->authorization->assertCanGenerateSettlements($actor);

        $validated = $this->validateGenerationInput($request);

        $preview = $this->manualGenerationService->preview(
            (int) $validated['market_id'],
            (string) $validated['settlement_date'],
            (string) $validated['batch_type'],
        );

        return view('pages.settlements.suppliers.batches', array_merge(
            $this->batchesViewData($actor),
            [
                'generationPreview' => $preview,
                'generationForm' => [
                    'market_id' => (string) $validated['market_id'],
                    'settlement_date' => (string) $validated['settlement_date'],
                    'batch_type' => (string) $validated['batch_type'],
                ],
            ],
        ));
    }

    public function generate(Request $request): RedirectResponse
    {
        $actor = $this->actor($request);
        $this->authorization->assertCanGenerateSettlements($actor);

        $validated = $this->validateGenerationInput($request);
        $request->validate([
            'confirm_generate' => ['required', 'accepted'],
        ], [
            'confirm_generate.required' => 'Confirm that you want to generate this settlement batch.',
            'confirm_generate.accepted' => 'Confirm that you want to generate this settlement batch.',
        ]);

        /** @var User $actor */
        $result = $this->manualGenerationService->generate(
            (int) $validated['market_id'],
            (string) $validated['settlement_date'],
            (string) $validated['batch_type'],
            $actor,
        );

        if (! $result['ok'] || $result['batch'] === null) {
            return redirect()
                ->route('settlements.suppliers.batches')
                ->withInput($request->only(['market_id', 'settlement_date', 'batch_type']))
                ->with('error', $result['message']);
        }

        return redirect()
            ->route('settlements.suppliers.batches.show', $result['batch'])
            ->with('success', $result['message']);
    }

    public function generateEligible(Request $request): RedirectResponse
    {
        $actor = $this->actor($request);
        $this->authorization->assertCanGenerateSettlements($actor);

        $request->validate([
            'confirm_generate' => ['required', 'accepted'],
        ], [
            'confirm_generate.required' => 'Confirm that you want to generate eligible supplier settlement batches.',
            'confirm_generate.accepted' => 'Confirm that you want to generate eligible supplier settlement batches.',
        ]);

        /** @var User $actor */
        $result = $this->dailyGenerationService->generateEligible($actor);
        $flash = match ((string) ($result['outcome'] ?? 'failed')) {
            'success' => 'success',
            'empty' => 'warning',
            default => 'error',
        };

        return redirect()
            ->route('settlements.suppliers.batches')
            ->with($flash, (string) ($result['message'] ?? 'Supplier settlement batch generation failed.'));
    }

    public function showBatch(Request $request, SupplierSettlementBatch $batch): View
    {
        $actor = $this->actor($request);
        $this->authorization->assertCanAccessBatch($actor, $batch);

        $batch = $this->readService->loadBatch($batch);

        return view('pages.settlements.suppliers.batch-show', [
            'batch' => $batch,
            'supplierInvoices' => $this->readService->paginateBatchSupplierInvoices($batch),
            'displayActor' => fn (?object $user): string => $this->readService->displayActor($user),
            'canLockBatch' => $this->authorization->actorCanLock($actor)
                && $this->authorization->batchEligibleForLockAction($batch),
            'canPrepareBankExport' => $this->authorization->actorCanPrepareBankExport($actor)
                && $this->authorization->batchEligibleForPrepareBankExportAction($batch),
        ]);
    }

    public function lockBatch(Request $request, SupplierSettlementBatch $batch): RedirectResponse
    {
        $actor = $this->actor($request);
        $this->authorization->assertCanLockBatch($actor, $batch);

        $request->validate([
            'confirm_lock' => ['required', 'accepted'],
        ], [
            'confirm_lock.required' => 'Confirm that this payment batch has been reviewed before locking.',
            'confirm_lock.accepted' => 'Confirm that this payment batch has been reviewed before locking.',
        ]);

        /** @var User $actor */
        $result = $this->mutationService->lockBatch($batch, $actor);

        $redirect = redirect()->route('settlements.suppliers.batches.show', $result['batch']);

        if (! $result['ok']) {
            return $redirect->with('error', $result['message']);
        }

        return $redirect->with('success', $result['message']);
    }

    public function prepareBankExport(Request $request, SupplierSettlementBatch $batch): RedirectResponse
    {
        $actor = $this->actor($request);
        $this->authorization->assertCanPrepareBankExport($actor, $batch);

        /** @var User $actor */
        $result = $this->mutationService->prepareBankExport($batch, $actor);

        $redirect = redirect()->route('settlements.suppliers.batches.show', $result['batch']);

        if (! $result['ok']) {
            return $redirect->with('error', $result['message']);
        }

        return $redirect->with('success', $result['message']);
    }

    public function printBatch(Request $request, SupplierSettlementBatch $batch): View
    {
        $this->authorization->assertCanAccessBatch($this->actor($request), $batch);

        $batch = $this->readService->loadBatch($batch);

        return view('pages.settlements.suppliers.batch-print', [
            'batch' => $batch,
            'displayActor' => fn (?object $user): string => $this->readService->displayActor($user),
        ]);
    }

    public function showBatchSupplier(Request $request, SupplierSettlementBatch $batch, Company $company): View
    {
        $actor = $this->actor($request);
        $this->authorization->assertCanAccessBatchSupplier($actor, $batch, $company);

        $detail = $this->readService->loadBatchSupplierDetail($batch, $company);
        $canRecordPayment = $this->authorization->actorCanRecordPayment($actor);

        return view('pages.settlements.suppliers.batch-supplier-show', [
            'batch' => $detail['batch'],
            'supplierCompany' => $detail['supplierCompany'],
            'invoices' => $detail['invoices'],
            'returnedReferences' => $detail['returnedReferences'],
            'canRecordPayment' => $canRecordPayment,
            'invoiceEligibleForPayment' => fn (SupplierSettlementInvoice $invoice): bool => $canRecordPayment
                && $this->authorization->invoiceEligibleForPaymentAction($detail['batch'], $invoice),
            'displayActor' => fn (?object $user): string => $this->readService->displayActor($user),
        ]);
    }

    public function recordPayment(
        Request $request,
        SupplierSettlementBatch $batch,
        Company $company,
        SupplierSettlementInvoice $invoice,
    ): RedirectResponse {
        $actor = $this->actor($request);
        $this->authorization->assertCanRecordPayment($actor, $batch, $company, $invoice);

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'currency_id' => ['required', 'integer'],
            'idempotency_key' => ['required', 'string', 'max:64'],
            'bank_transfer_confirmed' => ['required', 'accepted'],
            'bank_reference' => ['nullable', 'string', 'max:100'],
        ], [
            'bank_transfer_confirmed.required' => 'Confirm that the bank transfer occurred before recording payment.',
            'bank_transfer_confirmed.accepted' => 'Confirm that the bank transfer occurred before recording payment.',
            'amount.gt' => 'Payment amount must be strictly positive and equal the full invoice payable total.',
        ]);

        /** @var User $actor */
        $result = $this->mutationService->recordInvoicePayment(
            $batch,
            $company,
            $invoice,
            $actor,
            $validated['amount'],
            (int) $validated['currency_id'],
            (string) $validated['idempotency_key'],
            true,
            $validated['bank_reference'] ?? null,
        );

        $redirect = redirect()->route('settlements.suppliers.batches.suppliers.show', [
            $result['batch'],
            $company,
        ]);

        if (! $result['ok']) {
            return $redirect->with('error', $result['message']);
        }

        return $redirect->with('success', $result['message']);
    }

    public function settleBatch(Request $request, SupplierSettlementBatch $batch): RedirectResponse
    {
        $actor = $this->actor($request);
        $this->authorization->assertCanSettleBatch($actor, $batch);

        $validated = $request->validate([
            'idempotency_key' => ['required', 'string', 'max:64'],
            'bank_transfer_confirmed' => ['required', 'accepted'],
            'bank_reference' => ['nullable', 'string', 'max:100'],
        ], [
            'bank_transfer_confirmed.required' => 'Confirm that the bank transfer occurred before recording payment.',
            'bank_transfer_confirmed.accepted' => 'Confirm that the bank transfer occurred before recording payment.',
            'idempotency_key.required' => 'A valid payment submission key is required.',
        ]);

        /** @var User $actor */
        $result = $this->mutationService->settleBatch(
            $batch,
            $actor,
            (string) $validated['idempotency_key'],
            true,
            $validated['bank_reference'] ?? null,
        );

        $redirect = redirect()->route('settlements.suppliers.batches');

        if (! $result['ok']) {
            return $redirect->with('error', $result['message']);
        }

        return $redirect->with('success', $result['message']);
    }

    public function printSupplierInvoice(
        Request $request,
        SupplierSettlementBatch $batch,
        Company $company,
        SupplierSettlementInvoice $invoice,
    ): View {
        $this->authorization->assertCanAccessBatchSupplierInvoice(
            $this->actor($request),
            $batch,
            $company,
            $invoice,
        );

        $detail = $this->readService->loadBatchSupplierInvoice($batch, $company, $invoice);

        return view('pages.settlements.suppliers.invoice-print', [
            'batch' => $detail['batch'],
            'supplierCompany' => $detail['supplierCompany'],
            'invoice' => $detail['invoice'],
        ]);
    }

    public function downloadSupplierInvoicePdf(
        Request $request,
        SupplierSettlementBatch $batch,
        Company $company,
        SupplierSettlementInvoice $invoice,
    ): Response {
        $this->authorization->assertCanAccessBatchSupplierInvoice(
            $this->actor($request),
            $batch,
            $company,
            $invoice,
        );

        $detail = $this->readService->loadBatchSupplierInvoice($batch, $company, $invoice);

        return $this->invoicePdfService->download($detail);
    }

    public function downloadBatchExport(
        Request $request,
        SupplierSettlementBatch $batch,
        SupplierSettlementBankExport $export,
    ): BinaryFileResponse|RedirectResponse|Response {
        $this->authorization->assertCanAccessBatchExport($this->actor($request), $batch, $export);

        $ownedExport = $this->readService->findReadyExportForBatch($batch, $export);

        if ($ownedExport === null) {
            return redirect()
                ->route('settlements.suppliers.batches.show', $batch)
                ->with('error', 'No READY bank workbook is available for this payment batch export.');
        }

        $absolutePath = $this->bankExportService->resolveStoredWorkbookAbsolutePath($ownedExport);

        if ($absolutePath === null) {
            return redirect()
                ->route('settlements.suppliers.batches.show', $batch)
                ->with('error', 'The bank workbook file is missing or invalid. No download was started.');
        }

        $downloadName = filled($ownedExport->original_filename)
            ? (string) $ownedExport->original_filename
            : 'supplier-settlement-'.$ownedExport->uuid.'.xlsx';

        return response()->download(
            $absolutePath,
            $downloadName,
            [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ]
        );
    }

    public function bankAccounts(Request $request): View
    {
        $this->authorization->assertCanAccessBankAccounts($this->actor($request));

        $designations = $this->readService->paginateAccountDesignations();
        $recentAccounts = $this->readService->recentCompanyBankAccounts();

        return view('pages.settlements.suppliers.bank-accounts', [
            'designations' => $designations,
            'recentAccounts' => $recentAccounts,
            'maskAccountNumber' => fn (?string $number): string => $this->readService->maskAccountNumber($number),
            'displayActor' => fn (?object $user): string => $this->readService->displayActor($user),
        ]);
    }

    public function bankExports(Request $request): View
    {
        $this->authorization->assertCanReadSettlements($this->actor($request));

        $exports = $this->readService->paginateBankExports();

        return view('pages.settlements.suppliers.bank-exports', [
            'exports' => $exports,
            'isExportDownloadable' => fn (SupplierSettlementBankExport $export): bool => $this->readService->isExportEligibleForDownload($export),
            'displayActor' => fn (?object $user): string => $this->readService->displayActor($user),
        ]);
    }

    public function showBankExport(Request $request, SupplierSettlementBankExport $export): View
    {
        $this->authorization->assertCanAccessBankExport($this->actor($request), $export);

        $export = $this->readService->loadBankExport($export);

        return view('pages.settlements.suppliers.bank-export-show', [
            'export' => $export,
            'isExportDownloadable' => fn (SupplierSettlementBankExport $row): bool => $this->readService->isExportEligibleForDownload($row),
            'maskAccountNumber' => fn (?string $number): string => $this->readService->maskAccountNumber($number),
            'displayActor' => fn (?object $user): string => $this->readService->displayActor($user),
        ]);
    }

    public function payments(Request $request): View
    {
        $this->authorization->assertCanReadSettlements($this->actor($request));

        $resolvedFilters = $this->readService->resolveSupplierPaymentReportFilters(
            $request->input('supplier_company_id'),
            $request->input('payment_date_from'),
            $request->input('payment_date_to'),
        );

        $supplierCompanyId = $resolvedFilters['supplier_company_id'];
        $filterSuppliers = $this->readService->listPaymentFilterSuppliers();
        $selectedSupplierCompanyId = $supplierCompanyId !== null && $supplierCompanyId > 0
            ? $supplierCompanyId
            : null;
        $selectedSupplierCompany = $this->readService->findPaymentFilterSupplierCompany(
            $selectedSupplierCompanyId
        );

        $supplierBreakdown = $this->readService->paginateSupplierPaymentBreakdown(
            20,
            null,
            $supplierCompanyId,
            $resolvedFilters['payment_date_from'],
            $resolvedFilters['payment_date_to'],
            $resolvedFilters['date_range_invalid'],
        );

        $hasActiveFilters = $selectedSupplierCompanyId !== null
            || $resolvedFilters['payment_date_from'] !== null
            || $resolvedFilters['payment_date_to'] !== null
            || $resolvedFilters['date_range_invalid'];

        $filters = [
            'supplier_company_id' => $selectedSupplierCompanyId !== null
                ? (string) $selectedSupplierCompanyId
                : '',
            'payment_date_from' => $resolvedFilters['payment_date_from'] ?? '',
            'payment_date_to' => $resolvedFilters['payment_date_to'] ?? '',
        ];

        // Retain last list filters so payment detail can return to the same report scope.
        $request->session()->put('supplier_payments_list_filters', array_filter(
            $filters,
            static fn (string $value): bool => $value !== ''
        ));

        return view('pages.settlements.suppliers.payments', [
            'supplierBreakdown' => $supplierBreakdown,
            'filterSuppliers' => $filterSuppliers,
            'selectedSupplierCompany' => $selectedSupplierCompany,
            'hasActiveFilters' => $hasActiveFilters,
            'dateRangeInvalid' => $resolvedFilters['date_range_invalid'],
            'filters' => $filters,
        ]);
    }

    public function showPayment(Request $request, SupplierPayment $payment): View
    {
        $this->authorization->assertCanAccessPayment($this->actor($request), $payment);

        $payment = $this->readService->loadPayment($payment);
        $listFilters = $request->session()->get('supplier_payments_list_filters', []);
        if (! is_array($listFilters)) {
            $listFilters = [];
        }

        return view('pages.settlements.suppliers.payment-show', [
            'payment' => $payment,
            'supplierCompanyName' => $this->readService->displayPaymentSupplierCompanyName($payment),
            'displayActor' => fn (?object $user): string => $this->readService->displayActor($user),
            'paymentsIndexUrl' => route(
                'settlements.suppliers.payments',
                array_filter(
                    $listFilters,
                    static fn ($value): bool => $value !== null && $value !== ''
                )
            ),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function batchesViewData(?User $actor): array
    {
        $canGenerate = $this->authorization->actorCanGenerate($actor);

        return [
            'batches' => $this->readService->paginateBatches(),
            'canGenerateSettlements' => $canGenerate,
            'canRecordPayment' => $this->authorization->actorCanRecordPayment($actor),
            'eligibleSummary' => $this->outstandingSummary->summarize(),
            'generationMarkets' => $canGenerate
                ? $this->manualGenerationService->listEligibleMarkets()
                : collect(),
            'generationPreview' => null,
            'generationForm' => [
                'market_id' => (string) old('market_id', ''),
                'settlement_date' => (string) old('settlement_date', ''),
                'batch_type' => (string) old('batch_type', AdminSupplierSettlementManualGenerationService::BATCH_TYPE_DAILY),
            ],
        ];
    }

    /**
     * @return array{market_id: int|string, settlement_date: string, batch_type: string}
     */
    private function validateGenerationInput(Request $request): array
    {
        return $request->validate([
            'market_id' => ['required', 'integer'],
            'settlement_date' => ['required', 'date_format:Y-m-d'],
            'batch_type' => ['required', 'in:DAILY,CATCH_UP'],
        ], [
            'market_id.required' => 'Select a market.',
            'settlement_date.required' => 'Select a settlement business date.',
            'settlement_date.date_format' => 'Settlement business date must use YYYY-MM-DD format.',
            'batch_type.in' => 'Batch type must be DAILY or CATCH_UP.',
        ]);
    }

    private function actor(Request $request): ?User
    {
        $user = $request->user();

        return $user instanceof User ? $user : null;
    }
}
