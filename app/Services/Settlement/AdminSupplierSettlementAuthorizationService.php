<?php

namespace App\Services\Settlement;

use Feeder\Core\Models\Company;
use Feeder\Core\Models\SupplierPayment;
use Feeder\Core\Models\SupplierSettlementBankExport;
use Feeder\Core\Models\SupplierSettlementBatch;
use Feeder\Core\Models\SupplierSettlementInvoice;
use Feeder\Core\Models\User;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Admin Supplier Settlement authorization.
 *
 * Established Admin access model:
 *
 * 1. Feature gate (read): `settlements.suppliers.view` (route middleware; re-checked here).
 * 2. Financial mutations use dedicated settlement permissions (lock, bank-export prepare,
 *    payment record) — never the read gate alone.
 * 3. Data scope: global for any authenticated Admin actor who holds the required permission.
 * 4. No Admin market-access or company-access table/service exists.
 * 5. ResellerMarketAccessService scopes reseller companies only, not Admin users.
 * 6. SUPER_ADMIN user_type maps to the ADMIN portal for menus; settlement data
 *    access follows the same permission + global scope pattern used elsewhere
 *    (e.g. Admin payment-proof review when review permissions are held).
 *
 * Resource graph integrity (independent of market/company user scoping):
 * - A bank export must belong to the requested payment batch.
 * - A settlement invoice must belong to the requested payment batch and supplier.
 * - Supplier drill-down membership (batch + supplier company) remains enforced
 *   in AdminSupplierSettlementReadService::loadBatchSupplierDetail.
 */
class AdminSupplierSettlementAuthorizationService
{
    public const PERMISSION_VIEW = 'settlements.suppliers.view';

    public const PERMISSION_GENERATE = 'settlements.suppliers.generate';

    public const PERMISSION_LOCK = 'settlements.suppliers.lock';

    public const PERMISSION_PREPARE_BANK_EXPORT = 'settlements.suppliers.bank_exports.prepare';

    public const PERMISSION_RECORD_PAYMENT = 'settlements.suppliers.payments.record';

    public function assertCanReadSettlements(?User $actor): void
    {
        if ($actor === null || ! $actor->hasPermission(self::PERMISSION_VIEW)) {
            throw new AccessDeniedHttpException(
                'Forbidden: You do not have permission to access this resource.'
            );
        }
    }

    public function assertCanAccessBatch(?User $actor, SupplierSettlementBatch $batch): void
    {
        $this->assertCanReadSettlements($actor);
    }

    public function assertCanAccessBatchSupplier(
        ?User $actor,
        SupplierSettlementBatch $batch,
        Company $supplierCompany,
    ): void {
        $this->assertCanAccessBatch($actor, $batch);
    }

    public function assertCanAccessBatchSupplierInvoice(
        ?User $actor,
        SupplierSettlementBatch $batch,
        Company $supplierCompany,
        SupplierSettlementInvoice $invoice,
    ): void {
        $this->assertCanAccessBatch($actor, $batch);

        if ((int) $invoice->batch_id !== (int) $batch->id) {
            throw new NotFoundHttpException('Settlement invoice not found for this payment batch.');
        }

        if ((int) $invoice->supplier_company_id !== (int) $supplierCompany->id) {
            throw new NotFoundHttpException('Settlement invoice not found for this supplier in the selected batch.');
        }
    }

    public function assertCanAccessBatchExport(
        ?User $actor,
        SupplierSettlementBatch $batch,
        SupplierSettlementBankExport $export,
    ): void {
        $this->assertCanAccessBatch($actor, $batch);

        if ((int) $export->batch_id !== (int) $batch->id) {
            throw new NotFoundHttpException('Bank export not found for this payment batch.');
        }
    }

    public function assertCanAccessBankExport(?User $actor, SupplierSettlementBankExport $export): void
    {
        $this->assertCanReadSettlements($actor);
    }

    public function assertCanAccessPayment(?User $actor, SupplierPayment $payment): void
    {
        $this->assertCanReadSettlements($actor);
    }

    public function assertCanAccessBankAccounts(?User $actor): void
    {
        $this->assertCanReadSettlements($actor);
    }

    public function assertCanGenerateSettlements(?User $actor): void
    {
        $this->assertCanReadSettlements($actor);

        if ($actor === null || ! $actor->hasPermission(self::PERMISSION_GENERATE)) {
            throw new AccessDeniedHttpException(
                'Forbidden: You do not have permission to generate supplier settlement batches.'
            );
        }
    }

    public function assertCanLockBatch(?User $actor, SupplierSettlementBatch $batch): void
    {
        $this->assertCanAccessBatch($actor, $batch);

        if ($actor === null || ! $actor->hasPermission(self::PERMISSION_LOCK)) {
            throw new AccessDeniedHttpException(
                'Forbidden: You do not have permission to lock supplier settlement batches.'
            );
        }
    }

    public function assertCanPrepareBankExport(?User $actor, SupplierSettlementBatch $batch): void
    {
        $this->assertCanAccessBatch($actor, $batch);

        if ($actor === null || ! $actor->hasPermission(self::PERMISSION_PREPARE_BANK_EXPORT)) {
            throw new AccessDeniedHttpException(
                'Forbidden: You do not have permission to prepare supplier settlement bank exports.'
            );
        }
    }

    public function assertCanRecordPayment(
        ?User $actor,
        SupplierSettlementBatch $batch,
        Company $supplierCompany,
        SupplierSettlementInvoice $invoice,
    ): void {
        $this->assertCanAccessBatchSupplierInvoice($actor, $batch, $supplierCompany, $invoice);

        if ($actor === null || ! $actor->hasPermission(self::PERMISSION_RECORD_PAYMENT)) {
            throw new AccessDeniedHttpException(
                'Forbidden: You do not have permission to record supplier settlement payments.'
            );
        }
    }

    public function assertCanSettleBatch(?User $actor, SupplierSettlementBatch $batch): void
    {
        $this->assertCanAccessBatch($actor, $batch);

        if ($actor === null || ! $actor->hasPermission(self::PERMISSION_RECORD_PAYMENT)) {
            throw new AccessDeniedHttpException(
                'Forbidden: You do not have permission to record supplier settlement payments.'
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

    public function actorCanPrepareBankExport(?User $actor): bool
    {
        return $actor !== null
            && $actor->hasPermission(self::PERMISSION_VIEW)
            && $actor->hasPermission(self::PERMISSION_PREPARE_BANK_EXPORT);
    }

    public function actorCanRecordPayment(?User $actor): bool
    {
        return $actor !== null
            && $actor->hasPermission(self::PERMISSION_VIEW)
            && $actor->hasPermission(self::PERMISSION_RECORD_PAYMENT);
    }

    /**
     * Presentation helper: whether Lock should be offered for this batch state.
     * Server-side authorization remains mandatory even when this returns false.
     */
    public function batchEligibleForLockAction(SupplierSettlementBatch $batch): bool
    {
        return $batch->voided_at === null
            && $batch->status === SupplierSettlementBatch::STATUS_OPEN;
    }

    /**
     * Presentation helper: whether Prepare Bank Export should be offered.
     * Server-side authorization remains mandatory even when this returns false.
     */
    public function batchEligibleForPrepareBankExportAction(SupplierSettlementBatch $batch): bool
    {
        return $batch->voided_at === null
            && $batch->status === SupplierSettlementBatch::STATUS_LOCKED;
    }

    /**
     * Presentation helper: whether Record Payment should be offered for an invoice.
     * Server-side authorization and core payment rules remain mandatory.
     */
    public function invoiceEligibleForPaymentAction(
        SupplierSettlementBatch $batch,
        SupplierSettlementInvoice $invoice,
    ): bool {
        return $batch->voided_at === null
            && $batch->status === SupplierSettlementBatch::STATUS_LOCKED
            && (int) $invoice->batch_id === (int) $batch->id
            && $invoice->instruction_status === SupplierSettlementInvoice::INSTRUCTION_STATUS_ACTIVE
            && $invoice->payment_status === SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID
            && $invoice->effective_payment_id === null;
    }
}
