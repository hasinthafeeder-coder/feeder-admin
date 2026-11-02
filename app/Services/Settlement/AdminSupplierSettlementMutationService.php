<?php

namespace App\Services\Settlement;

use Feeder\Core\Exceptions\SupplierSettlementException;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\SupplierPayment;
use Feeder\Core\Models\SupplierSettlementBankExport;
use Feeder\Core\Models\SupplierSettlementBatch;
use Feeder\Core\Models\SupplierSettlementInvoice;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Settlement\SupplierSettlementBankExportService;
use Feeder\Core\Services\Settlement\SupplierSettlementLockService;
use Feeder\Core\Services\Settlement\SupplierSettlementPaymentService;
use Illuminate\Support\Facades\DB;

/**
 * Admin orchestration for supplier settlement lock, bank-export preparation,
 * and one-way payment recording.
 *
 * Delegates all financial rules to feeder-core settlement services.
 * Does not reverse payments, close batches, or void batches.
 */
class AdminSupplierSettlementMutationService
{
    public function __construct(
        private readonly SupplierSettlementLockService $lockService,
        private readonly SupplierSettlementBankExportService $bankExportService,
        private readonly SupplierSettlementPaymentService $paymentService,
        private readonly AdminSupplierSettlementReadService $readService,
    ) {}

    /**
     * @return array{ok: bool, message: string, batch: SupplierSettlementBatch}
     */
    public function lockBatch(SupplierSettlementBatch $batch, User $actor): array
    {
        try {
            $locked = $this->lockService->lock($batch, $actor);
        } catch (SupplierSettlementException $exception) {
            return [
                'ok' => false,
                'message' => $this->describeLockFailure($exception),
                'batch' => $batch->fresh() ?? $batch,
            ];
        }

        return [
            'ok' => true,
            'message' => 'Payment batch locked successfully. Locking is a financial control; review remains your responsibility before bank export.',
            'batch' => $locked,
        ];
    }

    /**
     * Prepare a bank export using the batch market currency only.
     * Never trusts client-supplied currency, amounts, or file paths.
     *
     * @return array{
     *     ok: bool,
     *     message: string,
     *     batch: SupplierSettlementBatch,
     *     export: ?SupplierSettlementBankExport
     * }
     */
    public function prepareBankExport(SupplierSettlementBatch $batch, User $actor): array
    {
        $currencyId = $this->resolveMarketCurrencyId($batch);

        if ($currencyId === null) {
            return [
                'ok' => false,
                'message' => 'Bank export could not be prepared: the batch market currency is missing or invalid.',
                'batch' => $batch->fresh() ?? $batch,
                'export' => null,
            ];
        }

        try {
            $export = $this->bankExportService->prepare($batch, $currencyId, $actor);
        } catch (SupplierSettlementException $exception) {
            return [
                'ok' => false,
                'message' => $this->describePrepareFailure($exception),
                'batch' => $batch->fresh() ?? $batch,
                'export' => null,
            ];
        }

        $freshBatch = $batch->fresh() ?? $batch;

        if ($export->status === SupplierSettlementBankExport::STATUS_FAILED) {
            return [
                'ok' => false,
                'message' => $this->describeExportFailureReason($export->failure_reason),
                'batch' => $freshBatch,
                'export' => $export,
            ];
        }

        if ($export->status !== SupplierSettlementBankExport::STATUS_READY) {
            return [
                'ok' => false,
                'message' => 'Bank export could not be prepared. Review supplier bank accounts and invoice eligibility, then try again.',
                'batch' => $freshBatch,
                'export' => $export,
            ];
        }

        $version = $export->ready_version !== null ? (string) $export->ready_version : '—';

        return [
            'ok' => true,
            'message' => 'Settlement payment instruction workbook prepared (READY v'.$version.'). This does not initiate a transfer or mark suppliers as paid; record payment only after the manual bank transaction is completed outside the system.',
            'batch' => $freshBatch,
            'export' => $export,
        ];
    }

    /**
     * Record a full actual payment against one eligible settlement invoice.
     *
     * Never treats bank-export preparation/download as payment confirmation.
     * Does not reverse payments. Partial amounts are rejected by the core service.
     *
     * @return array{
     *     ok: bool,
     *     message: string,
     *     batch: SupplierSettlementBatch,
     *     invoice: SupplierSettlementInvoice,
     *     payment: ?SupplierPayment
     * }
     */
    public function recordInvoicePayment(
        SupplierSettlementBatch $batch,
        Company $supplierCompany,
        SupplierSettlementInvoice $invoice,
        User $actor,
        mixed $amount,
        int $currencyId,
        string $idempotencyKey,
        bool $bankTransferConfirmed,
        ?string $bankReference = null,
    ): array {
        $ownedInvoice = SupplierSettlementInvoice::query()
            ->whereKey($invoice->getKey())
            ->where('batch_id', $batch->id)
            ->where('supplier_company_id', $supplierCompany->id)
            ->first();

        if ($ownedInvoice === null) {
            return [
                'ok' => false,
                'message' => 'Settlement invoice not found for this supplier in the selected batch.',
                'batch' => $batch->fresh() ?? $batch,
                'invoice' => $invoice,
                'payment' => null,
            ];
        }

        $marketCurrencyId = $this->resolveMarketCurrencyId($batch);
        if ($marketCurrencyId === null) {
            return [
                'ok' => false,
                'message' => 'Payment could not be recorded: the batch market currency is missing or invalid.',
                'batch' => $batch->fresh() ?? $batch,
                'invoice' => $ownedInvoice->fresh() ?? $ownedInvoice,
                'payment' => null,
            ];
        }

        if ((int) $ownedInvoice->currency_id !== $marketCurrencyId) {
            return [
                'ok' => false,
                'message' => 'Payment could not be recorded: invoice currency must match the batch market currency.',
                'batch' => $batch->fresh() ?? $batch,
                'invoice' => $ownedInvoice->fresh() ?? $ownedInvoice,
                'payment' => null,
            ];
        }

        if ((int) $currencyId !== (int) $ownedInvoice->currency_id) {
            return [
                'ok' => false,
                'message' => 'Payment currency must match the invoice currency exactly.',
                'batch' => $batch->fresh() ?? $batch,
                'invoice' => $ownedInvoice->fresh() ?? $ownedInvoice,
                'payment' => null,
            ];
        }

        try {
            $payment = $this->paymentService->record(
                $ownedInvoice,
                $actor,
                $amount,
                $currencyId,
                $idempotencyKey,
                $bankTransferConfirmed,
                $bankReference,
            );
        } catch (SupplierSettlementException $exception) {
            return [
                'ok' => false,
                'message' => $this->describePaymentFailure($exception),
                'batch' => $batch->fresh() ?? $batch,
                'invoice' => $ownedInvoice->fresh() ?? $ownedInvoice,
                'payment' => null,
            ];
        }

        $freshInvoice = $ownedInvoice->fresh() ?? $ownedInvoice;

        return [
            'ok' => true,
            'message' => 'Supplier payment '.$payment->payment_number.' recorded successfully. Invoice '.$freshInvoice->invoice_number.' is now PAID.',
            'batch' => $batch->fresh() ?? $batch,
            'invoice' => $freshInvoice,
            'payment' => $payment,
        ];
    }

    /**
     * Record full ledger payments for every unpaid eligible invoice in a batch.
     *
     * Delegates each invoice to recordInvoicePayment / SupplierSettlementPaymentService.
     * Does not flip batch status columns. All-or-nothing: any invoice failure rolls
     * back payments created by this request. Multi-currency amounts are never combined.
     *
     * @return array{
     *     ok: bool,
     *     message: string,
     *     batch: SupplierSettlementBatch,
     *     payments_recorded: int
     * }
     */
    public function settleBatch(
        SupplierSettlementBatch $batch,
        User $actor,
        string $idempotencyKey,
        bool $bankTransferConfirmed,
        ?string $bankReference = null,
    ): array {
        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '' || strlen($idempotencyKey) > 64) {
            return [
                'ok' => false,
                'message' => 'A valid payment submission key is required.',
                'batch' => $batch->fresh() ?? $batch,
                'payments_recorded' => 0,
            ];
        }

        if (! $bankTransferConfirmed) {
            return [
                'ok' => false,
                'message' => 'Confirm that the manual bank transfer was completed outside the system before recording payment. Preparing or downloading a settlement workbook is not payment confirmation.',
                'batch' => $batch->fresh() ?? $batch,
                'payments_recorded' => 0,
            ];
        }

        $batch->loadMissing(['market', 'invoices']);
        $required = $this->readService->settlementRequiredInvoices($batch->invoices ?? collect());

        if ($this->readService->batchIsFullySettled($required) && $required->isNotEmpty()) {
            return [
                'ok' => true,
                'message' => 'Payment batch '.$batch->batch_number.' is already settled on the payment ledger.',
                'batch' => $batch->fresh() ?? $batch,
                'payments_recorded' => 0,
            ];
        }

        $unsettledRequired = $required->filter(
            fn (SupplierSettlementInvoice $invoice): bool => ! $this->readService->invoiceIsSettledOnLedger($invoice)
        )->values();
        $unpaidEligible = $this->readService->unpaidEligibleSettlementInvoices($batch, $required);

        if ($unpaidEligible->isEmpty()
            || $unpaidEligible->count() !== $unsettledRequired->count()) {
            return [
                'ok' => false,
                'message' => 'This payment batch is not eligible for settlement. Only LOCKED batches where every unpaid required invoice is ACTIVE and in the market currency can be settled.',
                'batch' => $batch->fresh() ?? $batch,
                'payments_recorded' => 0,
            ];
        }

        try {
            $recorded = DB::transaction(function () use (
                $batch,
                $actor,
                $idempotencyKey,
                $bankTransferConfirmed,
                $bankReference,
                $unpaidEligible,
            ): int {
                $count = 0;

                foreach ($unpaidEligible as $invoice) {
                    $supplierCompany = Company::query()->find($invoice->supplier_company_id);
                    if ($supplierCompany === null) {
                        throw new SupplierSettlementException(
                            'SETTLEMENT_INVOICE_BATCH_MISMATCH',
                            'Settlement invoice supplier company was not found for batch settlement.',
                            ['invoice_id' => $invoice->id],
                        );
                    }

                    $result = $this->recordInvoicePayment(
                        $batch,
                        $supplierCompany,
                        $invoice,
                        $actor,
                        $invoice->net_payable ?? $invoice->payable_total,
                        (int) $invoice->currency_id,
                        $this->invoiceSettleIdempotencyKey($idempotencyKey, (int) $invoice->id),
                        $bankTransferConfirmed,
                        $bankReference,
                    );

                    if (! $result['ok']) {
                        throw new SupplierSettlementException(
                            'SETTLEMENT_BATCH_SETTLE_INVOICE_FAILED',
                            $result['message'],
                            [
                                'batch_id' => $batch->id,
                                'invoice_id' => $invoice->id,
                            ],
                        );
                    }

                    $count++;
                }

                return $count;
            });
        } catch (SupplierSettlementException $exception) {
            return [
                'ok' => false,
                'message' => $exception->errorCode === 'SETTLEMENT_BATCH_SETTLE_INVOICE_FAILED'
                    ? $exception->getMessage()
                    : $this->describePaymentFailure($exception),
                'batch' => $batch->fresh() ?? $batch,
                'payments_recorded' => 0,
            ];
        }

        $freshBatch = $batch->fresh() ?? $batch;

        return [
            'ok' => true,
            'message' => 'Payment batch '.$freshBatch->batch_number.' settled successfully. '
                .$recorded.' supplier invoice payment(s) recorded on the payment ledger.',
            'batch' => $freshBatch,
            'payments_recorded' => $recorded,
        ];
    }

    private function invoiceSettleIdempotencyKey(string $batchKey, int $invoiceId): string
    {
        $suffix = ':inv:'.$invoiceId;
        $maxBaseLength = 64 - strlen($suffix);

        if ($maxBaseLength < 1) {
            return substr(hash('sha256', $batchKey.'|'.$invoiceId), 0, 64);
        }

        $base = strlen($batchKey) <= $maxBaseLength
            ? $batchKey
            : substr(hash('sha256', $batchKey), 0, $maxBaseLength);

        return $base.$suffix;
    }

    private function resolveMarketCurrencyId(SupplierSettlementBatch $batch): ?int
    {
        $marketId = (int) $batch->market_id;
        if ($marketId <= 0) {
            return null;
        }

        $currencyId = Market::query()->whereKey($marketId)->value('currency_id');

        return $currencyId !== null ? (int) $currencyId : null;
    }

    private function describePaymentFailure(SupplierSettlementException $exception): string
    {
        return match ($exception->errorCode) {
            'SETTLEMENT_BATCH_VOIDED' => 'A voided payment batch cannot accept payment recording.',
            'SETTLEMENT_BATCH_NOT_LOCKED' => 'Only LOCKED payment batches may have supplier payments recorded.',
            'SETTLEMENT_INVOICE_VOIDED' => 'A voided invoice cannot receive a payment.',
            'SETTLEMENT_INVOICE_NOT_PAYABLE' => 'Only ACTIVE invoices from LOCKED batches may receive payments.',
            'SETTLEMENT_INVOICE_NOT_POSITIVE' => 'Invoice payable total must be positive to record a payment.',
            'SETTLEMENT_INVOICE_BATCH_MISMATCH' => 'Invoice does not belong to the selected payment batch.',
            'SETTLEMENT_PAYMENT_TRANSFER_NOT_CONFIRMED' => 'Confirm that the manual bank transfer was completed outside the system before recording payment. Preparing or downloading a settlement workbook is not payment confirmation.',
            'SETTLEMENT_PAYMENT_AMOUNT_MISMATCH' => 'Payment amount must equal the full outstanding invoice payable total. Partial payments are not supported.',
            'SETTLEMENT_PAYMENT_AMOUNT_INVALID',
            'SETTLEMENT_PAYMENT_AMOUNT_NOT_POSITIVE' => 'Payment amount must be a strictly positive monetary value equal to the full invoice payable total.',
            'SETTLEMENT_PAYMENT_CURRENCY_MISMATCH' => 'Payment currency must match the invoice currency exactly.',
            'SETTLEMENT_INVOICE_ALREADY_PAID' => 'This invoice already has an effective payment and cannot be paid again.',
            'SETTLEMENT_PAYMENT_EFFECTIVE_UPDATE_FAILED' => 'Payment could not be finalized because another payment may have been recorded concurrently. Refresh and review the invoice.',
            'SETTLEMENT_PAYMENT_IDEMPOTENCY_KEY_INVALID' => 'A valid payment submission key is required.',
            'SETTLEMENT_PAYMENT_IDEMPOTENCY_CONFLICT' => 'This payment submission conflicts with a previous attempt. Refresh the page and try again if the invoice is still unpaid.',
            'SETTLEMENT_PAYMENT_EXPORT_LINE_NOT_FOUND',
            'SETTLEMENT_PAYMENT_EXPORT_LINE_MISMATCH' => 'Referenced bank export line is invalid for this invoice.',
            default => 'Supplier payment could not be recorded: '.$exception->getMessage(),
        };
    }

    private function describeLockFailure(SupplierSettlementException $exception): string
    {
        return match ($exception->errorCode) {
            'SETTLEMENT_BATCH_EMPTY' => 'Cannot lock this payment batch because it has no settlement invoices or returned references.',
            'SETTLEMENT_BATCH_VOIDED' => 'A voided payment batch cannot be locked.',
            'SETTLEMENT_BATCH_NOT_OPEN' => 'Only OPEN payment batches can be locked.',
            'SETTLEMENT_BATCH_MARKET_MISMATCH' => 'Payment batch market validation failed. Refresh the page and try again.',
            default => 'Payment batch could not be locked: '.$exception->getMessage(),
        };
    }

    private function describePrepareFailure(SupplierSettlementException $exception): string
    {
        return match ($exception->errorCode) {
            'SETTLEMENT_BATCH_VOIDED' => 'A voided payment batch cannot be exported.',
            'SETTLEMENT_BATCH_NOT_LOCKED' => 'Only LOCKED payment batches can prepare a bank export.',
            'SETTLEMENT_BATCH_MARKET_MISMATCH' => 'Payment batch market validation failed. Refresh the page and try again.',
            'SETTLEMENT_EXPORT_CURRENCY_MISMATCH' => 'Bank exports must use the batch market currency.',
            'SETTLEMENT_CURRENCY_NOT_FOUND' => 'Bank export could not be prepared: market currency was not found.',
            'SETTLEMENT_EXPORT_WORKBOOK_FAILED' => 'Bank export workbook generation failed. Try again after reviewing export configuration.',
            default => 'Bank export could not be prepared: '.$exception->getMessage(),
        };
    }

    private function describeExportFailureReason(?string $failureReason): string
    {
        return match ($failureReason) {
            'NO_ELIGIBLE_INVOICES' => 'Bank export could not be prepared: no eligible supplier invoices were available. Check each supplier has exactly one registered bank account and review invoice eligibility.',
            default => 'Bank export could not be prepared. Review supplier bank accounts and invoice eligibility, then try again.',
        };
    }
}
