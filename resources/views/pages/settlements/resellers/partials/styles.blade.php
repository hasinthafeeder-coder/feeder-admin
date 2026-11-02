<style>
    .reseller-settlement-ui .account-mask {
        font-size: 12px;
        font-weight: 600;
        color: #64748b;
    }

    .reseller-settlement-ui .status-badge {
        display: inline-block;
        font-size: 12px;
        font-weight: 600;
        border-radius: 999px;
        padding: 0.2rem 0.65rem;
        color: #334155;
        background: rgba(15, 23, 42, 0.08);
    }

    .reseller-settlement-ui .status-badge.is-open,
    .reseller-settlement-ui .status-badge.is-ready,
    .reseller-settlement-ui .status-badge.is-unpaid,
    .reseller-settlement-ui .status-badge.is-active {
        color: #0369a1;
        background: rgba(3, 105, 161, 0.1);
    }

    .reseller-settlement-ui .status-badge.is-locked,
    .reseller-settlement-ui .status-badge.is-partially_paid,
    .reseller-settlement-ui .status-badge.is-partial {
        color: #b45309;
        background: rgba(180, 83, 9, 0.12);
    }

    .reseller-settlement-ui .status-badge.is-closed,
    .reseller-settlement-ui .status-badge.is-paid,
    .reseller-settlement-ui .status-badge.is-payment,
    .reseller-settlement-ui .status-badge.is-settled {
        color: #15803d;
        background: rgba(21, 128, 61, 0.1);
    }

    .reseller-settlement-ui .status-badge.is-failed,
    .reseller-settlement-ui .status-badge.is-voided,
    .reseller-settlement-ui .status-badge.is-reversal,
    .reseller-settlement-ui .status-badge.is-unsettled {
        color: #b91c1c;
        background: rgba(185, 28, 28, 0.1);
    }

    .reseller-settlement-ui .status-badge.is-superseded,
    .reseller-settlement-ui .status-badge.is-not-tracked {
        color: #64748b;
        background: rgba(100, 116, 139, 0.12);
    }

    .reseller-settlement-ui .detail-label {
        font-size: 12px;
        font-weight: 600;
        color: #64748b;
        margin-bottom: 0.2rem;
    }

    .reseller-settlement-ui .detail-value {
        font-size: 14px;
        font-weight: 600;
        color: #0f172a;
    }

    .reseller-settlement-ui .role-chip {
        display: inline-block;
        font-size: 11px;
        font-weight: 700;
        letter-spacing: 0.03em;
        border-radius: 999px;
        padding: 0.15rem 0.55rem;
        color: #0f766e;
        background: rgba(15, 118, 110, 0.1);
    }

    .reseller-settlement-ui .role-chip.is-beneficiary {
        color: #7c3aed;
        background: rgba(124, 58, 237, 0.1);
    }

    #adminResellerSettlementBatchesPage #resellerSettlementBatchesTable .reseller-settlement-row-actions {
        display: inline-flex;
        flex-wrap: nowrap;
        align-items: center;
        justify-content: flex-end;
        gap: 0.25rem;
        white-space: nowrap;
    }

    #adminResellerSettlementBatchesPage #resellerSettlementBatchesTable .reseller-settlement-row-actions .btn {
        white-space: nowrap;
    }

    .reseller-settlement-ui .reseller-settlement-batch-filter-row {
        display: flex;
        flex-wrap: wrap;
        gap: 0.45rem;
    }

    .reseller-settlement-ui .reseller-settlement-batch-filter-row .filter-chip {
        display: inline-flex;
        align-items: center;
        gap: 0.4rem;
        border: 1px solid rgba(15, 23, 42, 0.1);
        background: #f8fafc;
        color: #334155;
        border-radius: 999px;
        padding: 0.35rem 0.85rem;
        font-size: 13px;
        font-weight: 600;
        line-height: 1.2;
        text-decoration: none;
    }

    .reseller-settlement-ui .reseller-settlement-batch-filter-row .filter-chip .tab-count {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 1.35rem;
        height: 1.35rem;
        padding: 0 0.35rem;
        border-radius: 999px;
        background: rgba(15, 23, 42, 0.08);
        font-size: 11px;
    }

    .reseller-settlement-ui .reseller-settlement-batch-filter-row .filter-chip.is-active {
        background: #ef4923;
        border-color: #ef4923;
        color: #fff;
    }

    .reseller-settlement-ui .reseller-settlement-batch-filter-row .filter-chip.is-active .tab-count {
        background: rgba(255, 255, 255, 0.22);
        color: #fff;
    }
</style>
