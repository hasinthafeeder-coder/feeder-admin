<?php

namespace App\Services\Settlement;

use Feeder\Core\Exceptions\ResellerSettlementException;
use Feeder\Core\Models\ResellerPayment;
use Feeder\Core\Models\ResellerSettlementBatch;
use Feeder\Core\Models\ResellerSettlementInvoice;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Settlement\ResellerSettlementLockService;
use Feeder\Core\Services\Settlement\ResellerSettlementPaymentService;
use Illuminate\Support\Facades\DB;

/**
 * Admin orchestration for reseller settlement lock and payment recording.
 */
class AdminResellerSettlementMutationService
{
    public function __construct(
        private readonly ResellerSettlementLockService $lockService,
        private readonly ResellerSettlementPaymentService $paymentService,
        private readonly AdminResellerSettlementReadService $readService,
    ) {}

    /**
     * @return array{ok: bool, message: string, batch: ResellerSettlementBatch}
     */
    public function lockBatch(ResellerSettlementBatch $batch, User $actor): array
    {
        try {
            $locked = $this->lockService->lock($batch, $actor);
        } catch (ResellerSettlementException $exception) {
            return [
                'ok' => false,
                'message' => $this->lockFailureMessage($exception),
                'batch' => $batch->fresh() ?? $batch,
            ];
        }

        return [
            'ok' => true,
            'message' => 'Reseller payment batch locked successfully. Review remains your responsibility before recording payments.',
            'batch' => $locked,
        ];
    }

    private function lockFailureMessage(ResellerSettlementException $exception): string
    {
        if ($exception->errorCode === 'RESELLER_SETTLEMENT_BATCH_EMPTY') {
            return 'This payment batch cannot be locked because it has no invoices, review items, or Minus Report deduction lines. Empty batches stay OPEN for audit; generate eligible content before locking.';
        }

        return $exception->getMessage();
    }

    /**
     * @return array{ok: bool, message: string, payment: ?ResellerPayment, invoice: ResellerSettlementInvoice}
     */
    public function recordInvoicePayment(
        ResellerSettlementInvoice $invoice,
        User $actor,
        mixed $amount,
        int $currencyId,
        string $idempotencyKey,
        bool $transferConfirmed,
        ?string $paymentReference = null,
    ): array {
        try {
            $payment = $this->paymentService->record(
                $invoice,
                $actor,
                $amount,
                $currencyId,
                $idempotencyKey,
                $transferConfirmed,
                $paymentReference,
            );
        } catch (ResellerSettlementException $exception) {
            return [
                'ok' => false,
                'message' => $exception->getMessage(),
                'payment' => null,
                'invoice' => $invoice->fresh() ?? $invoice,
            ];
        }

        $freshInvoice = $invoice->fresh() ?? $invoice;

        return [
            'ok' => true,
            'message' => sprintf(
                'Payment %s recorded. Invoice outstanding balance is now %s %s.',
                $payment->payment_number,
                $freshInvoice->currency_code_snapshot,
                number_format((float) $freshInvoice->outstanding_balance, 2, '.', ''),
            ),
            'payment' => $payment,
            'invoice' => $freshInvoice,
        ];
    }

    /**
     * Record full payment for every unpaid eligible invoice in a batch.
     *
     * Mirrors the supplier settlement batch settle flow: all eligible unpaid
     * invoices must settle in one transaction or the entire batch settlement fails.
     *
     * @return array{ok: bool, message: string, batch: ResellerSettlementBatch, payments_recorded: int}
     */
    public function settleBatch(
        ResellerSettlementBatch $batch,
        User $actor,
        string $idempotencyKey,
        bool $transferConfirmed,
        ?string $paymentReference = null,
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

        if (! $transferConfirmed) {
            return [
                'ok' => false,
                'message' => 'Confirm that the transfer to the reseller has been completed outside the system before recording payment.',
                'batch' => $batch->fresh() ?? $batch,
                'payments_recorded' => 0,
            ];
        }

        $batch->loadMissing(['market', 'invoices']);
        $required = $this->readService->requiredSettlementInvoices($batch->invoices ?? collect());

        if ($this->readService->batchIsFullySettled($required) && $required->isNotEmpty()) {
            return [
                'ok' => true,
                'message' => 'Payment batch '.$batch->batch_number.' is already settled on the payment ledger.',
                'batch' => $batch->fresh() ?? $batch,
                'payments_recorded' => 0,
            ];
        }

        $unsettledRequired = $required
            ->filter(fn (ResellerSettlementInvoice $invoice): bool => ! $this->readService->invoiceIsSettledOnLedger($invoice))
            ->values();
        $unpaidEligible = $this->readService->unpaidEligibleSettlementInvoices($batch, $required);

        if ($unpaidEligible->isEmpty() || $unpaidEligible->count() !== $unsettledRequired->count()) {
            return [
                'ok' => false,
                'message' => 'This payment batch is not eligible for settlement. Only LOCKED batches with unpaid ACTIVE invoices in the market currency can be settled.',
                'batch' => $batch->fresh() ?? $batch,
                'payments_recorded' => 0,
            ];
        }

        try {
            $recorded = DB::transaction(function () use (
                $batch,
                $actor,
                $idempotencyKey,
                $transferConfirmed,
                $paymentReference,
                $unpaidEligible,
            ): int {
                $count = 0;

                foreach ($unpaidEligible as $invoice) {
                    $result = $this->recordInvoicePayment(
                        $invoice,
                        $actor,
                        $invoice->net_payable,
                        (int) $invoice->currency_id,
                        $this->invoiceSettleIdempotencyKey($idempotencyKey, (int) $invoice->id),
                        $transferConfirmed,
                        $paymentReference,
                    );

                    if (! $result['ok']) {
                        throw new ResellerSettlementException(
                            'RESELLER_SETTLEMENT_BATCH_SETTLE_INVOICE_FAILED',
                            $result['message'],
                            ['batch_id' => $batch->id, 'invoice_id' => $invoice->id],
                        );
                    }

                    $count++;
                }

                return $count;
            });
        } catch (ResellerSettlementException $exception) {
            return [
                'ok' => false,
                'message' => $exception->errorCode === 'RESELLER_SETTLEMENT_BATCH_SETTLE_INVOICE_FAILED'
                    ? $exception->getMessage()
                    : $exception->getMessage(),
                'batch' => $batch->fresh() ?? $batch,
                'payments_recorded' => 0,
            ];
        }

        $freshBatch = $batch->fresh() ?? $batch;

        return [
            'ok' => true,
            'message' => 'Payment batch '.$freshBatch->batch_number.' settled successfully. '
                .$recorded.' reseller invoice payment(s) recorded on the payment ledger.',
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
}
