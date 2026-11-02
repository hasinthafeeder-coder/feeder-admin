<?php

namespace App\Http\Controllers\Settlement;

use App\Http\Controllers\Controller;
use App\Services\Settlement\AdminResellerDailySettlementGenerationService;
use App\Services\Settlement\AdminResellerPaymentBatchOutstandingSummaryService;
use App\Services\Settlement\AdminResellerSettlementAuthorizationService;
use App\Services\Settlement\AdminResellerSettlementInvoicePdfService;
use App\Services\Settlement\AdminResellerSettlementManualGenerationService;
use App\Services\Settlement\AdminResellerSettlementMutationService;
use App\Services\Settlement\AdminResellerSettlementReadService;
use Feeder\Core\Models\ResellerPayment;
use Feeder\Core\Models\ResellerSettlementBatch;
use Feeder\Core\Models\ResellerSettlementInvoice;
use Feeder\Core\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Admin Reseller Settlement Payment Batches.
 *
 * Mutations: preview/generate, lock, record payment (including partial).
 * Print/PDF are read-only and never mark invoices paid.
 */
class ResellerSettlementController extends Controller
{
    public function __construct(
        private readonly AdminResellerSettlementAuthorizationService $authorization,
        private readonly AdminResellerSettlementReadService $readService,
        private readonly AdminResellerSettlementInvoicePdfService $invoicePdfService,
        private readonly AdminResellerSettlementMutationService $mutationService,
        private readonly AdminResellerSettlementManualGenerationService $manualGenerationService,
        private readonly AdminResellerDailySettlementGenerationService $dailyGenerationService,
        private readonly AdminResellerPaymentBatchOutstandingSummaryService $outstandingSummary,
    ) {}

    public function batches(Request $request): View
    {
        $actor = $this->actor($request);
        $this->authorization->assertCanReadSettlements($actor);

        return view('pages.settlements.resellers.batches', $this->batchesViewData($actor, $request));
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

        return view('pages.settlements.resellers.batches', array_merge(
            $this->batchesViewData($actor, $request),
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
                ->route('settlements.resellers.batches')
                ->withInput($request->only(['market_id', 'settlement_date', 'batch_type']))
                ->with('error', $result['message']);
        }

        return redirect()
            ->route('settlements.resellers.batches.show', $result['batch'])
            ->with('success', $result['message']);
    }

    public function generatePlus(Request $request): RedirectResponse
    {
        return $this->generateReport($request, ResellerSettlementBatch::REPORT_TYPE_PLUS);
    }

    public function generateMinus(Request $request): RedirectResponse
    {
        return $this->generateReport($request, ResellerSettlementBatch::REPORT_TYPE_MINUS);
    }

    public function showBatch(Request $request, ResellerSettlementBatch $batch): View
    {
        $actor = $this->actor($request);
        $this->authorization->assertCanAccessBatch($actor, $batch);

        $batch = $this->readService->loadBatch($batch);

        return view('pages.settlements.resellers.batch-show', [
            'batch' => $batch,
            'invoices' => $this->readService->paginateBatchInvoices($batch),
            'deductionLines' => $this->readService->paginateDeductionLines($batch),
            'displayActor' => fn (?object $user): string => $this->readService->displayActor($user),
            'canLockBatch' => $this->authorization->actorCanLock($actor)
                && $this->authorization->batchEligibleForLockAction($batch),
            'canSettleBatch' => $this->authorization->actorCanRecordPayment($actor)
                && $this->authorization->batchEligibleForSettleAction($batch),
        ]);
    }

    public function lockBatch(Request $request, ResellerSettlementBatch $batch): RedirectResponse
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

        $redirect = redirect()->route('settlements.resellers.batches.show', $result['batch']);

        if (! $result['ok']) {
            return $redirect->with('error', $result['message']);
        }

        return $redirect->with('success', $result['message']);
    }

    public function printBatch(Request $request, ResellerSettlementBatch $batch): View
    {
        $this->authorization->assertCanAccessBatch($this->actor($request), $batch);

        $batch = $this->readService->loadBatch($batch);

        return view('pages.settlements.resellers.batch-print', [
            'batch' => $batch,
            'displayActor' => fn (?object $user): string => $this->readService->displayActor($user),
        ]);
    }

    public function showInvoice(
        Request $request,
        ResellerSettlementBatch $batch,
        ResellerSettlementInvoice $invoice,
    ): View {
        $actor = $this->actor($request);
        $this->authorization->assertCanAccessBatchInvoice($actor, $batch, $invoice);

        $detail = $this->readService->loadBatchInvoiceDetail($batch, $invoice);
        $canRecordPayment = $this->authorization->actorCanRecordPayment($actor);

        return view('pages.settlements.resellers.invoice-show', [
            'batch' => $detail['batch'],
            'invoice' => $detail['invoice'],
            'canRecordPayment' => $canRecordPayment,
            'invoiceEligibleForPayment' => $canRecordPayment
                && $this->authorization->invoiceEligibleForPaymentAction($detail['batch'], $detail['invoice']),
            'displayActor' => fn (?object $user): string => $this->readService->displayActor($user),
            'idempotencyKey' => (string) Str::ulid(),
        ]);
    }

    public function printInvoice(
        Request $request,
        ResellerSettlementBatch $batch,
        ResellerSettlementInvoice $invoice,
    ): View {
        $this->authorization->assertCanAccessBatchInvoice($this->actor($request), $batch, $invoice);
        $detail = $this->readService->loadBatchInvoiceDetail($batch, $invoice);

        return view('pages.settlements.resellers.invoice-print', $detail);
    }

    public function downloadInvoicePdf(
        Request $request,
        ResellerSettlementBatch $batch,
        ResellerSettlementInvoice $invoice,
    ): Response {
        $this->authorization->assertCanAccessBatchInvoice($this->actor($request), $batch, $invoice);
        $detail = $this->readService->loadBatchInvoiceDetail($batch, $invoice);

        return $this->invoicePdfService->download($detail);
    }

    public function recordPayment(
        Request $request,
        ResellerSettlementBatch $batch,
        ResellerSettlementInvoice $invoice,
    ): RedirectResponse {
        $actor = $this->actor($request);
        $this->authorization->assertCanRecordPayment($actor, $batch, $invoice);

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'currency_id' => ['required', 'integer'],
            'idempotency_key' => ['required', 'string', 'max:64'],
            'transfer_confirmed' => ['required', 'accepted'],
            'payment_reference' => ['nullable', 'string', 'max:100'],
        ], [
            'transfer_confirmed.required' => 'Confirm that the transfer to the reseller has been completed outside the system.',
            'transfer_confirmed.accepted' => 'Confirm that the transfer to the reseller has been completed outside the system.',
        ]);

        /** @var User $actor */
        $result = $this->mutationService->recordInvoicePayment(
            $invoice,
            $actor,
            $validated['amount'],
            (int) $validated['currency_id'],
            (string) $validated['idempotency_key'],
            true,
            $validated['payment_reference'] ?? null,
        );

        $redirect = redirect()->route('settlements.resellers.batches.invoices.show', [
            'batch' => $batch,
            'invoice' => $result['invoice'],
        ]);

        if (! $result['ok']) {
            return $redirect->with('error', $result['message']);
        }

        return $redirect->with('success', $result['message']);
    }

    public function settleBatch(Request $request, ResellerSettlementBatch $batch): RedirectResponse
    {
        $actor = $this->actor($request);
        $this->authorization->assertCanSettleBatch($actor, $batch);

        $validated = $request->validate([
            'idempotency_key' => ['required', 'string', 'max:64'],
            'transfer_confirmed' => ['required', 'accepted'],
            'payment_reference' => ['nullable', 'string', 'max:100'],
        ], [
            'transfer_confirmed.required' => 'Confirm that the transfer to the reseller has been completed outside the system.',
            'transfer_confirmed.accepted' => 'Confirm that the transfer to the reseller has been completed outside the system.',
            'idempotency_key.required' => 'A valid payment submission key is required.',
        ]);

        /** @var User $actor */
        $result = $this->mutationService->settleBatch(
            $batch,
            $actor,
            (string) $validated['idempotency_key'],
            true,
            $validated['payment_reference'] ?? null,
        );

        $redirect = redirect()->route('settlements.resellers.batches');

        if (! $result['ok']) {
            return $redirect->with('error', $result['message']);
        }

        return $redirect->with('success', $result['message']);
    }

    public function payments(Request $request): View
    {
        $actor = $this->actor($request);
        $this->authorization->assertCanReadSettlements($actor);

        return view('pages.settlements.resellers.payments', [
            'payments' => $this->readService->paginatePayments(),
            'displayActor' => fn (?object $user): string => $this->readService->displayActor($user),
        ]);
    }

    public function showPayment(Request $request, ResellerPayment $payment): View
    {
        $this->authorization->assertCanReadSettlements($this->actor($request));

        return view('pages.settlements.resellers.payment-show', [
            'payment' => $this->readService->loadPayment($payment),
            'displayActor' => fn (?object $user): string => $this->readService->displayActor($user),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function batchesViewData(?User $actor, ?Request $request = null): array
    {
        $summaries = $this->outstandingSummary->summarize();
        $reportTypeFilter = $this->resolveBatchReportTypeFilter($request);

        return [
            'batches' => $this->readService->paginateBatches(20, $reportTypeFilter),
            'batchReportTypeFilter' => $reportTypeFilter,
            'batchReportTypeCounts' => $this->readService->batchReportTypeCounts(),
            'canGenerateSettlements' => $this->authorization->actorCanGenerate($actor),
            'canRecordPayment' => $this->authorization->actorCanRecordPayment($actor),
            'plusSummary' => $summaries['plus'],
            'minusSummary' => $summaries['minus'],
            'generationMarkets' => $this->manualGenerationService->listEligibleMarkets(),
            'generationPreview' => null,
            'generationForm' => [
                'market_id' => old('market_id', ''),
                'settlement_date' => old('settlement_date', ''),
                'batch_type' => old('batch_type', 'DAILY'),
            ],
        ];
    }

    /**
     * Active Payment Batches tab. Empty / unknown → All (includes COMBINED).
     */
    private function resolveBatchReportTypeFilter(?Request $request): ?string
    {
        if ($request === null) {
            return null;
        }

        $reportType = strtoupper(trim((string) $request->query('report_type', '')));

        if ($reportType === ResellerSettlementBatch::REPORT_TYPE_PLUS
            || $reportType === ResellerSettlementBatch::REPORT_TYPE_MINUS) {
            return $reportType;
        }

        return null;
    }

    private function generateReport(Request $request, string $reportType): RedirectResponse
    {
        $actor = $this->actor($request);
        $this->authorization->assertCanGenerateSettlements($actor);

        $label = $reportType === ResellerSettlementBatch::REPORT_TYPE_MINUS ? 'Minus Report' : 'Plus Report';
        $request->validate([
            'confirm_generate' => ['required', 'accepted'],
        ], [
            'confirm_generate.required' => 'Confirm that you want to generate the '.$label.'.',
            'confirm_generate.accepted' => 'Confirm that you want to generate the '.$label.'.',
        ]);

        /** @var User $actor */
        $result = $this->dailyGenerationService->generateReport($actor, $reportType);
        $flash = match ((string) ($result['outcome'] ?? 'failed')) {
            'success' => 'success',
            'empty', 'partial' => 'warning',
            default => 'error',
        };

        return redirect()
            ->route('settlements.resellers.batches')
            ->with($flash, (string) ($result['message'] ?? $label.' generation failed.'));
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
        ]);
    }

    private function actor(Request $request): ?User
    {
        $user = $request->user();

        return $user instanceof User ? $user : null;
    }
}
