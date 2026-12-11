<style>
    .courier-badge {
        display: inline-flex;
        align-items: center;
        gap: 0.3rem;
        font-size: 12px;
        font-weight: 600;
        line-height: 1.25;
        padding: 0.3rem 0.65rem;
        border-radius: 6px;
        border: 1px solid transparent;
        white-space: nowrap;
        letter-spacing: 0.01em;
    }

    .courier-badge-lg {
        font-size: 13px;
        padding: 0.4rem 0.85rem;
    }

    /* Assigned Courier Service */
    .courier-badge-service {
        background-color: #eef2ff !important;
        color: #1e3a8a !important;
        border-color: rgba(30, 58, 138, 0.18) !important;
    }

    /* Account Active / Inactive */
    .courier-badge-active {
        background-color: #dcfce7 !important;
        color: #166534 !important;
        border-color: rgba(22, 101, 52, 0.18) !important;
    }

    .courier-badge-inactive {
        background-color: #fee2e2 !important;
        color: #991b1b !important;
        border-color: rgba(153, 27, 27, 0.18) !important;
    }

    /* Ticket Statuses */
    .courier-badge.courier-status-open {
        background-color: #e0f2fe !important;
        color: #075985 !important;
        border-color: rgba(7, 89, 133, 0.2) !important;
    }

    .courier-badge.courier-status-in-progress {
        background-color: #ede9fe !important;
        color: #5b21b6 !important;
        border-color: rgba(91, 33, 182, 0.2) !important;
    }

    .courier-badge.courier-status-awaiting-reseller {
        background-color: #fef3c7 !important;
        color: #92400e !important;
        border-color: rgba(146, 64, 14, 0.22) !important;
    }

    .courier-badge.courier-status-reopened {
        background-color: #fee2e2 !important;
        color: #991b1b !important;
        border-color: rgba(153, 27, 27, 0.2) !important;
    }

    .courier-badge.courier-status-resolved {
        background-color: #dcfce7 !important;
        color: #166534 !important;
        border-color: rgba(22, 101, 52, 0.2) !important;
    }

    /* Metadata / Outcome / Role / Comment Type / Admin Closure */
    .courier-badge-neutral {
        background-color: #f1f5f9 !important;
        color: #334155 !important;
        border-color: rgba(51, 65, 85, 0.16) !important;
    }

    .courier-badge-type {
        background-color: #e0f2fe !important;
        color: #075985 !important;
        border-color: rgba(7, 89, 133, 0.18) !important;
    }

    .courier-badge-admin {
        background-color: #1e293b !important;
        color: #ffffff !important;
        border-color: #1e293b !important;
    }

    /* Dark theme support */
    [data-theme="dark"] .courier-badge-service,
    [data-bs-theme="dark"] .courier-badge-service {
        background-color: rgba(59, 130, 246, 0.2) !important;
        color: #bfdbfe !important;
        border-color: rgba(147, 197, 253, 0.28) !important;
    }

    [data-theme="dark"] .courier-badge-active,
    [data-bs-theme="dark"] .courier-badge-active,
    [data-theme="dark"] .courier-badge.courier-status-resolved,
    [data-bs-theme="dark"] .courier-badge.courier-status-resolved {
        background-color: rgba(34, 197, 94, 0.2) !important;
        color: #bbf7d0 !important;
        border-color: rgba(134, 239, 172, 0.28) !important;
    }

    [data-theme="dark"] .courier-badge-inactive,
    [data-bs-theme="dark"] .courier-badge-inactive,
    [data-theme="dark"] .courier-badge.courier-status-reopened,
    [data-bs-theme="dark"] .courier-badge.courier-status-reopened {
        background-color: rgba(239, 68, 68, 0.22) !important;
        color: #fecaca !important;
        border-color: rgba(252, 165, 165, 0.3) !important;
    }

    [data-theme="dark"] .courier-badge.courier-status-open,
    [data-bs-theme="dark"] .courier-badge.courier-status-open,
    [data-theme="dark"] .courier-badge-type,
    [data-bs-theme="dark"] .courier-badge-type {
        background-color: rgba(14, 165, 233, 0.22) !important;
        color: #bae6fd !important;
        border-color: rgba(125, 211, 252, 0.3) !important;
    }

    [data-theme="dark"] .courier-badge.courier-status-in-progress,
    [data-bs-theme="dark"] .courier-badge.courier-status-in-progress {
        background-color: rgba(139, 92, 246, 0.24) !important;
        color: #ddd6fe !important;
        border-color: rgba(196, 181, 253, 0.3) !important;
    }

    [data-theme="dark"] .courier-badge.courier-status-awaiting-reseller,
    [data-bs-theme="dark"] .courier-badge.courier-status-awaiting-reseller {
        background-color: rgba(245, 158, 11, 0.22) !important;
        color: #fde68a !important;
        border-color: rgba(252, 211, 77, 0.3) !important;
    }

    [data-theme="dark"] .courier-badge-neutral,
    [data-bs-theme="dark"] .courier-badge-neutral {
        background-color: rgba(148, 163, 184, 0.2) !important;
        color: #e2e8f0 !important;
        border-color: rgba(203, 213, 225, 0.24) !important;
    }

    [data-theme="dark"] .courier-badge-admin,
    [data-bs-theme="dark"] .courier-badge-admin {
        background-color: #e2e8f0 !important;
        color: #0f172a !important;
        border-color: #e2e8f0 !important;
    }
</style>
