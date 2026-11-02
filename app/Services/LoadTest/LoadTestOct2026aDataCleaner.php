<?php

namespace App\Services\LoadTest;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Guarded purge of the audited LOADTEST:oct2026a graph only.
 *
 * Dry-run is the default entry point. Execution revalidates every target by
 * explicit markers and relationships, refuses mixed/ambiguous graphs, and
 * never deletes supplier batch 1, invoice 1, or supplier payment id 1.
 * SETTLETEST, ORD-*, MANSETTLE, unmarked, and shared catalog/supplier rows
 * are preserved.
 */
final class LoadTestOct2026aDataCleaner
{
    public const RUN_ID = 'oct2026a';

    public const MARKER_PREFIX = 'LOADTEST:oct2026a:';

    public const USER_EMAIL_LIKE = 'loadtest.oct2026a.%@example.test';

    public const COMPANY_NAME_LIKE = 'LOADTEST oct2026a %';

    public const PROTECTED_SUPPLIER_BATCH_ID = 1;

    public const PROTECTED_SUPPLIER_INVOICE_ID = 1;

    public const PROTECTED_SUPPLIER_PAYMENT_ID = 1;

    private const DELETE_CHUNK = 500;

    public function __construct(
        private readonly LoadTestEnvironmentGuard $environment,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function inspect(): array
    {
        $this->environment->assertPreviewAllowed();

        return $this->buildPlan();
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(string $databaseFlag): array
    {
        $this->environment->assertCanExecute($databaseFlag);
        $plan = $this->buildPlan();
        if ($plan['blocked']) {
            throw new RuntimeException(
                'Refusing to delete LOADTEST:oct2026a. '
                .implode(' ', array_map(
                    static fn (array $row): string => trim(($row['record'] ?? 'record').' '.($row['id'] ?? '').': '.($row['reason'] ?? '')),
                    $plan['protections']
                ))
            );
        }

        DB::transaction(function () use ($plan): void {
            $this->purge($plan);
            $remaining = $this->markerOrderIds();
            if ($remaining !== []) {
                throw new RuntimeException(
                    'Cleanup stopped because '.count($remaining).' LOADTEST:oct2026a order(s) remain after purge.'
                );
            }
        });

        return $plan;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPlan(): array
    {
        if (! Schema::hasTable('orders') || ! Schema::hasColumn('orders', 'legacy_order_number')) {
            return $this->blockedPlan([[
                'record' => 'orders',
                'id' => null,
                'reason' => 'orders.legacy_order_number is not available. Cleanup cannot prove the run marker.',
            ]]);
        }

        $orderIds = $this->markerOrderIds();
        $protections = [];
        $exclusions = $this->baseExclusions($orderIds);

        $supplier = $this->classifySupplierSettlements($orderIds);
        $protections = array_merge($protections, $supplier['protections']);
        $exclusions = array_merge($exclusions, $supplier['exclusions']);

        $reseller = $this->classifyResellerSettlements($orderIds);
        $protections = array_merge($protections, $reseller['protections']);
        $exclusions = array_merge($exclusions, $reseller['exclusions']);

        $imports = $this->classifyCourierImports($orderIds);
        $protections = array_merge($protections, $imports['protections']);
        $exclusions = array_merge($exclusions, $imports['exclusions']);

        $finance = $this->classifyFinance($orderIds, $supplier['invoice_ids'], $reseller['invoice_ids']);
        $protections = array_merge($protections, $finance['protections']);
        $exclusions = array_merge($exclusions, $finance['exclusions']);

        $participants = $this->classifyParticipants($orderIds);
        $protections = array_merge($protections, $participants['protections']);
        $exclusions = array_merge($exclusions, $participants['exclusions']);

        $blocked = $protections !== [];
        $counts = $blocked
            ? $this->emptyCounts()
            : $this->collectCounts(
                $orderIds,
                $supplier,
                $reseller,
                $imports,
                $finance,
                $participants
            );

        return [
            'run_id' => self::RUN_ID,
            'marker_prefix' => self::MARKER_PREFIX,
            'blocked' => $blocked,
            'protections' => $protections,
            'exclusions' => $exclusions,
            'counts' => $counts,
            'order_ids' => $blocked ? [] : $orderIds,
            'supplier' => $blocked ? $this->emptySettlementSlice() : $supplier,
            'reseller' => $blocked ? $this->emptySettlementSlice() : $reseller,
            'imports' => $blocked ? ['import_ids' => [], 'row_ids' => [], 'application_ids' => [], 'protections' => [], 'exclusions' => []] : $imports,
            'finance' => $blocked ? $this->emptyFinanceSlice() : $finance,
            'participants' => $blocked ? $this->emptyParticipantSlice() : $participants,
        ];
    }

    /**
     * @return list<int>
     */
    private function markerOrderIds(): array
    {
        if (! Schema::hasTable('orders') || ! Schema::hasColumn('orders', 'legacy_order_number')) {
            return [];
        }

        return DB::table('orders')
            ->where('legacy_order_number', 'like', $this->likePrefix())
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    private function likePrefix(): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], self::MARKER_PREFIX).'%';
    }

    /**
     * @param  list<int>  $orderIds
     * @return array<string, mixed>
     */
    private function baseExclusions(array $orderIds): array
    {
        $exclusions = [
            [
                'record' => 'supplier_settlement_batches',
                'id' => self::PROTECTED_SUPPLIER_BATCH_ID,
                'reason' => 'Protected supplier batch id 1 is never deleted.',
            ],
            [
                'record' => 'supplier_settlement_invoices',
                'id' => self::PROTECTED_SUPPLIER_INVOICE_ID,
                'reason' => 'Protected supplier invoice id 1 is never deleted.',
            ],
            [
                'record' => 'supplier_payments',
                'id' => self::PROTECTED_SUPPLIER_PAYMENT_ID,
                'reason' => 'Protected supplier payment id 1 is never deleted.',
            ],
            [
                'record' => 'MANSETTLE',
                'id' => null,
                'reason' => 'MANSETTLE data is out of scope for this cleanup.',
            ],
        ];

        if (Schema::hasTable('orders') && Schema::hasColumn('orders', 'legacy_order_number')) {
            $exclusions[] = [
                'record' => 'orders',
                'id' => null,
                'reason' => 'Preserving SETTLETEST orders: '.$this->countWhereLike('SETTLETEST:%').'.',
            ];
            $exclusions[] = [
                'record' => 'orders',
                'id' => null,
                'reason' => 'Preserving ORD-2026-* orders: '.$this->countWhereLike('ORD-2026-%').'.',
            ];
            $exclusions[] = [
                'record' => 'orders',
                'id' => null,
                'reason' => 'Preserving unmarked/null-legacy orders: '.$this->countUnmarkedOrders().'.',
            ];
        }

        $exclusions[] = [
            'record' => 'catalog_and_shared_accounts',
            'id' => null,
            'reason' => 'Shared suppliers, products, variants, courier configuration, and non-LOADTEST accounts are preserved. Scoped LOADTEST orders: '.count($orderIds).'.',
        ];

        return $exclusions;
    }

    private function countWhereLike(string $pattern): int
    {
        return (int) DB::table('orders')->where('legacy_order_number', 'like', $pattern)->count();
    }

    private function countUnmarkedOrders(): int
    {
        return (int) DB::table('orders')
            ->where(function ($query): void {
                $query->whereNull('legacy_order_number')
                    ->orWhere(function ($inner): void {
                        $inner->where('legacy_order_number', 'not like', 'LOADTEST:%')
                            ->where('legacy_order_number', 'not like', 'SETTLETEST:%')
                            ->where('legacy_order_number', 'not like', 'ORD-2026-%');
                    });
            })
            ->count();
    }

    /**
     * @param  list<int>  $orderIds
     * @return array<string, mixed>
     */
    private function classifySupplierSettlements(array $orderIds): array
    {
        $empty = $this->emptySettlementSlice();
        if ($orderIds === [] || ! Schema::hasTable('supplier_settlement_invoice_lines')) {
            return $empty;
        }

        $protections = [];
        $exclusions = [];
        $lineOrderIds = $this->pluckIntsForMarkerOrders('supplier_settlement_invoice_lines', 'order_id');
        $invoiceIds = $this->pluckIntsForMarkerOrders('supplier_settlement_invoice_lines', 'invoice_id');

        $batchIds = [];
        $paymentIds = [];
        $bankExportIds = [];

        foreach ($invoiceIds as $invoiceId) {
            if ($invoiceId === self::PROTECTED_SUPPLIER_INVOICE_ID) {
                $protections[] = $this->reason(
                    'supplier_settlement_invoices',
                    $invoiceId,
                    'LOADTEST orders unexpectedly reference protected invoice id 1.'
                );

                continue;
            }

            $invoice = Schema::hasTable('supplier_settlement_invoices')
                ? DB::table('supplier_settlement_invoices')->where('id', $invoiceId)->first()
                : null;
            if ($invoice === null) {
                $protections[] = $this->reason('supplier_settlement_invoices', $invoiceId, 'Invoice header is missing.');

                continue;
            }

            $batchId = (int) $invoice->batch_id;
            if ($batchId === self::PROTECTED_SUPPLIER_BATCH_ID) {
                $protections[] = $this->reason(
                    'supplier_settlement_batches',
                    $batchId,
                    'LOADTEST orders unexpectedly reference protected supplier batch id 1.'
                );

                continue;
            }

            $foreign = $this->countNonMarkerOrders('supplier_settlement_invoice_lines', 'invoice_id', $invoiceId);
            if ($foreign > 0) {
                $protections[] = $this->reason(
                    'supplier_settlement_invoices',
                    $invoiceId,
                    'Invoice mixes LOADTEST:oct2026a orders with non-target orders.'
                );

                continue;
            }

            $batchIds[] = $batchId;

            if (Schema::hasTable('supplier_payments')) {
                $payments = DB::table('supplier_payments')->where('invoice_id', $invoiceId)->pluck('id');
                foreach ($payments as $paymentId) {
                    $paymentId = (int) $paymentId;
                    if ($paymentId === self::PROTECTED_SUPPLIER_PAYMENT_ID) {
                        $protections[] = $this->reason(
                            'supplier_payments',
                            $paymentId,
                            'Protected payment id 1 is linked to a LOADTEST invoice graph.'
                        );

                        continue;
                    }
                    $paymentIds[] = $paymentId;
                }
            }
        }

        $batchIds = array_values(array_unique($batchIds));
        foreach ($batchIds as $batchId) {
            if ($batchId === self::PROTECTED_SUPPLIER_BATCH_ID) {
                $protections[] = $this->reason(
                    'supplier_settlement_batches',
                    $batchId,
                    'Protected supplier batch id 1 cannot be deleted.'
                );

                continue;
            }

            if (! Schema::hasTable('supplier_settlement_invoices')) {
                continue;
            }

            $foreignInvoices = DB::table('supplier_settlement_invoices')
                ->where('batch_id', $batchId)
                ->whereNotIn('id', $invoiceIds === [] ? [0] : $invoiceIds)
                ->pluck('id');
            foreach ($foreignInvoices as $foreignInvoiceId) {
                $foreignInvoiceId = (int) $foreignInvoiceId;
                $foreignLines = $this->countNonMarkerOrders('supplier_settlement_invoice_lines', 'invoice_id', $foreignInvoiceId);
                if ($foreignLines > 0 || $foreignInvoiceId === self::PROTECTED_SUPPLIER_INVOICE_ID) {
                    $protections[] = $this->reason(
                        'supplier_settlement_batches',
                        $batchId,
                        'Batch contains non-LOADTEST or protected invoices.'
                    );
                } else {
                    $invoiceIds[] = $foreignInvoiceId;
                }
            }

            if (Schema::hasTable('supplier_settlement_returned_references')) {
                $foreignReturns = $this->countNonMarkerOrders('supplier_settlement_returned_references', 'batch_id', $batchId);
                if ($foreignReturns > 0) {
                    $protections[] = $this->reason(
                        'supplier_settlement_batches',
                        $batchId,
                        'Batch has returned references outside LOADTEST:oct2026a.'
                    );
                }
            }

            if (Schema::hasTable('supplier_settlement_bank_exports')) {
                $exports = DB::table('supplier_settlement_bank_exports')->where('batch_id', $batchId)->pluck('id');
                foreach ($exports as $exportId) {
                    $bankExportIds[] = (int) $exportId;
                }
            }
        }

        $exclusions[] = [
            'record' => 'supplier_settlement_batches',
            'id' => self::PROTECTED_SUPPLIER_BATCH_ID,
            'reason' => 'Excluded from deletable supplier batches.',
        ];

        return [
            'invoice_ids' => array_values(array_unique(array_map('intval', $invoiceIds))),
            'batch_ids' => array_values(array_unique(array_map('intval', $batchIds))),
            'payment_ids' => array_values(array_unique(array_map('intval', $paymentIds))),
            'bank_export_ids' => array_values(array_unique(array_map('intval', $bankExportIds))),
            'line_order_count' => count($lineOrderIds),
            'protections' => $protections,
            'exclusions' => $exclusions,
        ];
    }

    /**
     * @param  list<int>  $orderIds
     * @return array<string, mixed>
     */
    private function classifyResellerSettlements(array $orderIds): array
    {
        $empty = $this->emptySettlementSlice();
        if ($orderIds === []) {
            return $empty;
        }

        $protections = [];
        $exclusions = [];
        $invoiceIds = [];
        $batchIds = [];
        $paymentIds = [];

        if (Schema::hasTable('reseller_settlement_invoice_lines')) {
            $invoiceIds = $this->pluckIntsForMarkerOrders('reseller_settlement_invoice_lines', 'invoice_id');

            foreach ($invoiceIds as $invoiceId) {
                $invoice = Schema::hasTable('reseller_settlement_invoices')
                    ? DB::table('reseller_settlement_invoices')->where('id', $invoiceId)->first()
                    : null;
                if ($invoice === null) {
                    $protections[] = $this->reason('reseller_settlement_invoices', $invoiceId, 'Invoice header is missing.');

                    continue;
                }

                $foreign = $this->countNonMarkerOrders('reseller_settlement_invoice_lines', 'invoice_id', $invoiceId);
                if ($foreign > 0) {
                    $protections[] = $this->reason(
                        'reseller_settlement_invoices',
                        $invoiceId,
                        'Invoice mixes LOADTEST:oct2026a orders with non-target orders.'
                    );

                    continue;
                }

                $batchIds[] = (int) $invoice->batch_id;

                if (Schema::hasTable('reseller_payments')) {
                    foreach (DB::table('reseller_payments')->where('invoice_id', $invoiceId)->pluck('id') as $paymentId) {
                        $paymentIds[] = (int) $paymentId;
                    }
                }
            }
        }

        if (Schema::hasTable('reseller_settlement_deduction_lines')) {
            $deductionBatches = $this->pluckIntsForMarkerOrders('reseller_settlement_deduction_lines', 'batch_id');
            foreach ($deductionBatches as $batchId) {
                $foreign = $this->countNonMarkerOrders('reseller_settlement_deduction_lines', 'batch_id', $batchId);
                if ($foreign > 0) {
                    $protections[] = $this->reason(
                        'reseller_settlement_batches',
                        $batchId,
                        'Deduction batch mixes LOADTEST:oct2026a orders with non-target orders.'
                    );
                } else {
                    $batchIds[] = $batchId;
                }
            }
        }

        if (Schema::hasTable('reseller_settlement_review_items')) {
            $reviewBatches = $this->pluckIntsForMarkerOrders('reseller_settlement_review_items', 'batch_id');
            foreach ($reviewBatches as $batchId) {
                $foreign = $this->countNonMarkerOrders('reseller_settlement_review_items', 'batch_id', $batchId);
                if ($foreign > 0) {
                    $protections[] = $this->reason(
                        'reseller_settlement_batches',
                        $batchId,
                        'Review batch mixes LOADTEST:oct2026a orders with non-target orders.'
                    );
                } else {
                    $batchIds[] = $batchId;
                }
            }
        }

        $batchIds = array_values(array_unique($batchIds));
        foreach ($batchIds as $batchId) {
            if (! Schema::hasTable('reseller_settlement_invoices')) {
                continue;
            }

            $extraInvoices = DB::table('reseller_settlement_invoices')
                ->where('batch_id', $batchId)
                ->whereNotIn('id', $invoiceIds === [] ? [0] : $invoiceIds)
                ->pluck('id');
            foreach ($extraInvoices as $extraInvoiceId) {
                $extraInvoiceId = (int) $extraInvoiceId;
                $foreign = Schema::hasTable('reseller_settlement_invoice_lines')
                    ? $this->countNonMarkerOrders('reseller_settlement_invoice_lines', 'invoice_id', $extraInvoiceId)
                    : 0;
                if ($foreign > 0) {
                    $protections[] = $this->reason(
                        'reseller_settlement_batches',
                        $batchId,
                        'Batch contains invoices with non-LOADTEST orders.'
                    );
                } else {
                    $invoiceIds[] = $extraInvoiceId;
                }
            }
        }

        return [
            'invoice_ids' => array_values(array_unique(array_map('intval', $invoiceIds))),
            'batch_ids' => $batchIds,
            'payment_ids' => array_values(array_unique(array_map('intval', $paymentIds))),
            'bank_export_ids' => [],
            'line_order_count' => 0,
            'protections' => $protections,
            'exclusions' => $exclusions,
        ];
    }

    /**
     * @param  list<int>  $orderIds
     * @return array<string, mixed>
     */
    private function classifyCourierImports(array $orderIds): array
    {
        $result = [
            'import_ids' => [],
            'row_ids' => [],
            'application_ids' => [],
            'protections' => [],
            'exclusions' => [],
        ];

        if ($orderIds === []) {
            return $result;
        }

        if (Schema::hasTable('courier_remittance_applications')) {
            $result['application_ids'] = $this->pluckIntsForMarkerOrders('courier_remittance_applications', 'id');
        }

        if (! Schema::hasTable('courier_receipt_import_rows')
            || ! Schema::hasColumn('courier_receipt_import_rows', 'matched_order_id')
        ) {
            return $result;
        }

        $importIds = DB::table('courier_receipt_import_rows')
            ->whereIn('matched_order_id', function ($query): void {
                $query->select('id')
                    ->from('orders')
                    ->where('legacy_order_number', 'like', $this->likePrefix());
            })
            ->pluck('courier_receipt_import_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        foreach ($importIds as $importId) {
            $foreign = (int) DB::table('courier_receipt_import_rows')
                ->where('courier_receipt_import_id', $importId)
                ->whereNotNull('matched_order_id')
                ->whereNotIn('matched_order_id', function ($query): void {
                    $query->select('id')
                        ->from('orders')
                        ->where('legacy_order_number', 'like', $this->likePrefix());
                })
                ->count();
            if ($foreign > 0) {
                $result['protections'][] = $this->reason(
                    'courier_receipt_imports',
                    $importId,
                    'Courier import mixes LOADTEST:oct2026a matches with non-target orders.'
                );

                continue;
            }

            $result['import_ids'][] = $importId;
            $rowIds = DB::table('courier_receipt_import_rows')
                ->where('courier_receipt_import_id', $importId)
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
            $result['row_ids'] = array_merge($result['row_ids'], $rowIds);
        }

        $result['import_ids'] = array_values(array_unique($result['import_ids']));
        $result['row_ids'] = array_values(array_unique($result['row_ids']));

        return $result;
    }

    /**
     * @param  list<int>  $orderIds
     * @param  list<int>  $supplierInvoiceIds
     * @param  list<int>  $resellerInvoiceIds
     * @return array<string, mixed>
     */
    private function classifyFinance(array $orderIds, array $supplierInvoiceIds, array $resellerInvoiceIds): array
    {
        $result = $this->emptyFinanceSlice();
        if (! Schema::hasTable('financial_summary_contributions')) {
            return $result;
        }

        $contributionIds = [];
        $summaryIds = [];
        $cycleIds = [];

        if ($orderIds !== []) {
            $orderContributions = DB::table('financial_summary_contributions')
                ->whereIn('order_id', function ($orders): void {
                    $orders->select('id')
                        ->from('orders')
                        ->where('legacy_order_number', 'like', $this->likePrefix());
                })
                ->get(['id', 'daily_summary_id', 'payment_cycle_id']);
            foreach ($orderContributions as $row) {
                $contributionIds[] = (int) $row->id;
                $summaryIds[] = (int) $row->daily_summary_id;
                $cycleIds[] = (int) $row->payment_cycle_id;
            }
        }

        $nullOrderRows = DB::table('financial_summary_contributions')
            ->whereNull('order_id')
            ->get(['id', 'daily_summary_id', 'payment_cycle_id', 'source_type', 'source_id']);

        foreach ($nullOrderRows as $row) {
            $sourceType = (string) $row->source_type;
            $sourceId = (int) $row->source_id;
            $owned = false;

            if ($sourceType === 'supplier_settlement_invoice' && in_array($sourceId, $supplierInvoiceIds, true)) {
                $owned = true;
            } elseif ($sourceType === 'reseller_settlement_invoice' && in_array($sourceId, $resellerInvoiceIds, true)) {
                $owned = true;
            } elseif ($sourceType === 'supplier_payment'
                && Schema::hasTable('supplier_payments')
                && $sourceId !== self::PROTECTED_SUPPLIER_PAYMENT_ID
            ) {
                $invoiceId = (int) (DB::table('supplier_payments')->where('id', $sourceId)->value('invoice_id') ?? 0);
                $owned = in_array($invoiceId, $supplierInvoiceIds, true);
            } elseif ($sourceType === 'reseller_payment' && Schema::hasTable('reseller_payments')) {
                $invoiceId = (int) (DB::table('reseller_payments')->where('id', $sourceId)->value('invoice_id') ?? 0);
                $owned = in_array($invoiceId, $resellerInvoiceIds, true);
            }

            if (! $owned) {
                $result['protections'][] = $this->reason(
                    'financial_summary_contributions',
                    (int) $row->id,
                    'Null-order contribution source '.$sourceType.'#'.$sourceId.' is not proven LOADTEST-only.'
                );

                continue;
            }

            $contributionIds[] = (int) $row->id;
            $summaryIds[] = (int) $row->daily_summary_id;
            $cycleIds[] = (int) $row->payment_cycle_id;
        }

        $summaryIds = array_values(array_unique($summaryIds));
        foreach ($summaryIds as $summaryId) {
            if (! Schema::hasTable('financial_daily_summaries')) {
                continue;
            }

            $foreign = (int) DB::table('financial_summary_contributions')
                ->where('daily_summary_id', $summaryId)
                ->whereNotIn('id', $contributionIds === [] ? [0] : $contributionIds)
                ->count();
            if ($foreign > 0) {
                $result['protections'][] = $this->reason(
                    'financial_daily_summaries',
                    $summaryId,
                    'Daily summary mixes LOADTEST contributions with other sources.'
                );
            }
        }

        $cycleIds = array_values(array_unique($cycleIds));
        if (Schema::hasTable('financial_payment_cycles')) {
            $emptyOpen = DB::table('financial_payment_cycles')
                ->where('status', 'OPEN')
                ->whereNull('supplier_batch_id')
                ->whereNull('reseller_batch_id')
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
            foreach ($emptyOpen as $cycleId) {
                $contribCount = (int) DB::table('financial_summary_contributions')
                    ->where('payment_cycle_id', $cycleId)
                    ->count();
                $summaryCount = Schema::hasTable('financial_daily_summaries')
                    ? (int) DB::table('financial_daily_summaries')->where('payment_cycle_id', $cycleId)->count()
                    : 0;
                if ($contribCount === 0 && $summaryCount === 0) {
                    $cycleIds[] = $cycleId;
                }
            }
        }

        foreach (array_values(array_unique($cycleIds)) as $cycleId) {
            $foreign = (int) DB::table('financial_summary_contributions')
                ->where('payment_cycle_id', $cycleId)
                ->whereNotIn('id', $contributionIds === [] ? [0] : $contributionIds)
                ->count();
            if ($foreign > 0) {
                $result['protections'][] = $this->reason(
                    'financial_payment_cycles',
                    $cycleId,
                    'Payment cycle mixes LOADTEST contributions with other sources.'
                );
            }
        }

        $result['contribution_ids'] = array_values(array_unique($contributionIds));
        $result['summary_ids'] = $summaryIds;
        $result['cycle_ids'] = array_values(array_unique($cycleIds));

        return $result;
    }

    /**
     * @param  list<int>  $orderIds
     * @return array<string, mixed>
     */
    private function classifyParticipants(array $orderIds): array
    {
        $result = $this->emptyParticipantSlice();

        if (Schema::hasTable('orders') && Schema::hasColumn('orders', 'customer_id') && $orderIds !== []) {
            $sharedCustomers = DB::table('orders as marker_orders')
                ->join('orders as other_orders', 'other_orders.customer_id', '=', 'marker_orders.customer_id')
                ->where('marker_orders.legacy_order_number', 'like', $this->likePrefix())
                ->whereNotNull('marker_orders.customer_id')
                ->where(function ($query): void {
                    $query->whereNull('other_orders.legacy_order_number')
                        ->orWhere('other_orders.legacy_order_number', 'not like', $this->likePrefix());
                })
                ->distinct()
                ->pluck('marker_orders.customer_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            foreach ($sharedCustomers as $customerId) {
                $result['protections'][] = $this->reason(
                    'customers',
                    $customerId,
                    'Customer is shared with non-LOADTEST:oct2026a orders.'
                );
            }

            $customerIds = DB::table('orders')
                ->where('legacy_order_number', 'like', $this->likePrefix())
                ->whereNotNull('customer_id')
                ->distinct()
                ->pluck('customer_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            foreach ($customerIds as $customerId) {
                if (in_array($customerId, $sharedCustomers, true)) {
                    continue;
                }
                $result['customer_ids'][] = $customerId;
            }
        }

        if (Schema::hasTable('users') && Schema::hasColumn('users', 'email')) {
            $users = DB::table('users')
                ->where('email', 'like', 'loadtest.oct2026a.%')
                ->where('email', 'like', '%@example.test')
                ->get(['id', 'email', 'company_id']);

            foreach ($users as $user) {
                $userId = (int) $user->id;
                $email = strtolower((string) $user->email);
                if (! str_starts_with($email, 'loadtest.oct2026a.') || ! str_ends_with($email, '@example.test')) {
                    $result['protections'][] = $this->reason('users', $userId, 'User email is not an explicit LOADTEST:oct2026a marker.');

                    continue;
                }

                if ($this->userReferencedOutside($userId, $orderIds)) {
                    $result['protections'][] = $this->reason(
                        'users',
                        $userId,
                        'LOADTEST user is still referenced by non-target orders.'
                    );

                    continue;
                }

                $result['user_ids'][] = $userId;
                $companyId = (int) ($user->company_id ?? 0);
                if ($companyId > 0) {
                    $companyName = Schema::hasTable('companies') && Schema::hasColumn('companies', 'name')
                        ? (string) (DB::table('companies')->where('id', $companyId)->value('name') ?? '')
                        : '';
                    if ($companyName !== '' && ! str_starts_with($companyName, 'LOADTEST oct2026a ')) {
                        $result['protections'][] = $this->reason(
                            'companies',
                            $companyId,
                            'Company name "'.$companyName.'" is not an explicit LOADTEST oct2026a marker.'
                        );

                        continue;
                    }
                    $result['company_ids'][] = $companyId;
                }
            }
        }

        $result['user_ids'] = array_values(array_unique($result['user_ids']));
        $result['company_ids'] = array_values(array_unique($result['company_ids']));
        $result['customer_ids'] = array_values(array_unique($result['customer_ids']));

        return $result;
    }

    /**
     * @param  list<int>  $orderIds
     */
    private function userReferencedOutside(int $userId, array $orderIds): bool
    {
        if (! Schema::hasTable('orders')) {
            return true;
        }

        $query = DB::table('orders')->where(function ($builder) use ($userId): void {
            if (Schema::hasColumn('orders', 'reseller_id')) {
                $builder->orWhere('reseller_id', $userId);
            }
            if (Schema::hasColumn('orders', 'supplier_id')) {
                $builder->orWhere('supplier_id', $userId);
            }
        });
        if ($orderIds !== []) {
            $query->whereNotIn('id', $orderIds);
        }

        return $query->exists();
    }

    /**
     * @param  list<int>  $orderIds
     * @param  array<string, mixed>  $supplier
     * @param  array<string, mixed>  $reseller
     * @param  array<string, mixed>  $imports
     * @param  array<string, mixed>  $finance
     * @param  array<string, mixed>  $participants
     * @return array<string, int>
     */
    private function collectCounts(
        array $orderIds,
        array $supplier,
        array $reseller,
        array $imports,
        array $finance,
        array $participants
    ): array {
        $counts = $this->emptyCounts();
        $counts['orders'] = count($orderIds);
        $counts['order_items'] = $this->countForMarkerOrders('order_items', 'order_id');
        $counts['order_addresses'] = $this->countForMarkerOrders('order_addresses', 'order_id');
        $counts['order_status_histories'] = $this->countForMarkerOrders('order_status_histories', 'order_id');
        $counts['order_comments'] = $this->countForMarkerOrders('order_comments', 'order_id');
        $counts['order_payment_submissions'] = $this->countForMarkerOrders('order_payment_submissions', 'order_id');
        $counts['order_cca_assignments'] = $this->countForMarkerOrders('order_cca_assignments', 'order_id');
        $counts['shipments'] = $this->countForMarkerOrders('shipments', 'order_id');
        $counts['shipment_events'] = $this->countThroughMarkerParent('shipment_events', 'shipment_id', 'shipments', 'id', 'order_id');
        $counts['order_fulfillments'] = $this->countForMarkerOrders('order_fulfillments', 'order_id');
        $fulfillmentItemColumn = Schema::hasTable('order_fulfillment_items')
            ? (Schema::hasColumn('order_fulfillment_items', 'order_fulfillment_id') ? 'order_fulfillment_id' : 'fulfillment_id')
            : 'order_fulfillment_id';
        $fulfillmentEventColumn = Schema::hasTable('order_fulfillment_events')
            ? (Schema::hasColumn('order_fulfillment_events', 'order_fulfillment_id') ? 'order_fulfillment_id' : 'fulfillment_id')
            : 'order_fulfillment_id';
        $counts['order_fulfillment_items'] = $this->countThroughMarkerParent(
            'order_fulfillment_items',
            $fulfillmentItemColumn,
            'order_fulfillments',
            'id',
            'order_id'
        );
        $counts['order_fulfillment_events'] = $this->countThroughMarkerParent(
            'order_fulfillment_events',
            $fulfillmentEventColumn,
            'order_fulfillments',
            'id',
            'order_id'
        );
        $counts['stock_reservations'] = $this->countForMarkerOrders('stock_reservations', 'order_id');
        $counts['stock_consumptions'] = $this->countForMarkerOrders('stock_consumptions', 'order_id');
        $counts['stock_restorations'] = $this->countForMarkerOrders('stock_restorations', 'order_id');
        $counts['courier_remittance_applications'] = count($imports['application_ids']);
        $counts['courier_receipt_import_rows'] = count($imports['row_ids']);
        $counts['courier_receipt_imports'] = count($imports['import_ids']);
        $counts['reseller_earning_obligations'] = $this->countForMarkerOrders('reseller_earning_obligations', 'order_id');
        $counts['reseller_debt_obligations'] = $this->countForMarkerOrders('reseller_debt_obligations', 'order_id');
        $counts['reseller_settlement_invoice_lines'] = $this->countForMarkerOrders('reseller_settlement_invoice_lines', 'order_id');
        $counts['reseller_settlement_deduction_lines'] = $this->countForMarkerOrders('reseller_settlement_deduction_lines', 'order_id');
        $counts['reseller_settlement_review_items'] = $this->countForMarkerOrders('reseller_settlement_review_items', 'order_id');
        $counts['reseller_settlement_debt_allocations'] = $this->countForMarkerOrders('reseller_settlement_debt_allocations', 'order_id');
        $counts['reseller_settlement_invoices'] = count($reseller['invoice_ids']);
        $counts['reseller_settlement_batches'] = count($reseller['batch_ids']);
        $counts['reseller_payments'] = count($reseller['payment_ids']);
        $counts['supplier_settlement_invoice_lines'] = $this->countForMarkerOrders('supplier_settlement_invoice_lines', 'order_id');
        $counts['supplier_settlement_returned_references'] = $this->countForMarkerOrders('supplier_settlement_returned_references', 'order_id');
        $counts['supplier_settlement_invoices'] = count($supplier['invoice_ids']);
        $counts['supplier_settlement_batches'] = count($supplier['batch_ids']);
        $counts['supplier_payments'] = count($supplier['payment_ids']);
        $counts['supplier_settlement_bank_exports'] = count($supplier['bank_export_ids']);
        $counts['financial_summary_contributions'] = count($finance['contribution_ids']);
        $counts['financial_daily_summaries'] = count($finance['summary_ids']);
        $counts['financial_payment_cycles'] = count($finance['cycle_ids']);
        $counts['customers'] = count($participants['customer_ids']);
        $counts['customer_phones'] = $this->countWhereIn('customer_phones', 'customer_id', $participants['customer_ids']);
        $counts['users'] = count($participants['user_ids']);
        $counts['companies'] = count($participants['company_ids']);
        $counts['referral_relationships'] = 0;
        if (Schema::hasTable('referral_relationships') && $participants['user_ids'] !== []) {
            $counts['referral_relationships'] = (int) DB::table('referral_relationships')
                ->where(function ($query) use ($participants): void {
                    $query->whereIn('parent_user_id', $participants['user_ids'])
                        ->orWhereIn('child_user_id', $participants['user_ids']);
                })
                ->count();
        }

        return $counts;
    }

    private function countForMarkerOrders(string $table, string $column): int
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return 0;
        }

        return (int) DB::table($table)
            ->whereIn($column, function ($query): void {
                $query->select('id')
                    ->from('orders')
                    ->where('legacy_order_number', 'like', $this->likePrefix());
            })
            ->count();
    }

    private function countThroughMarkerParent(
        string $table,
        string $column,
        string $parentTable,
        string $parentIdColumn,
        string $parentOrderColumn
    ): int {
        if (! Schema::hasTable($table)
            || ! Schema::hasColumn($table, $column)
            || ! Schema::hasTable($parentTable)
            || ! Schema::hasColumn($parentTable, $parentIdColumn)
            || ! Schema::hasColumn($parentTable, $parentOrderColumn)
        ) {
            return 0;
        }

        return (int) DB::table($table)
            ->whereIn($column, function ($query) use ($parentTable, $parentIdColumn, $parentOrderColumn): void {
                $query->select($parentIdColumn)
                    ->from($parentTable)
                    ->whereIn($parentOrderColumn, function ($orders): void {
                        $orders->select('id')
                            ->from('orders')
                            ->where('legacy_order_number', 'like', $this->likePrefix());
                    });
            })
            ->count();
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function purge(array $plan): void
    {
        $orderIds = $plan['order_ids'];
        $supplier = $plan['supplier'];
        $reseller = $plan['reseller'];
        $imports = $plan['imports'];
        $finance = $plan['finance'];
        $participants = $plan['participants'];

        $this->assertProtectedIdsAbsent($supplier);

        $this->deleteChunked('financial_summary_contributions', 'id', $finance['contribution_ids']);
        $this->deleteChunked('financial_daily_summaries', 'id', $finance['summary_ids']);
        $this->deleteChunked('financial_payment_cycles', 'id', $finance['cycle_ids']);

        $this->nullEffectivePayments($supplier['invoice_ids'], 'supplier_settlement_invoices');
        $this->nullEffectivePayments($reseller['invoice_ids'], 'reseller_settlement_invoices');
        $this->nullSupplierPaymentExportLines($supplier['payment_ids']);

        $this->deleteBankExports($supplier['bank_export_ids']);
        $this->deleteChunked('reseller_payments', 'id', $reseller['payment_ids']);
        $this->deleteSupplierPayments($supplier['payment_ids']);

        $this->deleteChunked('reseller_settlement_debt_allocations', 'order_id', $orderIds);
        $this->deleteChunked('reseller_settlement_review_items', 'order_id', $orderIds);
        $this->deleteChunked('reseller_settlement_deduction_lines', 'order_id', $orderIds);
        $this->deleteChunked('reseller_settlement_invoice_lines', 'order_id', $orderIds);
        $this->deleteChunked('reseller_settlement_invoices', 'id', $reseller['invoice_ids']);
        $this->deleteChunked('reseller_settlement_batches', 'id', $reseller['batch_ids']);

        $this->deleteChunked('supplier_settlement_returned_references', 'order_id', $orderIds);
        $this->deleteChunked('supplier_settlement_invoice_lines', 'order_id', $orderIds);
        $this->deleteChunked('supplier_settlement_invoices', 'id', $supplier['invoice_ids']);
        $this->deleteSupplierBatches($supplier['batch_ids']);

        $this->deleteChunked('reseller_earning_obligations', 'order_id', $orderIds);
        $this->deleteChunked('reseller_debt_obligations', 'order_id', $orderIds);

        if (Schema::hasTable('introducer_bonus_lines')) {
            $this->deleteChunked('introducer_bonus_lines', 'order_id', $orderIds);
        }

        $this->deleteChunked('courier_remittance_applications', 'id', $imports['application_ids']);
        $this->deleteChunked('courier_receipt_import_rows', 'id', $imports['row_ids']);
        $this->deleteChunked('courier_receipt_imports', 'id', $imports['import_ids']);

        $shipmentIds = $this->idsWhereIn('shipments', 'id', 'order_id', $orderIds);
        $fulfillmentIds = $this->idsWhereIn('order_fulfillments', 'id', 'order_id', $orderIds);
        $fulfillmentItemColumn = Schema::hasTable('order_fulfillment_items')
            ? (Schema::hasColumn('order_fulfillment_items', 'order_fulfillment_id') ? 'order_fulfillment_id' : 'fulfillment_id')
            : 'order_fulfillment_id';
        $fulfillmentEventColumn = Schema::hasTable('order_fulfillment_events')
            ? (Schema::hasColumn('order_fulfillment_events', 'order_fulfillment_id') ? 'order_fulfillment_id' : 'fulfillment_id')
            : 'order_fulfillment_id';

        $this->deleteChunked('order_fulfillment_events', $fulfillmentEventColumn, $fulfillmentIds);
        $this->deleteChunked('order_fulfillment_items', $fulfillmentItemColumn, $fulfillmentIds);
        $this->deleteChunked('shipment_events', 'shipment_id', $shipmentIds);
        $this->deleteChunked('stock_restorations', 'order_id', $orderIds);
        $this->deleteChunked('stock_consumptions', 'order_id', $orderIds);
        $this->deleteChunked('stock_reservations', 'order_id', $orderIds);
        $this->deleteChunked('order_fulfillments', 'order_id', $orderIds);
        $this->deleteChunked('shipments', 'order_id', $orderIds);
        $this->deleteChunked('order_comments', 'order_id', $orderIds);
        $this->deleteChunked('order_payment_submissions', 'order_id', $orderIds);
        $this->deleteChunked('order_status_histories', 'order_id', $orderIds);
        $this->deleteChunked('order_addresses', 'order_id', $orderIds);
        $this->deleteChunked('order_cca_assignments', 'order_id', $orderIds);
        $this->deleteChunked('order_items', 'order_id', $orderIds);

        $deleted = 0;
        foreach (array_chunk($orderIds, self::DELETE_CHUNK) as $chunk) {
            $deleted += DB::table('orders')
                ->whereIn('id', $chunk)
                ->where('legacy_order_number', 'like', $this->likePrefix())
                ->where('legacy_order_number', 'not like', 'SETTLETEST%')
                ->delete();
        }
        if ($deleted !== count($orderIds)) {
            throw new RuntimeException('Cleanup stopped because an order lost its LOADTEST:oct2026a marker during deletion.');
        }

        $this->deleteChunked('customer_phones', 'customer_id', $participants['customer_ids']);
        $this->deleteChunked('customers', 'id', $participants['customer_ids']);
        $this->deleteParticipants($participants);
    }

    /**
     * @param  array<string, mixed>  $supplier
     */
    private function assertProtectedIdsAbsent(array $supplier): void
    {
        if (in_array(self::PROTECTED_SUPPLIER_BATCH_ID, $supplier['batch_ids'], true)
            || in_array(self::PROTECTED_SUPPLIER_INVOICE_ID, $supplier['invoice_ids'], true)
            || in_array(self::PROTECTED_SUPPLIER_PAYMENT_ID, $supplier['payment_ids'], true)
        ) {
            throw new RuntimeException('Refusing to delete protected supplier batch 1, invoice 1, or payment id 1.');
        }
    }

    /**
     * @param  list<int>  $invoiceIds
     */
    private function nullEffectivePayments(array $invoiceIds, string $table): void
    {
        if ($invoiceIds === [] || ! Schema::hasTable($table) || ! Schema::hasColumn($table, 'effective_payment_id')) {
            return;
        }

        foreach (array_chunk($invoiceIds, self::DELETE_CHUNK) as $chunk) {
            $query = DB::table($table)->whereIn('id', $chunk);
            if ($table === 'supplier_settlement_invoices') {
                $query->where('id', '!=', self::PROTECTED_SUPPLIER_INVOICE_ID)
                    ->where('batch_id', '!=', self::PROTECTED_SUPPLIER_BATCH_ID);
            }
            $query->update(['effective_payment_id' => null]);
        }
    }

    /**
     * @param  list<int>  $paymentIds
     */
    private function nullSupplierPaymentExportLines(array $paymentIds): void
    {
        if ($paymentIds === []
            || ! Schema::hasTable('supplier_payments')
            || ! Schema::hasColumn('supplier_payments', 'bank_export_line_id')
        ) {
            return;
        }

        foreach (array_chunk($paymentIds, self::DELETE_CHUNK) as $chunk) {
            DB::table('supplier_payments')
                ->whereIn('id', $chunk)
                ->where('id', '!=', self::PROTECTED_SUPPLIER_PAYMENT_ID)
                ->update(['bank_export_line_id' => null]);
        }
    }

    /**
     * @param  list<int>  $exportIds
     */
    private function deleteBankExports(array $exportIds): void
    {
        if ($exportIds === []) {
            return;
        }

        $this->deleteChunked('supplier_settlement_bank_export_exceptions', 'bank_export_id', $exportIds);
        $this->deleteChunked('supplier_settlement_bank_export_lines', 'bank_export_id', $exportIds);
        $this->deleteChunked('supplier_settlement_bank_exports', 'id', $exportIds);
    }

    /**
     * @param  list<int>  $paymentIds
     */
    private function deleteSupplierPayments(array $paymentIds): void
    {
        if ($paymentIds === [] || ! Schema::hasTable('supplier_payments')) {
            return;
        }

        foreach (array_chunk($paymentIds, self::DELETE_CHUNK) as $chunk) {
            DB::table('supplier_payments')
                ->whereIn('id', $chunk)
                ->where('id', '!=', self::PROTECTED_SUPPLIER_PAYMENT_ID)
                ->delete();
        }
    }

    /**
     * @param  list<int>  $batchIds
     */
    private function deleteSupplierBatches(array $batchIds): void
    {
        if ($batchIds === [] || ! Schema::hasTable('supplier_settlement_batches')) {
            return;
        }

        foreach (array_chunk($batchIds, self::DELETE_CHUNK) as $chunk) {
            DB::table('supplier_settlement_batches')
                ->whereIn('id', $chunk)
                ->where('id', '!=', self::PROTECTED_SUPPLIER_BATCH_ID)
                ->delete();
        }
    }

    /**
     * @param  array<string, mixed>  $participants
     */
    private function deleteParticipants(array $participants): void
    {
        $userIds = $participants['user_ids'];
        $companyIds = $participants['company_ids'];

        if ($userIds !== []) {
            $this->deleteChunked('introducer_bonus_events', 'subject_user_id', $userIds);
            $this->deleteChunked('reseller_supplier_assignments', 'reseller_id', $userIds);
            $this->deleteChunked('referral_relationships', 'child_user_id', $userIds);
            $this->deleteChunked('referral_relationships', 'parent_user_id', $userIds);
            $this->deleteChunked('referral_codes', 'user_id', $userIds);
            $this->deleteChunked('user_permissions', 'user_id', $userIds);
            $this->deleteChunked('user_profiles', 'user_id', $userIds);

            foreach (array_chunk($userIds, self::DELETE_CHUNK) as $chunk) {
                if (Schema::hasTable('users') && Schema::hasColumn('users', 'company_id')) {
                    DB::table('users')->whereIn('id', $chunk)->update(['company_id' => null]);
                }
                if (Schema::hasTable('users') && Schema::hasColumn('users', 'email')) {
                    DB::table('users')
                        ->whereIn('id', $chunk)
                        ->where('email', 'like', 'loadtest.oct2026a.%')
                        ->where('email', 'like', '%@example.test')
                        ->delete();
                }
            }
        }

        if ($companyIds !== []) {
            $this->deleteChunked('reseller_market_access', 'company_id', $companyIds);
            $this->deleteChunked('company_addresses', 'company_id', $companyIds);
            $this->deleteChunked('company_bank_accounts', 'company_id', $companyIds);
            foreach (array_chunk($companyIds, self::DELETE_CHUNK) as $chunk) {
                if (Schema::hasTable('companies') && Schema::hasColumn('companies', 'name')) {
                    DB::table('companies')
                        ->whereIn('id', $chunk)
                        ->where('name', 'like', self::COMPANY_NAME_LIKE)
                        ->delete();
                }
            }
        }
    }

    /**
     * @param  list<int>  $ids
     */
    private function deleteChunked(string $table, string $column, array $ids): void
    {
        if ($ids === [] || ! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return;
        }

        foreach (array_chunk($ids, self::DELETE_CHUNK) as $chunk) {
            DB::table($table)->whereIn($column, $chunk)->delete();
        }
    }

    /**
     * @param  list<int>  $ids
     */
    private function countWhereIn(string $table, string $column, array $ids): int
    {
        if ($ids === [] || ! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return 0;
        }

        $total = 0;
        foreach (array_chunk($ids, self::DELETE_CHUNK) as $chunk) {
            $total += (int) DB::table($table)->whereIn($column, $chunk)->count();
        }

        return $total;
    }

    /**
     * @return list<int>
     */
    private function pluckIntsForMarkerOrders(string $table, string $column): array
    {
        if (! Schema::hasTable($table)
            || ! Schema::hasColumn($table, $column)
            || ! Schema::hasColumn($table, 'order_id')
        ) {
            return [];
        }

        return DB::table($table)
            ->whereIn('order_id', function ($orders): void {
                $orders->select('id')
                    ->from('orders')
                    ->where('legacy_order_number', 'like', $this->likePrefix());
            })
            ->pluck($column)
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function countNonMarkerOrders(string $table, string $scopeColumn, int $scopeId): int
    {
        if (! Schema::hasTable($table)
            || ! Schema::hasColumn($table, $scopeColumn)
            || ! Schema::hasColumn($table, 'order_id')
        ) {
            return 0;
        }

        return (int) DB::table($table)
            ->where($scopeColumn, $scopeId)
            ->whereNotIn('order_id', function ($orders): void {
                $orders->select('id')
                    ->from('orders')
                    ->where('legacy_order_number', 'like', $this->likePrefix());
            })
            ->count();
    }

    /**
     * @param  list<int>  $parentIds
     * @return list<int>
     */
    private function idsWhereIn(string $table, string $idColumn, string $parentColumn, array $parentIds): array
    {
        if ($parentIds === [] || ! Schema::hasTable($table) || ! Schema::hasColumn($table, $parentColumn)) {
            return [];
        }

        $ids = [];
        foreach (array_chunk($parentIds, self::DELETE_CHUNK) as $chunk) {
            foreach (DB::table($table)->whereIn($parentColumn, $chunk)->pluck($idColumn) as $id) {
                $ids[] = (int) $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @return array<string, int>
     */
    private function emptyCounts(): array
    {
        return [
            'orders' => 0,
            'order_items' => 0,
            'order_addresses' => 0,
            'order_status_histories' => 0,
            'order_comments' => 0,
            'order_payment_submissions' => 0,
            'order_cca_assignments' => 0,
            'shipments' => 0,
            'shipment_events' => 0,
            'order_fulfillments' => 0,
            'order_fulfillment_items' => 0,
            'order_fulfillment_events' => 0,
            'stock_reservations' => 0,
            'stock_consumptions' => 0,
            'stock_restorations' => 0,
            'courier_remittance_applications' => 0,
            'courier_receipt_import_rows' => 0,
            'courier_receipt_imports' => 0,
            'reseller_earning_obligations' => 0,
            'reseller_debt_obligations' => 0,
            'reseller_settlement_invoice_lines' => 0,
            'reseller_settlement_deduction_lines' => 0,
            'reseller_settlement_review_items' => 0,
            'reseller_settlement_debt_allocations' => 0,
            'reseller_settlement_invoices' => 0,
            'reseller_settlement_batches' => 0,
            'reseller_payments' => 0,
            'supplier_settlement_invoice_lines' => 0,
            'supplier_settlement_returned_references' => 0,
            'supplier_settlement_invoices' => 0,
            'supplier_settlement_batches' => 0,
            'supplier_payments' => 0,
            'supplier_settlement_bank_exports' => 0,
            'financial_summary_contributions' => 0,
            'financial_daily_summaries' => 0,
            'financial_payment_cycles' => 0,
            'customers' => 0,
            'customer_phones' => 0,
            'users' => 0,
            'companies' => 0,
            'referral_relationships' => 0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptySettlementSlice(): array
    {
        return [
            'invoice_ids' => [],
            'batch_ids' => [],
            'payment_ids' => [],
            'bank_export_ids' => [],
            'line_order_count' => 0,
            'protections' => [],
            'exclusions' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyFinanceSlice(): array
    {
        return [
            'contribution_ids' => [],
            'summary_ids' => [],
            'cycle_ids' => [],
            'protections' => [],
            'exclusions' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyParticipantSlice(): array
    {
        return [
            'customer_ids' => [],
            'user_ids' => [],
            'company_ids' => [],
            'protections' => [],
            'exclusions' => [],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $protections
     * @return array<string, mixed>
     */
    private function blockedPlan(array $protections): array
    {
        return [
            'run_id' => self::RUN_ID,
            'marker_prefix' => self::MARKER_PREFIX,
            'blocked' => true,
            'protections' => $protections,
            'exclusions' => [],
            'counts' => $this->emptyCounts(),
            'order_ids' => [],
            'supplier' => $this->emptySettlementSlice(),
            'reseller' => $this->emptySettlementSlice(),
            'imports' => ['import_ids' => [], 'row_ids' => [], 'application_ids' => [], 'protections' => [], 'exclusions' => []],
            'finance' => $this->emptyFinanceSlice(),
            'participants' => $this->emptyParticipantSlice(),
        ];
    }

    /**
     * @return array{record: string, id: int|null, reason: string}
     */
    private function reason(string $record, ?int $id, string $reason): array
    {
        return [
            'record' => $record,
            'id' => $id,
            'reason' => $reason,
        ];
    }
}
