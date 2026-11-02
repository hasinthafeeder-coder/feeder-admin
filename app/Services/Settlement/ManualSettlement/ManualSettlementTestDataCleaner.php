<?php

namespace App\Services\Settlement\ManualSettlement;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Deletes one manifest's rows only when every row carries the run marker and
 * none of them participate in a locked, paid, or mixed settlement batch.
 *
 * Dry-run is the default. The paid Sri Lankan supplier batch id 1 and its
 * 2026-10-14 invoice are never deleted.
 */
class ManualSettlementTestDataCleaner
{
    public const PROTECTED_SUPPLIER_BATCH_ID = 1;

    public const PROTECTED_SUPPLIER_BATCH_DATE = '2026-10-14';

    public function __construct(
        private readonly ManualSettlementEnvironmentGuard $environment,
        private readonly ManualSettlementScenarioCatalog $catalog,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function inspect(string $manifestPath, string $runId): array
    {
        $this->environment->assertDryRunAllowed();
        $manifest = $this->loadManifest($manifestPath, $runId);

        return $this->buildPlan($manifest);
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(string $manifestPath, string $runId, string $databaseFlag): array
    {
        $this->environment->assertCanExecute($databaseFlag);
        $manifest = $this->loadManifest($manifestPath, $runId);
        $plan = $this->buildPlan($manifest);
        if ($plan['blocked']) {
            throw new RuntimeException(
                'Refusing to delete run '.$runId.'. '.implode(' ', $plan['protections'])
            );
        }

        DB::transaction(function () use ($plan): void {
            $this->purge($plan);
        });

        return $plan;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadManifest(string $manifestPath, string $runId): array
    {
        $runId = $this->environment->assertRunId($runId);
        if (! is_file($manifestPath)) {
            throw new RuntimeException('Manifest was not found at '.$manifestPath.'.');
        }

        $decoded = json_decode((string) file_get_contents($manifestPath), true);
        if (! is_array($decoded) || ! isset($decoded['orders'], $decoded['entities'], $decoded['run_id'], $decoded['marker'])) {
            throw new RuntimeException('Manifest is missing run_id, marker, orders, or entities. Cleanup cannot be guaranteed.');
        }

        if ((string) $decoded['run_id'] !== $runId || (string) $decoded['marker'] !== $this->catalog->marker($runId)) {
            throw new RuntimeException('Manifest run id or marker does not match '.$runId.'.');
        }

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return array<string, mixed>
     */
    private function buildPlan(array $manifest): array
    {
        $marker = (string) $manifest['marker'];
        $orderIds = [];
        $skipped = [];

        if (! Schema::hasTable('orders') || ! Schema::hasColumn('orders', 'legacy_order_number')) {
            return $this->blockedPlan($manifest, [[
                'record' => 'orders',
                'reason' => 'orders.legacy_order_number is not available. Cleanup cannot prove the run marker.',
            ]]);
        }

        foreach ($manifest['orders'] as $order) {
            $orderId = (int) ($order['order_id'] ?? 0);
            if ($orderId < 1) {
                $skipped[] = [
                    'record' => 'order',
                    'id' => $order['scenario'] ?? null,
                    'reason' => 'Manifest order has no id and is not deleted.',
                ];

                continue;
            }

            $row = DB::table('orders')->where('id', $orderId)->first();
            if ($row === null) {
                $skipped[] = [
                    'record' => 'order',
                    'id' => $orderId,
                    'reason' => 'Order is not in the database.',
                ];

                continue;
            }

            $legacy = (string) ($row->legacy_order_number ?? '');
            if ($legacy !== $marker || str_starts_with($legacy, 'SETTLETEST')) {
                $skipped[] = [
                    'record' => 'order',
                    'id' => $orderId,
                    'reason' => 'Legacy marker is "'.$legacy.'", expected '.$marker.'.',
                ];

                continue;
            }

            $tracking = Schema::hasTable('shipments')
                ? (string) (DB::table('shipments')->where('order_id', $orderId)->value('tracking_number') ?? '')
                : '';
            if ($tracking !== '' && preg_match('/^(STL|SETTLETEST)/i', $tracking) === 1) {
                $skipped[] = [
                    'record' => 'shipment',
                    'id' => $orderId,
                    'reason' => 'Tracking number "'.$tracking.'" uses a reserved prefix.',
                ];

                continue;
            }

            $orderIds[] = $orderId;
        }

        $protections = $this->protections($orderIds);
        foreach ($skipped as $skip) {
            if (str_contains((string) $skip['reason'], 'expected '.$marker) || str_contains((string) $skip['reason'], 'reserved prefix')) {
                $protections[] = $skip;
            }
        }

        return [
            'run_id' => $manifest['run_id'],
            'marker' => $marker,
            'blocked' => $protections !== [],
            'protections' => $protections,
            'skipped' => $skipped,
            'deletable_order_ids' => $protections === [] ? $orderIds : [],
            'entities' => $manifest['entities'],
            'would_delete_users' => $protections === [] ? $this->deletableUsers($manifest, $orderIds) : [],
            'would_delete_products' => $protections === [] ? $this->deletableProducts($manifest, $orderIds) : [],
        ];
    }

    /**
     * @param  list<int>  $orderIds
     * @return list<array<string, mixed>>
     */
    private function protections(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $reasons = [];
        $reasons = array_merge($reasons, $this->supplierProtections($orderIds));
        $reasons = array_merge($reasons, $this->resellerProtections($orderIds));
        $reasons = array_merge($reasons, $this->introducerProtections($orderIds));
        $reasons = array_merge($reasons, $this->importProtections($orderIds));

        return $reasons;
    }

    /**
     * @param  list<int>  $orderIds
     * @return list<array<string, mixed>>
     */
    private function supplierProtections(array $orderIds): array
    {
        if (! Schema::hasTable('supplier_settlement_invoice_lines') || ! Schema::hasTable('supplier_settlement_invoices')) {
            return [];
        }

        $lines = DB::table('supplier_settlement_invoice_lines')->whereIn('order_id', $orderIds)->get();
        $reasons = [];
        $batchIds = [];

        foreach ($lines as $line) {
            $invoice = DB::table('supplier_settlement_invoices')->where('id', $line->invoice_id)->first();
            if ($invoice === null) {
                continue;
            }

            $batchIds[] = (int) $invoice->batch_id;
            if ((int) $invoice->batch_id === self::PROTECTED_SUPPLIER_BATCH_ID) {
                $reasons[] = $this->reason('supplier_settlement_invoices', (int) $invoice->id, 'Linked to protected supplier batch id '.self::PROTECTED_SUPPLIER_BATCH_ID.'.');
            }

            if (Schema::hasTable('supplier_settlement_batches')) {
                $batch = DB::table('supplier_settlement_batches')->where('id', $invoice->batch_id)->first();
                if ($batch !== null) {
                    if ((string) $batch->status !== 'OPEN') {
                        $reasons[] = $this->reason('supplier_settlement_batches', (int) $batch->id, 'Supplier batch status is '.$batch->status.'.');
                    }
                    if ((string) ($batch->settlement_date ?? '') === self::PROTECTED_SUPPLIER_BATCH_DATE) {
                        $reasons[] = $this->reason('supplier_settlement_batches', (int) $batch->id, 'Supplier batch date is the protected '.self::PROTECTED_SUPPLIER_BATCH_DATE.' batch.');
                    }
                }
            }

            if ((string) ($invoice->payment_status ?? '') !== 'UNPAID') {
                $reasons[] = $this->reason('supplier_settlement_invoices', (int) $invoice->id, 'Supplier invoice payment status is '.$invoice->payment_status.'.');
            }

            if (Schema::hasTable('supplier_payments') && DB::table('supplier_payments')->where('invoice_id', $invoice->id)->exists()) {
                $reasons[] = $this->reason('supplier_payments', (int) $invoice->id, 'A supplier payment exists for this invoice.');
            }

            if (Schema::hasTable('supplier_settlement_bank_export_lines')
                && Schema::hasColumn('supplier_settlement_bank_export_lines', 'invoice_id')
                && DB::table('supplier_settlement_bank_export_lines')->where('invoice_id', $invoice->id)->exists()
            ) {
                $reasons[] = $this->reason('supplier_settlement_bank_export_lines', (int) $invoice->id, 'A supplier bank-export line still references this invoice.');
            }

            $foreignOrders = DB::table('supplier_settlement_invoice_lines')
                ->where('invoice_id', $invoice->id)
                ->whereNotIn('order_id', $orderIds)
                ->count();
            if ($foreignOrders > 0) {
                $reasons[] = $this->reason('supplier_settlement_invoices', (int) $invoice->id, 'Invoice mixes manifest orders with other orders.');
            }
        }

        if (Schema::hasTable('supplier_settlement_returned_references')) {
            $references = DB::table('supplier_settlement_returned_references')->whereIn('order_id', $orderIds)->get();
            foreach ($references as $reference) {
                if ((int) $reference->batch_id === self::PROTECTED_SUPPLIER_BATCH_ID) {
                    $reasons[] = $this->reason('supplier_settlement_returned_references', (int) $reference->id, 'Return reference belongs to protected batch id '.self::PROTECTED_SUPPLIER_BATCH_ID.'.');
                }
            }
        }

        return $reasons;
    }

    /**
     * @param  list<int>  $orderIds
     * @return list<array<string, mixed>>
     */
    private function resellerProtections(array $orderIds): array
    {
        if (! Schema::hasTable('reseller_settlement_invoice_lines')) {
            return [];
        }

        $reasons = [];
        $lines = DB::table('reseller_settlement_invoice_lines')->whereIn('order_id', $orderIds)->get();
        foreach ($lines as $line) {
            $invoice = Schema::hasTable('reseller_settlement_invoices')
                ? DB::table('reseller_settlement_invoices')->where('id', $line->invoice_id)->first()
                : null;
            if ($invoice === null) {
                continue;
            }

            if ((string) ($invoice->payment_status ?? '') !== 'UNPAID') {
                $reasons[] = $this->reason('reseller_settlement_invoices', (int) $invoice->id, 'Reseller invoice payment status is '.$invoice->payment_status.'.');
            }

            if (Schema::hasTable('reseller_payments') && DB::table('reseller_payments')->where('invoice_id', $invoice->id)->exists()) {
                $reasons[] = $this->reason('reseller_payments', (int) $invoice->id, 'A reseller payment exists for this invoice.');
            }

            if (Schema::hasTable('reseller_settlement_batches')) {
                $batch = DB::table('reseller_settlement_batches')->where('id', $invoice->batch_id)->first();
                if ($batch !== null && (string) $batch->status !== 'OPEN') {
                    $reasons[] = $this->reason('reseller_settlement_batches', (int) $batch->id, 'Reseller batch status is '.$batch->status.'.');
                }
            }

            $foreignOrders = DB::table('reseller_settlement_invoice_lines')
                ->where('invoice_id', $invoice->id)
                ->whereNotIn('order_id', $orderIds)
                ->count();
            if ($foreignOrders > 0) {
                $reasons[] = $this->reason('reseller_settlement_invoices', (int) $invoice->id, 'Invoice mixes manifest orders with other orders.');
            }
        }

        return $reasons;
    }

    /**
     * @param  list<int>  $orderIds
     * @return list<array<string, mixed>>
     */
    private function introducerProtections(array $orderIds): array
    {
        if (! Schema::hasTable('introducer_bonus_lines') || ! Schema::hasTable('introducer_bonus_monthly_batches')) {
            return [];
        }

        $reasons = [];
        $lines = DB::table('introducer_bonus_lines')->whereIn('order_id', $orderIds)->get();
        foreach ($lines as $line) {
            $batch = DB::table('introducer_bonus_monthly_batches')->where('id', $line->batch_id)->first();
            if ($batch !== null && (string) $batch->status === 'PAID') {
                $reasons[] = $this->reason('introducer_bonus_monthly_batches', (int) $batch->id, 'Introducer batch is paid.');
            }

            if (Schema::hasTable('introducer_bonus_payments')
                && DB::table('introducer_bonus_payments')->where('batch_id', $line->batch_id)->exists()
            ) {
                $reasons[] = $this->reason('introducer_bonus_payments', (int) $line->batch_id, 'An introducer payment exists for this batch.');
            }

            $foreignOrders = DB::table('introducer_bonus_lines')
                ->where('batch_id', $line->batch_id)
                ->whereNotIn('order_id', $orderIds)
                ->count();
            if ($foreignOrders > 0) {
                $reasons[] = $this->reason('introducer_bonus_monthly_batches', (int) $line->batch_id, 'Introducer batch mixes manifest orders with other orders.');
            }
        }

        return $reasons;
    }

    /**
     * @param  list<int>  $orderIds
     * @return list<array<string, mixed>>
     */
    private function importProtections(array $orderIds): array
    {
        if (! Schema::hasTable('courier_receipt_import_rows') || ! Schema::hasColumn('courier_receipt_import_rows', 'matched_order_id')) {
            return [];
        }

        $reasons = [];
        $importIds = DB::table('courier_receipt_import_rows')
            ->whereIn('matched_order_id', $orderIds)
            ->pluck('courier_receipt_import_id')
            ->unique();

        foreach ($importIds as $importId) {
            $foreign = DB::table('courier_receipt_import_rows')
                ->where('courier_receipt_import_id', $importId)
                ->whereNotNull('matched_order_id')
                ->whereNotIn('matched_order_id', $orderIds)
                ->count();
            if ($foreign > 0) {
                $reasons[] = $this->reason('courier_receipt_imports', (int) $importId, 'Courier import mixes manifest orders with other orders.');
            }
        }

        return $reasons;
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function purge(array $plan): void
    {
        $orderIds = $plan['deletable_order_ids'];
        if ($orderIds === []) {
            $this->deleteProducts($plan);
            $this->deleteUsers($plan);

            return;
        }

        $this->deleteWhereIn('introducer_bonus_lines', 'order_id', $orderIds);
        $this->deleteWhereIn('reseller_settlement_debt_allocations', 'order_id', $orderIds);
        $this->deleteWhereIn('reseller_settlement_review_items', 'order_id', $orderIds);
        $this->deleteWhereIn('reseller_settlement_invoice_lines', 'order_id', $orderIds);
        $this->deleteWhereIn('reseller_earning_obligations', 'order_id', $orderIds);
        $this->deleteWhereIn('reseller_debt_obligations', 'order_id', $orderIds);
        $supplierInvoiceIds = $this->idsForOrders('supplier_settlement_invoice_lines', 'invoice_id', $orderIds);
        $resellerInvoiceIds = $this->idsForOrders('reseller_settlement_invoice_lines', 'invoice_id', $orderIds);
        $introducerBatchIds = $this->idsForOrders('introducer_bonus_lines', 'batch_id', $orderIds);

        $this->deleteWhereIn('supplier_settlement_invoice_lines', 'order_id', $orderIds);
        $this->deleteWhereIn('supplier_settlement_returned_references', 'order_id', $orderIds);
        $this->deleteEmptySupplierHeaders($supplierInvoiceIds);
        $this->deleteEmptyResellerHeaders($resellerInvoiceIds);
        $this->deleteEmptyIntroducerHeaders($introducerBatchIds);
        $this->deleteReceiptRows($orderIds);

        $shipmentIds = Schema::hasTable('shipments')
            ? DB::table('shipments')->whereIn('order_id', $orderIds)->pluck('id')->all()
            : [];
        $fulfillmentIds = Schema::hasTable('order_fulfillments')
            ? DB::table('order_fulfillments')->whereIn('order_id', $orderIds)->pluck('id')->all()
            : [];

        $this->deleteWhereIn('order_fulfillment_events', 'fulfillment_id', $fulfillmentIds);
        $this->deleteWhereIn('order_fulfillment_items', 'fulfillment_id', $fulfillmentIds);
        $this->deleteWhereIn('shipment_events', 'shipment_id', $shipmentIds);
        $this->deleteWhereIn('stock_consumptions', 'order_id', $orderIds);
        $this->deleteWhereIn('stock_restorations', 'order_id', $orderIds);
        $this->deleteWhereIn('stock_reservations', 'order_id', $orderIds);
        $this->deleteWhereIn('order_fulfillments', 'order_id', $orderIds);
        $this->deleteWhereIn('shipments', 'order_id', $orderIds);
        $this->deleteWhereIn('order_comments', 'order_id', $orderIds);
        $this->deleteWhereIn('order_payment_submissions', 'order_id', $orderIds);
        $this->deleteWhereIn('order_status_histories', 'order_id', $orderIds);
        $this->deleteWhereIn('order_addresses', 'order_id', $orderIds);
        $this->deleteWhereIn('order_cca_assignments', 'order_id', $orderIds);
        $this->deleteWhereIn('order_items', 'order_id', $orderIds);

        $deleted = DB::table('orders')
            ->whereIn('id', $orderIds)
            ->where('legacy_order_number', $plan['marker'])
            ->where('legacy_order_number', 'not like', 'SETTLETEST%')
            ->delete();

        if ($deleted !== count($orderIds)) {
            throw new RuntimeException('Cleanup stopped because an order lost its run marker during deletion.');
        }

        $this->deleteProducts($plan);
        $this->deleteUsers($plan);
    }

    /**
     * @param  list<int>  $invoiceIds
     */
    private function deleteEmptySupplierHeaders(array $invoiceIds): void
    {
        if ($invoiceIds === [] || ! Schema::hasTable('supplier_settlement_invoices')) {
            return;
        }

        $batchIds = [];
        foreach ($invoiceIds as $invoiceId) {
            $remaining = Schema::hasTable('supplier_settlement_invoice_lines')
                ? DB::table('supplier_settlement_invoice_lines')->where('invoice_id', $invoiceId)->count()
                : 1;
            if ($remaining > 0) {
                throw new RuntimeException('Supplier invoice '.$invoiceId.' still has lines. Cleanup cannot leave a stale header.');
            }

            $invoice = DB::table('supplier_settlement_invoices')->where('id', $invoiceId)->first();
            if ($invoice === null || (int) $invoice->batch_id === self::PROTECTED_SUPPLIER_BATCH_ID) {
                throw new RuntimeException('Refusing to delete a supplier invoice on protected batch '.self::PROTECTED_SUPPLIER_BATCH_ID.'.');
            }

            $batchIds[] = (int) $invoice->batch_id;
            DB::table('supplier_settlement_invoices')->where('id', $invoiceId)->where('batch_id', '!=', self::PROTECTED_SUPPLIER_BATCH_ID)->delete();
        }

        if (! Schema::hasTable('supplier_settlement_batches')) {
            return;
        }

        foreach (array_unique($batchIds) as $batchId) {
            if ($batchId === self::PROTECTED_SUPPLIER_BATCH_ID) {
                continue;
            }

            $batch = DB::table('supplier_settlement_batches')->where('id', $batchId)->first();
            if ($batch === null || (string) ($batch->settlement_date ?? '') === self::PROTECTED_SUPPLIER_BATCH_DATE) {
                continue;
            }

            $invoices = DB::table('supplier_settlement_invoices')->where('batch_id', $batchId)->count();
            $references = Schema::hasTable('supplier_settlement_returned_references')
                ? DB::table('supplier_settlement_returned_references')->where('batch_id', $batchId)->count()
                : 0;
            if ($invoices === 0 && $references === 0 && (string) $batch->status === 'OPEN') {
                DB::table('supplier_settlement_batches')->where('id', $batchId)->delete();
            }
        }
    }

    /**
     * @param  list<int>  $invoiceIds
     */
    private function deleteEmptyResellerHeaders(array $invoiceIds): void
    {
        if ($invoiceIds === [] || ! Schema::hasTable('reseller_settlement_invoices')) {
            return;
        }

        $batchIds = [];
        foreach ($invoiceIds as $invoiceId) {
            $remaining = Schema::hasTable('reseller_settlement_invoice_lines')
                ? DB::table('reseller_settlement_invoice_lines')->where('invoice_id', $invoiceId)->count()
                : 1;
            if ($remaining > 0) {
                throw new RuntimeException('Reseller invoice '.$invoiceId.' still has lines. Cleanup cannot leave a stale header.');
            }

            $invoice = DB::table('reseller_settlement_invoices')->where('id', $invoiceId)->first();
            if ($invoice === null) {
                continue;
            }

            $batchIds[] = (int) $invoice->batch_id;
            DB::table('reseller_settlement_invoices')->where('id', $invoiceId)->delete();
        }

        if (! Schema::hasTable('reseller_settlement_batches')) {
            return;
        }

        foreach (array_unique($batchIds) as $batchId) {
            $remaining = DB::table('reseller_settlement_invoices')->where('batch_id', $batchId)->count();
            $batch = DB::table('reseller_settlement_batches')->where('id', $batchId)->first();
            if ($remaining === 0 && $batch !== null && (string) $batch->status === 'OPEN') {
                DB::table('reseller_settlement_batches')->where('id', $batchId)->delete();
            }
        }
    }

    /**
     * @param  list<int>  $batchIds
     */
    private function deleteEmptyIntroducerHeaders(array $batchIds): void
    {
        if ($batchIds === [] || ! Schema::hasTable('introducer_bonus_monthly_batches')) {
            return;
        }

        foreach ($batchIds as $batchId) {
            $remaining = Schema::hasTable('introducer_bonus_lines')
                ? DB::table('introducer_bonus_lines')->where('batch_id', $batchId)->count()
                : 1;
            $payments = Schema::hasTable('introducer_bonus_payments')
                ? DB::table('introducer_bonus_payments')->where('batch_id', $batchId)->count()
                : 0;
            $batch = DB::table('introducer_bonus_monthly_batches')->where('id', $batchId)->first();
            if ($remaining === 0 && $payments === 0 && $batch !== null && (string) $batch->status !== 'PAID') {
                $this->deleteWhereIn('introducer_bonus_events', 'batch_id', [$batchId]);
                DB::table('introducer_bonus_monthly_batches')->where('id', $batchId)->delete();
            }
        }
    }

    /**
     * @param  list<int>  $orderIds
     * @return list<int>
     */
    private function idsForOrders(string $table, string $column, array $orderIds): array
    {
        if ($orderIds === [] || ! Schema::hasTable($table) || ! Schema::hasColumn($table, $column) || ! Schema::hasColumn($table, 'order_id')) {
            return [];
        }

        return DB::table($table)
            ->whereIn('order_id', $orderIds)
            ->pluck($column)
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  list<int>  $orderIds
     */
    private function deleteReceiptRows(array $orderIds): void
    {
        if (! Schema::hasTable('courier_receipt_import_rows') || ! Schema::hasColumn('courier_receipt_import_rows', 'matched_order_id')) {
            return;
        }

        $importIds = DB::table('courier_receipt_import_rows')
            ->whereIn('matched_order_id', $orderIds)
            ->pluck('courier_receipt_import_id')
            ->unique()
            ->all();

        DB::table('courier_receipt_import_rows')->whereIn('matched_order_id', $orderIds)->delete();

        if (! Schema::hasTable('courier_receipt_imports')) {
            return;
        }

        foreach ($importIds as $importId) {
            $remaining = DB::table('courier_receipt_import_rows')
                ->where('courier_receipt_import_id', $importId)
                ->count();
            if ($remaining === 0) {
                DB::table('courier_receipt_imports')->where('id', $importId)->delete();
            }
        }
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function deleteProducts(array $plan): void
    {
        foreach ($plan['would_delete_products'] as $product) {
            $productId = (int) $product['id'];
            if ($this->productReferencedOutside($productId, $plan['deletable_order_ids'])) {
                continue;
            }

            $variantIds = collect($plan['entities']['variants'] ?? [])
                ->filter(static fn (array $variant): bool => (int) ($variant['product_id'] ?? 0) === $productId)
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            $this->deleteWhereIn('goods_received_note_items', 'product_variant_id', $variantIds);
            $grnIds = collect($plan['entities']['goods_received_notes'] ?? [])
                ->filter(static fn (array $note): bool => (string) ($note['notes'] ?? '') === (string) $plan['marker'])
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
            if ($grnIds !== [] && Schema::hasTable('goods_received_notes')) {
                $remaining = Schema::hasTable('goods_received_note_items')
                    ? DB::table('goods_received_note_items')->whereIn('grn_id', $grnIds)->count()
                    : 1;
                if ($remaining === 0) {
                    DB::table('goods_received_notes')
                        ->whereIn('id', $grnIds)
                        ->where('notes', $plan['marker'])
                        ->delete();
                }
            }

            $this->deleteWhereIn('product_variants', 'product_id', [$productId]);
            $this->deleteWhereIn('product_descriptions', 'product_id', [$productId]);
            $this->deleteWhereIn('product_images', 'product_id', [$productId]);
            if (Schema::hasTable('products') && Schema::hasColumn('products', 'name')) {
                DB::table('products')
                    ->where('id', $productId)
                    ->where('name', 'like', $plan['marker'].'%')
                    ->delete();
            }
        }
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function deleteUsers(array $plan): void
    {
        foreach ($plan['would_delete_users'] as $user) {
            $userId = (int) $user['id'];
            if ($this->userReferencedOutside($userId, $plan['deletable_order_ids'], $plan)) {
                continue;
            }

            $this->deleteWhereIn('introducer_bonus_events', 'subject_user_id', [$userId]);
            $this->deleteWhereIn('reseller_supplier_assignments', 'reseller_id', [$userId]);
            $this->deleteWhereIn('reseller_supplier_assignments', 'supplier_id', [$userId]);
            $this->deleteWhereIn('supplier_courier_accounts', 'supplier_id', [$userId]);
            $this->deleteWhereIn('referral_relationships', 'child_user_id', [$userId]);
            $this->deleteWhereIn('referral_relationships', 'parent_user_id', [$userId]);
            $this->deleteWhereIn('referral_codes', 'user_id', [$userId]);
            $this->deleteWhereIn('user_permissions', 'user_id', [$userId]);
            $this->deleteWhereIn('user_profiles', 'user_id', [$userId]);

            $companyId = null;
            foreach ($plan['entities']['companies'] ?? [] as $company) {
                if (($company['key'] ?? '') === ($user['key'] ?? '')) {
                    $companyId = (int) $company['id'];
                }
            }

            if (Schema::hasTable('users')) {
                DB::table('users')->where('id', $userId)->update(['company_id' => null]);
                DB::table('users')
                    ->where('id', $userId)
                    ->where('email', (string) $user['email'])
                    ->delete();
            }

            if ($companyId !== null) {
                $this->deleteWhereIn('company_addresses', 'company_id', [$companyId]);
                $this->deleteWhereIn('company_bank_accounts', 'company_id', [$companyId]);
                if (Schema::hasTable('companies') && Schema::hasColumn('companies', 'name')) {
                    DB::table('companies')
                        ->where('id', $companyId)
                        ->where('name', 'like', $plan['marker'].'%')
                        ->delete();
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @param  list<int>  $orderIds
     * @return list<array<string, mixed>>
     */
    private function deletableUsers(array $manifest, array $orderIds): array
    {
        $rows = [];
        foreach ($manifest['entities']['users'] ?? [] as $user) {
            $userId = (int) ($user['id'] ?? 0);
            $email = (string) ($user['email'] ?? '');
            if ($userId < 1 || ! str_contains($email, 'mansettle.')) {
                continue;
            }
            if ($this->userReferencedOutside($userId, $orderIds, ['entities' => $manifest['entities']])) {
                continue;
            }
            $rows[] = $user;
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @param  list<int>  $orderIds
     * @return list<array<string, mixed>>
     */
    private function deletableProducts(array $manifest, array $orderIds): array
    {
        $rows = [];
        foreach ($manifest['entities']['products'] ?? [] as $product) {
            $productId = (int) ($product['id'] ?? 0);
            $name = (string) ($product['name'] ?? '');
            if ($productId < 1 || ! str_starts_with($name, (string) $manifest['marker'])) {
                continue;
            }
            if ($this->productReferencedOutside($productId, $orderIds)) {
                continue;
            }
            $rows[] = $product;
        }

        return $rows;
    }

    /**
     * @param  list<int>  $orderIds
     * @param  array<string, mixed>  $plan
     */
    private function userReferencedOutside(int $userId, array $orderIds, array $plan): bool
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

        if ($query->exists()) {
            return true;
        }

        $manifestUserIds = collect($plan['entities']['users'] ?? [])
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        if (Schema::hasTable('referral_relationships')) {
            $outside = DB::table('referral_relationships')
                ->where(function ($builder) use ($userId): void {
                    $builder->where('parent_user_id', $userId)->orWhere('child_user_id', $userId);
                })
                ->get();
            foreach ($outside as $relationship) {
                $other = (int) $relationship->parent_user_id === $userId
                    ? (int) $relationship->child_user_id
                    : (int) $relationship->parent_user_id;
                if (! in_array($other, $manifestUserIds, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<int>  $orderIds
     */
    private function productReferencedOutside(int $productId, array $orderIds): bool
    {
        if (! Schema::hasTable('order_items') || ! Schema::hasColumn('order_items', 'product_id')) {
            return true;
        }

        $query = DB::table('order_items')->where('product_id', $productId);
        if ($orderIds !== []) {
            $query->whereNotIn('order_id', $orderIds);
        }

        return $query->exists();
    }

    /**
     * @param  list<int|string>  $ids
     */
    private function deleteWhereIn(string $table, string $column, array $ids): void
    {
        if ($ids === [] || ! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return;
        }

        DB::table($table)->whereIn($column, $ids)->delete();
    }

    /**
     * @param  list<array<string, mixed>>  $protections
     * @return array<string, mixed>
     */
    private function blockedPlan(array $manifest, array $protections): array
    {
        return [
            'run_id' => $manifest['run_id'],
            'marker' => $manifest['marker'],
            'blocked' => true,
            'protections' => $protections,
            'skipped' => $protections,
            'deletable_order_ids' => [],
            'entities' => $manifest['entities'],
            'would_delete_users' => [],
            'would_delete_products' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reason(string $record, int $id, string $reason): array
    {
        return [
            'record' => $record,
            'id' => $id,
            'reason' => $reason,
        ];
    }
}
