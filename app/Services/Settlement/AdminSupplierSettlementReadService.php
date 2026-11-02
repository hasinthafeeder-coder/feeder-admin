<?php

namespace App\Services\Settlement;

use Carbon\CarbonImmutable;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\CompanyBankAccount;
use Feeder\Core\Models\SupplierPayment;
use Feeder\Core\Models\SupplierSettlementAccountDesignation;
use Feeder\Core\Models\SupplierSettlementBankExport;
use Feeder\Core\Models\SupplierSettlementBatch;
use Feeder\Core\Models\SupplierSettlementInvoice;
use Feeder\Core\Models\SupplierSettlementInvoiceLine;
use Feeder\Core\Models\SupplierSettlementReturnedReference;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator as ConcreteLengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Read-only Admin presentation queries for Supplier Settlement screens.
 *
 * Settlement generation, locking, export, and payment-recording rules remain
 * exclusively in feeder-core settlement services. Admin records payments through
 * SupplierSettlementPaymentService; reversal remains out of Admin scope.
 *
 * Query scope: Admin actors with `settlements.suppliers.view` have global settlement read access.
 * There is no Admin market/company row filter in the established authorization model.
 * Resource graph integrity (export↔batch, supplier↔batch invoices) is enforced by
 * AdminSupplierSettlementAuthorizationService and loadBatchSupplierDetail().
 */
class AdminSupplierSettlementReadService
{
    public function paginateBatches(int $perPage = 20): LengthAwarePaginator
    {
        $paginator = SupplierSettlementBatch::query()
            ->with([
                'market',
                'bankExports' => fn ($query) => $query
                    ->where('status', SupplierSettlementBankExport::STATUS_READY)
                    ->whereNotNull('file_uuid')
                    ->whereNull('superseded_at')
                    ->orderByDesc('generated_at')
                    ->orderByDesc('id'),
                'invoices' => fn ($query) => $query->select([
                    'id',
                    'batch_id',
                    'supplier_company_id',
                    'currency_id',
                    'currency_code_snapshot',
                    'payable_total',
                    'transfer_fee_amount',
                    'transfer_fee_currency_code_snapshot',
                    'transfer_fee_status',
                    'net_payable',
                    'payment_status',
                    'instruction_status',
                    'voided_at',
                    'effective_payment_id',
                ]),
            ])
            ->orderByDesc('settlement_date')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        $paginator->getCollection()->transform(function (SupplierSettlementBatch $batch): SupplierSettlementBatch {
            $invoices = $batch->invoices ?? collect();
            $batch->setAttribute(
                'supplier_count',
                $invoices->pluck('supplier_company_id')->unique()->count()
            );
            // Currency-safe totals: never sum payable amounts across different invoice currencies.
            $batch->setAttribute(
                'payable_totals_by_currency',
                $this->payableTotalsByCurrency($invoices)
            );
            $batch->setAttribute(
                'currency_codes',
                $invoices->pluck('currency_code_snapshot')->filter()->unique()->sort()->values()->implode(', ')
            );
            $batch->setAttribute(
                'settled_column',
                $this->settledColumnState($batch)
            );

            return $batch;
        });

        return $paginator;
    }

    /**
     * Group invoice payable totals by persisted invoice currency_code_snapshot.
     *
     * Does not infer currency from market, supplier, or export. Does not combine
     * different currencies into one numeric total.
     *
     * @param  Collection<int, SupplierSettlementInvoice>  $invoices
     * @return list<array{currency: string, amount: float}>
     */
    public function payableTotalsByCurrency(Collection $invoices): array
    {
        return $invoices
            ->filter(static fn ($invoice): bool => filled($invoice->currency_code_snapshot))
            ->groupBy(static fn ($invoice): string => (string) $invoice->currency_code_snapshot)
            ->map(static fn (Collection $rows): float => round(
                $rows->sum(static fn ($invoice): float => (float) ($invoice->net_payable ?? $invoice->payable_total)),
                2
            ))
            ->sortKeys()
            ->map(static fn (float $amount, string $currency): array => [
                'currency' => $currency,
                'amount' => $amount,
            ])
            ->values()
            ->all();
    }

    /**
     * Presentation state for the Payment Batches "Settled" column.
     *
     * Source of truth: invoice payment ledger fields (payment_status +
     * effective_payment_id). LOCKED status, READY bank exports, and batch
     * closed_at are never treated as payment confirmation.
     *
     * @return array{
     *     mode: string,
     *     label: string,
     *     title: string,
     *     invoice_count: int,
     *     payable_totals_by_currency: list<array{currency: string, amount: float}>
     * }
     */
    public function settledColumnState(SupplierSettlementBatch $batch): array
    {
        $invoices = $batch->relationLoaded('invoices')
            ? ($batch->invoices ?? collect())
            : SupplierSettlementInvoice::query()
                ->where('batch_id', $batch->id)
                ->get([
                    'id',
                    'batch_id',
                    'supplier_company_id',
                    'currency_id',
                    'currency_code_snapshot',
                    'payable_total',
                    'transfer_fee_amount',
                    'transfer_fee_currency_code_snapshot',
                    'transfer_fee_status',
                    'net_payable',
                    'payment_status',
                    'instruction_status',
                    'voided_at',
                    'effective_payment_id',
                ]);

        $required = $this->settlementRequiredInvoices($invoices);

        if ($batch->voided_at !== null) {
            return [
                'mode' => 'ineligible',
                'label' => 'Voided',
                'title' => 'Batch was voided. Payment settlement is not available.',
                'invoice_count' => 0,
                'payable_totals_by_currency' => [],
            ];
        }

        if ($required->isEmpty()) {
            return [
                'mode' => 'ineligible',
                'label' => 'No payables',
                'title' => 'This batch has no positive non-voided supplier invoices to settle.',
                'invoice_count' => 0,
                'payable_totals_by_currency' => [],
            ];
        }

        if ($this->batchIsFullySettled($required)) {
            return [
                'mode' => 'settled',
                'label' => 'Settled',
                'title' => 'All required supplier invoices have an effective payment on the payment ledger.',
                'invoice_count' => $required->count(),
                'payable_totals_by_currency' => $this->payableTotalsByCurrency($required),
            ];
        }

        $unsettledRequired = $required
            ->filter(fn (SupplierSettlementInvoice $invoice): bool => ! $this->invoiceIsSettledOnLedger($invoice))
            ->values();
        $unpaidEligible = $this->unpaidEligibleSettlementInvoices($batch, $required);
        $unsettledTotals = $this->payableTotalsByCurrency($unsettledRequired);

        if ($batch->status !== SupplierSettlementBatch::STATUS_LOCKED) {
            return [
                'mode' => 'ineligible',
                'label' => 'Lock required',
                'title' => 'Only LOCKED payment batches may record supplier payments. Locking alone does not mark suppliers as paid.',
                'invoice_count' => $unsettledRequired->count(),
                'payable_totals_by_currency' => $unsettledTotals,
            ];
        }

        if ($unpaidEligible->isEmpty()
            || $unpaidEligible->count() !== $unsettledRequired->count()) {
            return [
                'mode' => 'ineligible',
                'label' => 'Not eligible',
                'title' => 'One or more unpaid invoices are not eligible for payment recording (ACTIVE instruction and market currency required).',
                'invoice_count' => $unsettledRequired->count(),
                'payable_totals_by_currency' => $unsettledTotals,
            ];
        }

        return [
            'mode' => 'settle',
            'label' => 'Settle',
            'title' => 'Record full payment for every unpaid eligible supplier invoice in this batch through the payment ledger.',
            'invoice_count' => $unpaidEligible->count(),
            'payable_totals_by_currency' => $this->payableTotalsByCurrency($unpaidEligible),
        ];
    }

    /**
     * Invoices that must be paid for the batch to be considered settled.
     *
     * Excludes voided invoices and non-positive payables. Does not use batch lock
     * or bank-export state.
     *
     * @param  Collection<int, SupplierSettlementInvoice>  $invoices
     * @return Collection<int, SupplierSettlementInvoice>
     */
    public function settlementRequiredInvoices(Collection $invoices): Collection
    {
        return $invoices
            ->filter(function (SupplierSettlementInvoice $invoice): bool {
                if ($invoice->voided_at !== null) {
                    return false;
                }

                if ($invoice->instruction_status === SupplierSettlementInvoice::INSTRUCTION_STATUS_VOIDED) {
                    return false;
                }

                return (float) ($invoice->net_payable ?? $invoice->payable_total) > 0;
            })
            ->values();
    }

    /**
     * @param  Collection<int, SupplierSettlementInvoice>  $requiredInvoices
     */
    public function batchIsFullySettled(Collection $requiredInvoices): bool
    {
        if ($requiredInvoices->isEmpty()) {
            return false;
        }

        return $requiredInvoices->every(
            fn (SupplierSettlementInvoice $invoice): bool => $this->invoiceIsSettledOnLedger($invoice)
        );
    }

    public function invoiceIsSettledOnLedger(SupplierSettlementInvoice $invoice): bool
    {
        return $invoice->payment_status === SupplierSettlementInvoice::PAYMENT_STATUS_PAID
            && $invoice->effective_payment_id !== null;
    }

    /**
     * Unpaid invoices that the existing payment-recording rules can accept.
     *
     * @param  Collection<int, SupplierSettlementInvoice>  $requiredInvoices
     * @return Collection<int, SupplierSettlementInvoice>
     */
    public function unpaidEligibleSettlementInvoices(
        SupplierSettlementBatch $batch,
        Collection $requiredInvoices,
    ): Collection {
        $marketCurrencyId = $batch->market?->currency_id !== null
            ? (int) $batch->market->currency_id
            : null;

        return $requiredInvoices
            ->filter(function (SupplierSettlementInvoice $invoice) use ($batch, $marketCurrencyId): bool {
                if ($this->invoiceIsSettledOnLedger($invoice)) {
                    return false;
                }

                if ($batch->voided_at !== null
                    || $batch->status !== SupplierSettlementBatch::STATUS_LOCKED) {
                    return false;
                }

                if ($invoice->instruction_status !== SupplierSettlementInvoice::INSTRUCTION_STATUS_ACTIVE) {
                    return false;
                }

                if ($invoice->payment_status !== SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID) {
                    return false;
                }

                if ($invoice->effective_payment_id !== null) {
                    return false;
                }

                if ($marketCurrencyId === null || (int) $invoice->currency_id !== $marketCurrencyId) {
                    return false;
                }

                return true;
            })
            ->values();
    }

    public function loadBatch(SupplierSettlementBatch $batch): SupplierSettlementBatch
    {
        return $batch->load([
            'market',
            'generatedByUser.profile',
            'lockedByUser.profile',
            'closedByUser.profile',
            'voidedByUser.profile',
            'invoices' => fn ($query) => $query
                ->withCount('payableLines')
                ->orderBy('invoice_number'),
            'invoices.currency',
            'invoices.supplierCompany',
            'invoices.payableLines' => fn ($query) => $query->orderBy('id'),
            'returnedReferences' => fn ($query) => $query->orderBy('id'),
            'returnedReferences.supplierCompany',
            'bankExports' => fn ($query) => $query->orderByDesc('generated_at'),
            'bankExports.exceptions',
        ]);
    }

    /**
     * Paginate supplier settlement invoices for one payment batch (supplier-wise summary).
     *
     * One row per persisted invoice. Generation groups by supplier_company_id + currency,
     * so multi-currency suppliers appear as separate invoice rows and are never combined.
     *
     * Counts come only from that invoice's payable lines (returned references excluded).
     * Amount is the persisted invoice net_payable (cash due after transfer fee).
     */
    public function paginateBatchSupplierInvoices(
        SupplierSettlementBatch $batch,
        int $perPage = 50,
    ): LengthAwarePaginator {
        return SupplierSettlementInvoice::query()
            ->where('batch_id', $batch->id)
            ->with(['supplierCompany', 'currency'])
            ->withCount([
                'payableLines',
                'payableLines as payable_order_count' => static function ($query): void {
                    $query->select(DB::raw('count(distinct supplier_settlement_invoice_lines.order_id)'));
                },
            ])
            ->orderBy('invoice_number')
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * Paginate payable order-item lines for one payment batch.
     *
     * Source of truth: supplier_settlement_invoice_lines joined to invoices
     * scoped by batch_id. Returned-reference rows and payment history are not joined.
     *
     * Retained for order-level consumers (e.g. supplier drill-down helpers); batch
     * details presentation uses paginateBatchSupplierInvoices().
     */
    public function paginateBatchPayableOrderLines(
        SupplierSettlementBatch $batch,
        int $perPage = 50,
    ): LengthAwarePaginator {
        $relations = [
            'invoice' => fn ($query) => $query->select([
                'id',
                'batch_id',
                'invoice_number',
                'supplier_company_id',
                'supplier_company_name_snapshot',
                'payment_status',
                'instruction_status',
            ]),
            'invoice.supplierCompany',
        ];

        // Order date is not snapshotted on invoice lines; load only when the orders table exists.
        if (Schema::hasTable('orders')) {
            $relations[] = 'order:id,created_at,confirmed_at';
        }

        return SupplierSettlementInvoiceLine::query()
            ->select('supplier_settlement_invoice_lines.*')
            ->join(
                'supplier_settlement_invoices',
                'supplier_settlement_invoices.id',
                '=',
                'supplier_settlement_invoice_lines.invoice_id'
            )
            ->where('supplier_settlement_invoices.batch_id', $batch->id)
            ->with($relations)
            ->orderBy('supplier_settlement_invoices.invoice_number')
            ->orderBy('supplier_settlement_invoice_lines.order_number_snapshot')
            ->orderBy('supplier_settlement_invoice_lines.id')
            ->paginate($perPage);
    }

    /**
     * Load invoices and order lines for one supplier inside one batch.
     *
     * Scope is enforced in the query (batch_id + supplier_company_id), not via URL trust alone.
     *
     * @return array{
     *     batch: SupplierSettlementBatch,
     *     supplierCompany: Company,
     *     invoices: Collection<int, SupplierSettlementInvoice>,
     *     returnedReferences: Collection<int, SupplierSettlementReturnedReference>
     * }
     */
    public function loadBatchSupplierDetail(SupplierSettlementBatch $batch, Company $supplierCompany): array
    {
        $invoices = SupplierSettlementInvoice::query()
            ->where('batch_id', $batch->id)
            ->where('supplier_company_id', $supplierCompany->id)
            ->with([
                'currency',
                'supplierCompany',
                'effectivePayment.confirmedByUser',
                'payableLines' => fn ($query) => $query->orderBy('id'),
            ])
            ->orderBy('invoice_number')
            ->get();

        if ($invoices->isEmpty()) {
            throw new NotFoundHttpException('No settlement invoices found for this supplier in the selected batch.');
        }

        $returnedReferences = SupplierSettlementReturnedReference::query()
            ->where('batch_id', $batch->id)
            ->where('supplier_company_id', $supplierCompany->id)
            ->orderBy('id')
            ->get();

        return [
            'batch' => $batch->loadMissing('market'),
            'supplierCompany' => $supplierCompany,
            'invoices' => $invoices,
            'returnedReferences' => $returnedReferences,
        ];
    }

    /**
     * Load one persisted settlement invoice for print/download presentation.
     *
     * Membership is enforced in the query (batch_id + supplier_company_id + invoice id),
     * not via URL trust alone. Payable lines are limited to this invoice only.
     * Returned references are never included as payable lines.
     *
     * @return array{
     *     batch: SupplierSettlementBatch,
     *     supplierCompany: Company,
     *     invoice: SupplierSettlementInvoice
     * }
     */
    public function loadBatchSupplierInvoice(
        SupplierSettlementBatch $batch,
        Company $supplierCompany,
        SupplierSettlementInvoice $invoice,
    ): array {
        $relations = [
            'currency',
            'supplierCompany',
            'payableLines' => fn ($query) => $query->orderBy('id'),
        ];

        // Order date is not snapshotted on invoice lines; load only when the orders table exists.
        if (Schema::hasTable('orders')) {
            $relations['payableLines.order'] = static fn ($query) => $query->select([
                'id',
                'created_at',
                'confirmed_at',
            ]);
        }

        $ownedInvoice = SupplierSettlementInvoice::query()
            ->whereKey($invoice->getKey())
            ->where('batch_id', $batch->id)
            ->where('supplier_company_id', $supplierCompany->id)
            ->with($relations)
            ->first();

        if ($ownedInvoice === null) {
            throw new NotFoundHttpException(
                'Settlement invoice not found for this supplier in the selected batch.'
            );
        }

        return [
            'batch' => $batch->loadMissing('market'),
            'supplierCompany' => $supplierCompany,
            'invoice' => $ownedInvoice,
        ];
    }

    /**
     * Whether an export record is eligible for workbook download presentation.
     *
     * Matches downloadBatchExport server rules aside from batch ownership
     * (ownership is enforced separately via findReadyExportForBatch).
     * READY means a bank-instruction workbook exists — not that payment occurred.
     */
    public function isExportEligibleForDownload(SupplierSettlementBankExport $export): bool
    {
        if ($export->status !== SupplierSettlementBankExport::STATUS_READY) {
            return false;
        }

        if ($export->superseded_at !== null) {
            return false;
        }

        return filled($export->file_uuid);
    }

    /**
     * READY export belonging to the given batch, or null.
     */
    public function findReadyExportForBatch(
        SupplierSettlementBatch $batch,
        SupplierSettlementBankExport $export,
    ): ?SupplierSettlementBankExport {
        if ((int) $export->batch_id !== (int) $batch->id) {
            return null;
        }

        if (! $this->isExportEligibleForDownload($export)) {
            return null;
        }

        return $export;
    }

    public function paginateAccountDesignations(int $perPage = 20): LengthAwarePaginator
    {
        return SupplierSettlementAccountDesignation::query()
            ->with(['company', 'currency', 'companyBankAccount', 'designatedByUser.profile'])
            ->orderByDesc('designated_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * @return Collection<int, CompanyBankAccount>
     */
    public function recentCompanyBankAccounts(int $limit = 10): Collection
    {
        return CompanyBankAccount::query()
            ->with('company')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    public function paginateBankExports(int $perPage = 20): LengthAwarePaginator
    {
        return SupplierSettlementBankExport::query()
            ->with(['batch', 'currency', 'generatedByUser.profile'])
            ->withCount(['exportLines', 'exceptions'])
            ->orderByDesc('generated_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    public function loadBankExport(SupplierSettlementBankExport $export): SupplierSettlementBankExport
    {
        return $export->load([
            'batch',
            'currency',
            'generatedByUser.profile',
            'exportLines.supplierCompany',
            'exceptions.supplierCompany',
        ]);
    }

    /**
     * Supplier companies available for the Admin payments filter.
     *
     * Admin settlement read scope is global for actors with settlements.suppliers.view.
     * Options are limited to companies that already appear on settlement invoices or
     * recorded payment ledger rows (not the full company directory).
     *
     * @return Collection<int, Company>
     */
    public function listPaymentFilterSuppliers(): Collection
    {
        return Company::query()
            ->where(function ($query): void {
                $query->whereIn(
                    'id',
                    SupplierSettlementInvoice::query()
                        ->select('supplier_company_id')
                        ->whereNotNull('supplier_company_id')
                )->orWhereIn(
                    'id',
                    SupplierPayment::query()
                        ->select('supplier_company_id')
                        ->whereNotNull('supplier_company_id')
                );
            })
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'uuid', 'name']);
    }

    /**
     * Normalize the supplier_company_id query filter for payment history.
     *
     * null = no filter (all authorized suppliers).
     * 0 = invalid / unauthorized supplier id (force empty result set).
     * positive int = filter to that settlement supplier.
     */
    public function normalizeSupplierCompanyFilter(mixed $raw): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if (! is_numeric($raw)) {
            return 0;
        }

        $id = (int) $raw;
        if ($id <= 0) {
            return 0;
        }

        $authorized = Company::query()
            ->whereKey($id)
            ->where(function ($query): void {
                $query->whereIn(
                    'id',
                    SupplierSettlementInvoice::query()
                        ->select('supplier_company_id')
                        ->whereNotNull('supplier_company_id')
                )->orWhereIn(
                    'id',
                    SupplierPayment::query()
                        ->select('supplier_company_id')
                        ->whereNotNull('supplier_company_id')
                );
            })
            ->exists();

        return $authorized ? $id : 0;
    }

    /**
     * Normalize an optional Y-m-d payment date filter.
     *
     * null / blank / invalid format → null (filter not applied).
     */
    public function normalizePaymentDateFilter(mixed $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if (! is_string($raw) && ! is_numeric($raw)) {
            return null;
        }

        $value = trim((string) $raw);
        if ($value === '' || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            $parsed = CarbonImmutable::createFromFormat('Y-m-d', $value, (string) config('app.timezone', 'UTC'));
        } catch (\Throwable) {
            return null;
        }

        if (! $parsed instanceof CarbonImmutable || $parsed->format('Y-m-d') !== $value) {
            return null;
        }

        return $value;
    }

    /**
     * Resolve supplier + payment-date filters for the Supplier Payments report.
     *
     * Date bounds use the recorded ledger timestamp `supplier_payments.confirmed_at`
     * in the application timezone. From includes the start of day; To includes the
     * entire end date. When From is later than To, the range is treated as invalid
     * and callers must return an empty authorized result set.
     *
     * @return array{
     *     supplier_company_id: int|null,
     *     payment_date_from: string|null,
     *     payment_date_to: string|null,
     *     date_range_invalid: bool
     * }
     */
    public function resolveSupplierPaymentReportFilters(
        mixed $supplierCompanyIdRaw,
        mixed $paymentDateFromRaw,
        mixed $paymentDateToRaw,
    ): array {
        $supplierCompanyId = $this->normalizeSupplierCompanyFilter($supplierCompanyIdRaw);
        $paymentDateFrom = $this->normalizePaymentDateFilter($paymentDateFromRaw);
        $paymentDateTo = $this->normalizePaymentDateFilter($paymentDateToRaw);

        $dateRangeInvalid = $paymentDateFrom !== null
            && $paymentDateTo !== null
            && $paymentDateFrom > $paymentDateTo;

        return [
            'supplier_company_id' => $supplierCompanyId,
            'payment_date_from' => $paymentDateFrom,
            'payment_date_to' => $paymentDateTo,
            'date_range_invalid' => $dateRangeInvalid,
        ];
    }

    public function paginatePayments(int $perPage = 20, ?int $supplierCompanyId = null): LengthAwarePaginator
    {
        $query = SupplierPayment::query()
            ->with([
                'supplierCompany:id,uuid,name',
                'currency',
                'invoice:id,batch_id,supplier_company_id,supplier_company_name_snapshot,invoice_number',
                'invoice.batch',
                'confirmedByUser.profile',
                'reversedPayment',
                'reversal',
            ]);

        $this->applySupplierCompanyFilter($query, $supplierCompanyId);

        return $query
            ->orderByDesc('confirmed_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    public function loadPayment(SupplierPayment $payment): SupplierPayment
    {
        return $payment->load([
            'supplierCompany:id,uuid,name',
            'currency',
            'invoice.batch.market',
            'invoice.payableLines' => static fn ($query) => $query->orderBy('id'),
            'confirmedByUser.profile',
            'bankExportLine',
            'reversedPayment.confirmedByUser.profile',
            'reversal.confirmedByUser.profile',
        ]);
    }

    /**
     * Canonical supplier company display name for payment reporting.
     *
     * Prefers the live companies.name relationship; falls back to the invoice
     * supplier_company_name_snapshot when the company row is missing or unnamed.
     */
    public function displayPaymentSupplierCompanyName(SupplierPayment $payment): string
    {
        return $this->displaySupplierCompanyName(
            $payment->supplierCompany,
            $payment->invoice?->supplier_company_name_snapshot
        );
    }

    /**
     * Resolve a supplier company name for Admin settlement reporting.
     *
     * Live company name is canonical. Snapshot covers missing/deleted relations.
     */
    public function displaySupplierCompanyName(?Company $company, ?string $nameSnapshot = null): string
    {
        $liveName = trim((string) ($company?->name ?? ''));
        if ($liveName !== '') {
            return $liveName;
        }

        $snapshot = trim((string) ($nameSnapshot ?? ''));

        return $snapshot !== '' ? $snapshot : '—';
    }

    /**
     * Resolve the selected payments-filter supplier company (authorized scope only).
     */
    public function findPaymentFilterSupplierCompany(?int $supplierCompanyId): ?Company
    {
        if ($supplierCompanyId === null || $supplierCompanyId <= 0) {
            return null;
        }

        return Company::query()
            ->whereKey($supplierCompanyId)
            ->where(function ($query): void {
                $query->whereIn(
                    'id',
                    SupplierSettlementInvoice::query()
                        ->select('supplier_company_id')
                        ->whereNotNull('supplier_company_id')
                )->orWhereIn(
                    'id',
                    SupplierPayment::query()
                        ->select('supplier_company_id')
                        ->whereNotNull('supplier_company_id')
                );
            })
            ->first(['id', 'uuid', 'name']);
    }

    /**
     * Ledger summary across all confirmed supplier payment records (page is not batch-scoped).
     *
     * Totals are grouped by currency via database aggregation — never derived from a
     * paginated breakdown page. REVERSAL rows are never counted as positive payments.
     * READY / FAILED / superseded bank exports are ignored. Deductions/adjustments are not stored.
     *
     * Outstanding / unpaid (per currency):
     * - Sum invoice net_payable (cash due after transfer fee) where payment_status = UNPAID.
     * - Exclude invoice-level voids: instruction_status = VOIDED or voided_at is set.
     * - Do not exclude merely because a batch is CLOSED or an export is superseded.
     * - Returned-reference rows are never invoices and are not queried.
     * - A valid effective PAYMENT with payment_status = PAID is not outstanding.
     * - A REVERSAL that clears effective_payment_id and returns payment_status to UNPAID
     *   restores the invoice net_payable into outstanding.
     *
     * @return array{
     *     scope_label: string,
     *     selected_supplier_company_name: string|null,
     *     payment_record_count: int,
     *     distinct_supplier_count: int,
     *     by_currency: list<array<string, mixed>>,
     *     deductions: string,
     *     adjustments: string
     * }
     */
    public function buildPaymentLedgerSummary(?int $supplierCompanyId = null): array
    {
        $ledgerQuery = SupplierPayment::query()
            ->select('currency_code_snapshot')
            ->selectRaw(
                'SUM(CASE WHEN entry_type = ? THEN amount ELSE 0 END) as total_payment_amount',
                [SupplierPayment::ENTRY_TYPE_PAYMENT]
            )
            ->selectRaw(
                'SUM(CASE WHEN entry_type = ? THEN amount ELSE 0 END) as total_reversal_amount',
                [SupplierPayment::ENTRY_TYPE_REVERSAL]
            )
            ->selectRaw('COUNT(*) as payment_record_count')
            ->selectRaw('COUNT(DISTINCT supplier_company_id) as distinct_supplier_count');

        $this->applySupplierCompanyFilter($ledgerQuery, $supplierCompanyId);

        $ledgerByCurrency = $ledgerQuery
            ->groupBy('currency_code_snapshot')
            ->get()
            ->keyBy(static fn ($row): string => (string) $row->currency_code_snapshot);

        $outstandingQuery = SupplierSettlementInvoice::query()
            ->select('currency_code_snapshot')
            ->selectRaw('SUM(net_payable) as outstanding_amount')
            ->where('payment_status', SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID)
            ->where('instruction_status', '!=', SupplierSettlementInvoice::INSTRUCTION_STATUS_VOIDED)
            ->whereNull('voided_at');

        $this->applySupplierCompanyFilter($outstandingQuery, $supplierCompanyId);

        $outstandingByCurrency = $outstandingQuery
            ->groupBy('currency_code_snapshot')
            ->pluck('outstanding_amount', 'currency_code_snapshot');

        $byCurrency = [];

        foreach ($ledgerByCurrency as $currency => $row) {
            $paymentAmount = (float) $row->total_payment_amount;
            $reversalAmount = (float) $row->total_reversal_amount;

            $byCurrency[] = [
                'currency' => (string) ($currency !== '' ? $currency : '—'),
                'total_payment_amount' => round($paymentAmount, 2),
                'net_paid_amount' => round($paymentAmount - $reversalAmount, 2),
                'outstanding_amount' => round((float) ($outstandingByCurrency[$currency] ?? 0), 2),
                'payment_record_count' => (int) $row->payment_record_count,
                'distinct_supplier_count' => (int) $row->distinct_supplier_count,
            ];
        }

        // Include currencies that have unpaid invoices but no ledger rows yet.
        foreach ($outstandingByCurrency as $currency => $amount) {
            $exists = collect($byCurrency)->contains(
                static fn (array $row): bool => $row['currency'] === (string) $currency
            );
            if (! $exists && (float) $amount > 0) {
                $byCurrency[] = [
                    'currency' => (string) $currency,
                    'total_payment_amount' => 0.0,
                    'net_paid_amount' => 0.0,
                    'outstanding_amount' => round((float) $amount, 2),
                    'payment_record_count' => 0,
                    'distinct_supplier_count' => 0,
                ];
            }
        }

        usort($byCurrency, static fn (array $a, array $b): int => strcmp($a['currency'], $b['currency']));

        $countQuery = SupplierPayment::query();
        $this->applySupplierCompanyFilter($countQuery, $supplierCompanyId);
        $distinctQuery = SupplierPayment::query()->whereNotNull('supplier_company_id');
        $this->applySupplierCompanyFilter($distinctQuery, $supplierCompanyId);

        $selectedSupplierCompanyName = null;
        if ($supplierCompanyId !== null && $supplierCompanyId > 0) {
            $selectedSupplier = $this->findPaymentFilterSupplierCompany($supplierCompanyId);
            $selectedSupplierCompanyName = $this->displaySupplierCompanyName($selectedSupplier);
            if ($selectedSupplierCompanyName === '—') {
                $selectedSupplierCompanyName = null;
            }
        }

        $scopeLabel = $supplierCompanyId === null
            ? 'All confirmed supplier payment ledger records (not batch-scoped)'
            : ($supplierCompanyId === 0
                ? 'No matching supplier company in authorized settlement scope'
                : (
                    $selectedSupplierCompanyName !== null
                        ? 'Confirmed supplier payment ledger records for '.$selectedSupplierCompanyName
                        : 'Confirmed supplier payment ledger records for the selected supplier company'
                ));

        return [
            'scope_label' => $scopeLabel,
            'selected_supplier_company_name' => $selectedSupplierCompanyName,
            'payment_record_count' => (int) $countQuery->count(),
            'distinct_supplier_count' => (int) $distinctQuery->distinct()->count('supplier_company_id'),
            'by_currency' => $byCurrency,
            'deductions' => 'Not tracked',
            'adjustments' => 'Not tracked',
        ];
    }

    /**
     * Paginate supplier-wise payment totals from recorded payment ledger rows.
     *
     * Source of truth: SupplierPayment ENTRY_TYPE_PAYMENT rows (not invoice payable totals).
     * One row per supplier_company_id + currency_code_snapshot. REVERSAL rows are excluded
     * from counts and totals. Unpaid invoices with no PAYMENT ledger rows never appear.
     * Optional filters (supplier company, payment date from/to) are applied to ledger rows
     * via confirmed_at before grouping. Sort: live/snapshot supplier company name, currency,
     * supplier_company_id. Uses page name `breakdown_page` for stable pagination links.
     *
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function paginateSupplierPaymentBreakdown(
        int $perPage = 20,
        ?int $page = null,
        ?int $supplierCompanyId = null,
        ?string $paymentDateFrom = null,
        ?string $paymentDateTo = null,
        bool $dateRangeInvalid = false,
    ): LengthAwarePaginator {
        $currentPage = $page ?? Paginator::resolveCurrentPage('breakdown_page');

        if ($dateRangeInvalid) {
            return (new ConcreteLengthAwarePaginator(
                collect(),
                0,
                $perPage,
                $currentPage,
                [
                    'path' => Paginator::resolveCurrentPath(),
                    'pageName' => 'breakdown_page',
                ]
            ))->withQueryString();
        }

        $groupedQuery = SupplierPayment::query()
            ->select('supplier_payments.supplier_company_id')
            ->selectRaw('supplier_payments.currency_code_snapshot as currency_code_snapshot')
            ->selectRaw('COUNT(*) as payment_count')
            ->selectRaw('SUM(supplier_payments.amount) as total_paid')
            ->selectRaw('MAX(supplier_payments.id) as latest_payment_id')
            ->leftJoin('companies', 'companies.id', '=', 'supplier_payments.supplier_company_id')
            ->where('supplier_payments.entry_type', SupplierPayment::ENTRY_TYPE_PAYMENT)
            ->whereNotNull('supplier_payments.supplier_company_id')
            ->groupBy(
                'supplier_payments.supplier_company_id',
                'supplier_payments.currency_code_snapshot',
                'companies.name'
            )
            ->orderByRaw(
                "COALESCE(NULLIF(TRIM(companies.name), ''), (".
                'SELECT ssi.supplier_company_name_snapshot '.
                'FROM supplier_settlement_invoices AS ssi '.
                'WHERE ssi.supplier_company_id = supplier_payments.supplier_company_id '.
                'AND ssi.supplier_company_name_snapshot IS NOT NULL '.
                "AND TRIM(ssi.supplier_company_name_snapshot) != '' ".
                'ORDER BY ssi.id DESC '.
                'LIMIT 1'.
                ')) ASC'
            )
            ->orderBy('supplier_payments.currency_code_snapshot')
            ->orderBy('supplier_payments.supplier_company_id');

        $this->applySupplierCompanyFilter(
            $groupedQuery,
            $supplierCompanyId,
            'supplier_payments.supplier_company_id'
        );
        $this->applyPaymentDateRangeFilter(
            $groupedQuery,
            $paymentDateFrom,
            $paymentDateTo,
            'supplier_payments.confirmed_at'
        );

        $total = (int) DB::query()
            ->fromSub($groupedQuery->clone()->reorder()->toBase(), 'supplier_payment_groups')
            ->count();

        $groupRows = $groupedQuery
            ->clone()
            ->forPage($currentPage, $perPage)
            ->get();

        $mapped = $this->mapSupplierPaymentBreakdownGroups($groupRows);

        return (new ConcreteLengthAwarePaginator(
            $mapped,
            $total,
            $perPage,
            $currentPage,
            [
                'path' => Paginator::resolveCurrentPath(),
                'pageName' => 'breakdown_page',
            ]
        ))->withQueryString();
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function applyPaymentDateRangeFilter(
        $query,
        ?string $paymentDateFrom,
        ?string $paymentDateTo,
        string $column = 'confirmed_at',
    ): void {
        $timezone = (string) config('app.timezone', 'UTC');

        if ($paymentDateFrom !== null) {
            $from = CarbonImmutable::createFromFormat('Y-m-d', $paymentDateFrom, $timezone)
                ->startOfDay();
            $query->where($column, '>=', $from);
        }

        if ($paymentDateTo !== null) {
            $to = CarbonImmutable::createFromFormat('Y-m-d', $paymentDateTo, $timezone)
                ->endOfDay();
            $query->where($column, '<=', $to);
        }
    }

    /**
     * @param  Collection<int, object>  $groupRows
     * @return Collection<int, array<string, mixed>>
     */
    private function mapSupplierPaymentBreakdownGroups(Collection $groupRows): Collection
    {
        if ($groupRows->isEmpty()) {
            return collect();
        }

        $companyIds = $groupRows
            ->pluck('supplier_company_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $companies = Company::query()
            ->whereIn('id', $companyIds)
            ->get(['id', 'name'])
            ->keyBy('id');

        $nameSnapshots = SupplierSettlementInvoice::query()
            ->select(['supplier_company_id', 'supplier_company_name_snapshot'])
            ->whereIn('supplier_company_id', $companyIds)
            ->whereNotNull('supplier_company_name_snapshot')
            ->where('supplier_company_name_snapshot', '!=', '')
            ->orderByDesc('id')
            ->get()
            ->unique('supplier_company_id')
            ->keyBy('supplier_company_id');

        $latestPaymentIds = $groupRows
            ->pluck('latest_payment_id')
            ->filter()
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $latestPayments = $latestPaymentIds === []
            ? collect()
            : SupplierPayment::query()
                ->whereIn('id', $latestPaymentIds)
                ->get(['id', 'uuid'])
                ->keyBy('id');

        return $groupRows
            ->map(function (object $row) use ($companies, $nameSnapshots, $latestPayments): array {
                $supplierCompanyId = (int) $row->supplier_company_id;
                $company = $companies->get($supplierCompanyId);
                $snapshot = $nameSnapshots->get($supplierCompanyId)?->supplier_company_name_snapshot;
                $supplierCompanyName = $this->displaySupplierCompanyName($company, $snapshot);
                $latestPaymentId = (int) ($row->latest_payment_id ?? 0);
                $primaryPaymentUuid = $latestPaymentId > 0
                    ? ($latestPayments->get($latestPaymentId)?->uuid)
                    : null;

                return [
                    'supplier_company_name' => $supplierCompanyName,
                    // Retained for existing callers/tests; identical to supplier_company_name.
                    'supplier_name' => $supplierCompanyName,
                    'supplier_company_id' => $supplierCompanyId,
                    'currency' => (string) ($row->currency_code_snapshot !== '' && $row->currency_code_snapshot !== null
                        ? $row->currency_code_snapshot
                        : '—'),
                    'payment_count' => (int) $row->payment_count,
                    'total_paid' => round((float) $row->total_paid, 2),
                    'primary_payment_uuid' => $primaryPaymentUuid,
                ];
            })
            ->values();
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function applySupplierCompanyFilter($query, ?int $supplierCompanyId, string $column = 'supplier_company_id'): void
    {
        if ($supplierCompanyId === null) {
            return;
        }

        if ($supplierCompanyId === 0) {
            $query->whereRaw('0 = 1');

            return;
        }

        $query->where($column, $supplierCompanyId);
    }

    public function maskAccountNumber(?string $accountNumber): string
    {
        $digits = preg_replace('/\D+/', '', (string) $accountNumber) ?? '';

        if ($digits === '') {
            return '—';
        }

        if (strlen($digits) <= 4) {
            return str_repeat('•', strlen($digits));
        }

        return str_repeat('•', max(4, strlen($digits) - 4)).substr($digits, -4);
    }

    public function displayActor(?object $user): string
    {
        if ($user === null) {
            return '—';
        }

        $name = trim(($user->profile?->first_name ?? '').' '.($user->profile?->last_name ?? ''));

        return $name !== '' ? $name : ($user->email ?? $user->phone ?? 'User #'.$user->id);
    }
}
