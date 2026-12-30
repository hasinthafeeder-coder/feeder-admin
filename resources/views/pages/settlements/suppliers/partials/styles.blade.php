<style>
    .supplier-settlement-ui .account-mask {
        font-size: 12px;
        font-weight: 600;
        color: var(--feeder-text-soft);
    }

    .supplier-settlement-ui .status-badge {
        display: inline-block;
        font-size: 12px;
        font-weight: 600;
        border-radius: 999px;
        padding: 0.2rem 0.65rem;
        color: var(--feeder-text);
        background: var(--feeder-chip-bg);
    }

    .supplier-settlement-ui .status-badge.is-open,
    .supplier-settlement-ui .status-badge.is-ready,
    .supplier-settlement-ui .status-badge.is-unpaid,
    .supplier-settlement-ui .status-badge.is-active {
        color: var(--feeder-tone-info);
        background: rgba(3, 105, 161, 0.1);
    }

    .supplier-settlement-ui .status-badge.is-locked {
        color: var(--feeder-tone-warning);
        background: rgba(180, 83, 9, 0.12);
    }

    .supplier-settlement-ui .status-badge.is-closed,
    .supplier-settlement-ui .status-badge.is-paid,
    .supplier-settlement-ui .status-badge.is-payment,
    .supplier-settlement-ui .status-badge.is-settled {
        color: var(--feeder-tone-success);
        background: rgba(21, 128, 61, 0.1);
    }

    .supplier-settlement-ui .status-badge.is-failed,
    .supplier-settlement-ui .status-badge.is-voided,
    .supplier-settlement-ui .status-badge.is-reversal {
        color: var(--feeder-tone-danger);
        background: rgba(185, 28, 28, 0.1);
    }

    .supplier-settlement-ui .status-badge.is-superseded,
    .supplier-settlement-ui .status-badge.is-not-tracked {
        color: var(--feeder-text-soft);
        background: rgba(100, 116, 139, 0.12);
    }

    .supplier-settlement-ui .detail-label {
        font-size: 12px;
        font-weight: 600;
        color: var(--feeder-text-soft);
        margin-bottom: 0.2rem;
    }

    .supplier-settlement-ui .detail-value {
        font-size: 14px;
        font-weight: 600;
        color: var(--feeder-text-strong);
    }

    .supplier-settlement-ui .role-chip {
        display: inline-block;
        font-size: 11px;
        font-weight: 700;
        letter-spacing: 0.03em;
        border-radius: 999px;
        padding: 0.15rem 0.55rem;
        color: var(--feeder-tone-teal);
        background: rgba(15, 118, 110, 0.1);
    }

    .supplier-settlement-ui .role-chip.is-beneficiary {
        color: var(--feeder-tone-violet);
        background: rgba(124, 58, 237, 0.1);
    }

    #adminSupplierSettlementBatchesPage #supplierSettlementBatchesTable {
        width: 100%;
        margin: 0;
        font-size: 12px;
    }

    #adminSupplierSettlementBatchesPage .default-table-area.table-contact-list .table-responsive #supplierSettlementBatchesTable thead th {
        font-size: 11px;
        font-weight: 650;
        letter-spacing: 0.02em;
        white-space: nowrap;
        padding: 0.45rem 0.5rem;
        vertical-align: middle;
    }

    #adminSupplierSettlementBatchesPage .default-table-area.table-contact-list .table-responsive #supplierSettlementBatchesTable tbody td {
        padding: 0.35rem 0.5rem;
        font-size: 12px;
        line-height: 1.25;
        white-space: nowrap;
        vertical-align: middle;
    }

    #adminSupplierSettlementBatchesPage #supplierSettlementBatchesTable .status-badge {
        font-size: 10px;
        font-weight: 700;
        letter-spacing: 0.02em;
        padding: 0.12rem 0.4rem;
        white-space: nowrap;
    }

    #adminSupplierSettlementBatchesPage #supplierSettlementBatchesTable .supplier-settlement-row-actions {
        display: inline-flex;
        flex-wrap: nowrap;
        align-items: center;
        justify-content: flex-end;
        gap: 0.25rem;
    }

    #adminSupplierSettlementBatchesPage #supplierSettlementBatchesTable .btn {
        font-size: 11px;
        line-height: 1.2;
        padding: 0.12rem 0.4rem;
        white-space: nowrap;
    }

    #adminSupplierSettlementBatchesPage #supplierSettlementBatchesTable .btn i {
        font-size: 12px;
        line-height: 1;
    }
</style>
