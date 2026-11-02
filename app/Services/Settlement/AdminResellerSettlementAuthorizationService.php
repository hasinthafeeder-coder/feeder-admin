<?php

namespace App\Services\Settlement;

use Feeder\Core\Models\ResellerSettlementBatch;
use Feeder\Core\Models\ResellerSettlementInvoice;
use Feeder\Core\Models\User;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Admin Reseller Settlement authorization.
 *
 * Independent from settlements.suppliers.*.
 * Plus Report uses settlements.resellers.view.
 * Minus Report uses settlements.resellers.payments.view.
 * Payment Batches mutations use generate / lock / payments.record.
 */
class AdminResellerSettlementAuthorizationService
{
    public const PERMISSION_VIEW = 'settlements.resellers.view';

    public const PERMISSION_GENERATE = 'settlements.resellers.generate';

    public const PERMISSION_LOCK = 'settlements.resellers.lock';

    public const PERMISSION_PAYMENTS_VIEW = 'settlements.resellers.payments.view';

    public const PERMISSION_RECORD_PAYMENT = 'settlements.resellers.payments.record';

    public function assertCanReadSettlements(?User $actor): void
    {
        if ($actor === null || ! $actor->hasPermission(self::PERMISSION_VIEW)) {
            throw new AccessDeniedHttpException(
                'Forbidden: You do not have permission to access this resource.'
            );
        }
    }

    public function assertCanViewPlusReport(?User $actor): void
    {
        $this->assertCanReadSettlements($actor);
    }

    public function assertCanViewDebtReport(?User $actor): void
    {
        if ($actor === null || ! $actor->hasPermission(self::PERMISSION_PAYMENTS_VIEW)) {
            throw new AccessDeniedHttpException(
                'Forbidden: You do not have permission to access this resource.'
            );
        }
    }

    public function assertCanAccessBatch(?User $actor, ResellerSettlementBatch $batch): void
    {
        $this->assertCanReadSettlements($actor);
    }

    public function assertCanAccessBatchInvoice(
        ?User $actor,
        ResellerSettlementBatch $batch,
        ResellerSettlementInvoice $invoice,
    ): void {
        $this->assertCanAccessBatch($actor, $batch);

        if ((int) $invoice->batch_id !== (int) $batch->id) {
            throw new NotFoundHttpException('Settlement invoice not found for this payment batch.');
        }
    }

    public function assertCanGenerateSettlements(?User $actor): void
    {
        $this->assertCanReadSettlements($actor);

        if ($actor === null || ! $actor->hasPermission(self::PERMISSION_GENERATE)) {
            throw new AccessDeniedHttpException(
                'Forbidden: You do not have permission to generate reseller settlement batches.'
            );
        }
    }

    public function assertCanLockBatch(?User $actor, ResellerSettlementBatch $batch): void
    {
        $this->assertCanAccessBatch($actor, $batch);

        if ($actor === null || ! $actor->hasPermission(self::PERMISSION_LOCK)) {
            throw new AccessDeniedHttpException(
                'Forbidden: You do not have permission to lock reseller settlement batches.'
            );
        }
    }

    public function assertCanRecordPayment(
        ?User $actor,
        ResellerSettlementBatch $batch,
        ResellerSettlementInvoice $invoice,
    ): void {
        $this->assertCanAccessBatchInvoice($actor, $batch, $invoice);

        if ($actor === null || ! $actor->hasPermission(self::PERMISSION_RECORD_PAYMENT)) {
            throw new AccessDeniedHttpException(
                'Forbidden: You do not have permission to record reseller settlement payments.'
            );
        }
    }

    public function assertCanSettleBatch(?User $actor, ResellerSettlementBatch $batch): void
    {
        $this->assertCanAccessBatch($actor, $batch);

        if ($actor === null || ! $actor->hasPermission(self::PERMISSION_RECORD_PAYMENT)) {
            throw new AccessDeniedHttpException(
                'Forbidden: You do not have permission to record reseller settlement payments.'
            );
        }
    }

    public function actorCanGenerate(?User $actor): bool
    {
        return $actor !== null
            && $actor->hasPermission(self::PERMISSION_VIEW)
            && $actor->hasPermission(self::PERMISSION_GENERATE);
    }

    public function actorCanLock(?User $actor): bool
    {
        return $actor !== null
            && $actor->hasPermission(self::PERMISSION_VIEW)
            && $actor->hasPermission(self::PERMISSION_LOCK);
    }

    public function actorCanRecordPayment(?User $actor): bool
    {
        return $actor !== null
            && $actor->hasPermission(self::PERMISSION_VIEW)
            && $actor->hasPermission(self::PERMISSION_RECORD_PAYMENT);
    }

    public function batchEligibleForLockAction(ResellerSettlementBatch $batch): bool
    {
        return $batch->voided_at === null
            && $batch->status === ResellerSettlementBatch::STATUS_OPEN;
    }

    public function invoiceEligibleForPaymentAction(
        ResellerSettlementBatch $batch,
        ResellerSettlementInvoice $invoice,
    ): bool {
        return $batch->voided_at === null
            && $batch->status === ResellerSettlementBatch::STATUS_LOCKED
            && (int) $invoice->batch_id === (int) $batch->id
            && $invoice->instruction_status === ResellerSettlementInvoice::INSTRUCTION_STATUS_ACTIVE
            && (float) $invoice->outstanding_balance > 0
            && ! in_array(
                (string) $invoice->payment_status,
                ResellerSettlementInvoice::finalizedPaymentStatuses(),
                true,
            );
    }

    public function batchEligibleForSettleAction(ResellerSettlementBatch $batch): bool
    {
        return $batch->voided_at === null
            && $batch->status === ResellerSettlementBatch::STATUS_LOCKED
            && $batch->invoices()->whereNull('voided_at')->where('instruction_status', ResellerSettlementInvoice::INSTRUCTION_STATUS_ACTIVE)->exists();
    }
}
