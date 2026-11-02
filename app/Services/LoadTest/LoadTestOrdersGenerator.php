<?php

namespace App\Services\LoadTest;

use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Models\Courier;
use Feeder\Core\Models\CourierRemittanceApplication;
use Feeder\Core\Models\CourierService;
use Feeder\Core\Models\IntroducerBonusMonthlyBatch;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\OrderItem;
use Feeder\Core\Models\OrderStatusHistory;
use Feeder\Core\Models\ResellerEarningObligation;
use Feeder\Core\Models\ResellerSettlementBatch;
use Feeder\Core\Models\Shipment;
use Feeder\Core\Models\SupplierSettlementBatch;
use Feeder\Core\Models\SupplierSettlementInvoice;
use Feeder\Core\Support\MarketBusinessDateResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Builds the 10,000-order load-test run from existing domain services.
 *
 * The generator does not call daily settlement or introducer bonus generation.
 */
final class LoadTestOrdersGenerator
{
    public function __construct(
        private readonly LoadTestEnvironmentGuard $guard,
        private readonly LoadTestNetworkGuard $network,
        private readonly LoadTestOrderPlan $plan,
        private readonly LoadTestCatalogResolver $catalog,
        private readonly LoadTestParticipantProvisioner $participants,
        private readonly LoadTestOrderWorkflow $workflow,
        private readonly LoadTestReceiptConfirmer $receipts,
        private readonly LoadTestActiveAccountGuard $accounts,
        private readonly MarketBusinessDateResolver $businessDates,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function preview(?string $runId = null, ?string $outputDir = null): array
    {
        $this->guard->assertPreviewAllowed();
        $this->assertSchema();
        $protected = $this->protectedSnapshot();
        $resolvedRunId = $runId !== null && trim($runId) !== '' ? $this->plan->assertRunId($runId) : null;
        $specs = $this->plan->specs($resolvedRunId ?? 'previewrun');
        $manifestPath = $resolvedRunId !== null && $outputDir !== null
            ? $this->manifestFile($outputDir, $resolvedRunId)
            : null;

        if ($manifestPath !== null && is_file($manifestPath)) {
            $manifest = $this->readManifest($manifestPath, $resolvedRunId);
            $resolved = $this->resolveCheckpoint($specs, $manifest['bindings'] ?? []);
            $specs = $resolved['specs'];
            $retargets = $resolved['courier_retargets'];
        } else {
            $bound = $this->catalog->bind($specs);
            $specs = $bound['specs'];
            $retargets = $bound['courier_retargets'];
        }

        return [
            'run_id' => $resolvedRunId,
            'orders' => $this->plan->summary($specs),
            'database' => [
                'configured' => (string) config('database.connections.'.config('database.default').'.database'),
                'live' => (string) DB::connection()->getDatabaseName(),
            ],
            'protected' => $protected,
            'existing_markers' => $resolvedRunId === null ? 0 : $this->markerCount($resolvedRunId),
            'courier_retargets' => $retargets,
            'writes' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(string $runId, string $outputDir, string $databaseFlag): array
    {
        $runId = $this->plan->assertRunId($runId);
        $directory = $this->directory($outputDir);
        $manifestPath = $directory.DIRECTORY_SEPARATOR.$runId.'.json';
        $manifest = $this->readManifest($manifestPath, $runId);
        if (($manifest['completed'] ?? false) === true) {
            throw new RuntimeException(
                'Load-test run '.$runId.' is already completed. Refusing to process it again under the same run ID.'
            );
        }

        $this->guard->assertCanExecute($databaseFlag);
        $this->assertSchema();
        $this->network->install();

        $protected = $this->protectedSnapshot();
        if ($manifest['protected'] === null) {
            $manifest['protected'] = $protected;
        }

        $resolved = $this->resolveCheckpoint($this->plan->specs($runId), $manifest['bindings'] ?? []);
        $specs = $resolved['specs'];
        $context = $resolved['context'];
        foreach ($specs as $spec) {
            $manifest['bindings'][(string) $spec['sequence']] = [
                'supplier_id' => (int) $spec['supplier_id'],
                'variant_ids' => array_map('intval', $spec['variant_ids']),
                'courier' => $spec['courier'],
                'tracking_number' => $spec['tracking_number'],
            ];
        }

        $supplierIds = array_values(array_unique(array_map(
            fn (array $spec): int => (int) $spec['supplier_id'],
            $specs
        )));
        $resellers = $this->participants->provision($runId, $context['markets'], $supplierIds, $context['admin']);

        $delivered = [];
        $problemRows = [];
        foreach ($specs as $offset => $spec) {
            $order = $this->workflow->advance(
                $spec,
                $resellers,
                $context['couriers'],
                $context['markets'][(string) $spec['market']],
                $context['admin'],
                $runId,
            );
            $manifest['orders'][(string) $spec['sequence']] = [
                'order_id' => (int) $order->id,
                'order_number' => (string) $order->order_number,
                'status' => $order->status instanceof OrderStatus ? $order->status->value : (string) $order->status,
            ];
            $receipt = ['spec' => $this->confirmationSpec($spec)];
            if ($spec['status'] === 'DELIVERED') {
                $delivered[] = $receipt;
            } elseif ($spec['status'] === 'DISPATCHED' && ($spec['problem_row'] ?? false) === true) {
                $problemRows[] = $receipt;
            }
            unset($order, $receipt);
            if (($offset + 1) % 25 === 0) {
                $this->writeManifest($manifestPath, $manifest);
            }
        }
        $manifest['imports'] = $this->receipts->confirmRun(
            $delivered,
            $problemRows,
            $context['couriers'],
            $context['markets'],
            $context['admin'],
            $runId,
        );

        $validation = $this->validate($runId, $specs, $manifest['protected']);
        $manifest['validation'] = $validation;
        $manifest['completed'] = true;
        $this->writeManifest($manifestPath, $manifest);

        return $manifest;
    }

    private function assertSchema(): void
    {
        if (! Schema::hasTable('courier_remittance_applications')) {
            throw new RuntimeException('courier_remittance_applications is missing. Refusing to generate orders.');
        }

        $columns = [
            'applied_at',
            'applied_by',
            'courier_charge_amount',
            'gross_remittance_amount',
            'net_remittance_amount',
            'remittance_business_date',
            'remittance_currency',
            'remittance_provided_fields',
        ];
        foreach ($columns as $column) {
            if (! Schema::hasColumn('courier_receipt_import_rows', $column)) {
                throw new RuntimeException('courier_receipt_import_rows.'.$column.' is missing. Refusing to generate orders.');
            }
        }

        if (! Schema::hasColumn('courier_receipt_imports', 'already_applied_count')) {
            throw new RuntimeException('courier_receipt_imports.already_applied_count is missing. Refusing to generate orders.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function protectedSnapshot(): array
    {
        $batch = SupplierSettlementBatch::query()
            ->where('market_code_snapshot', 'lk')
            ->whereDate('settlement_date', '2026-10-14')
            ->where('kind', SupplierSettlementBatch::KIND_DAILY)
            ->whereNull('voided_at')
            ->first();

        if (! $batch instanceof SupplierSettlementBatch || $batch->status !== SupplierSettlementBatch::STATUS_LOCKED) {
            throw new RuntimeException('The Sri Lankan supplier batch for 2026-10-14 is not a locked daily batch. Refusing to generate orders.');
        }

        $invoice = SupplierSettlementInvoice::query()
            ->where('batch_id', $batch->id)
            ->where('payment_status', SupplierSettlementInvoice::PAYMENT_STATUS_PAID)
            ->first();
        if (! $invoice instanceof SupplierSettlementInvoice) {
            throw new RuntimeException('The Sri Lankan supplier batch for 2026-10-14 has no paid invoice. Refusing to generate orders.');
        }

        return [
            'batch_id' => (int) $batch->id,
            'batch_status' => (string) $batch->status,
            'invoice_id' => (int) $invoice->id,
            'payment_status' => (string) $invoice->payment_status,
            'line_count' => (int) $invoice->payableLines()->count(),
            'non_marker_orders' => $this->nonMarkerOrderCount(),
            'introducer_batches' => IntroducerBonusMonthlyBatch::query()->count(),
            'reseller_batches' => ResellerSettlementBatch::query()->count(),
        ];
    }

    /**
     * Recover persisted orders from the checkpoint and reserve stock only for
     * orders that do not exist yet. Persisted supplier, variant, and courier
     * bindings are left in place.
     *
     * @param  list<array<string, mixed>>  $specs
     * @param  array<string, mixed>  $bindings
     * @return array{
     *     specs: list<array<string, mixed>>,
     *     courier_retargets: int,
     *     context: array<string, mixed>
     * }
     */
    private function resolveCheckpoint(array $specs, array $bindings): array
    {
        $plannedCouriers = [];
        foreach ($specs as $spec) {
            $plannedCouriers[(int) $spec['sequence']] = $spec['courier'] ?? null;
        }

        $existing = $this->existingOrdersByMarker(array_column($specs, 'marker'));
        $specs = $this->bindRecoveredSpecs($specs, $bindings, $existing);
        $this->accounts->assertPersistedAccountsActive($specs, $existing);
        $persisted = [];
        foreach ($existing as $marker => $order) {
            $persisted[(string) $marker] = true;
        }
        unset($existing);

        $context = $this->catalog->bindingContext();
        $specs = $this->catalog->applyCheckpointBindings(
            $specs,
            $persisted,
            $context['pools'],
            $context['entries'],
            $context['remaining'],
            $context['active_supplier_ids'],
        );

        $retargets = 0;
        foreach ($specs as $spec) {
            $planned = $plannedCouriers[(int) $spec['sequence']] ?? null;
            if (is_string($planned) && $planned !== '' && ($spec['courier'] ?? null) !== $planned) {
                $retargets++;
            }
        }

        return [
            'specs' => $specs,
            'courier_retargets' => $retargets,
            'context' => $context,
        ];
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array{market: string, courier: mixed, business_date: string, tracking_number: string}
     */
    private function confirmationSpec(array $spec): array
    {
        return [
            'market' => (string) $spec['market'],
            'courier' => $spec['courier'],
            'business_date' => (string) $spec['business_date'],
            'tracking_number' => (string) ($spec['tracking_number'] ?? ''),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $specs
     * @return list<int>
     */
    private function boundSupplierIds(array $specs): array
    {
        $ids = [];
        foreach ($specs as $spec) {
            if (isset($spec['supplier_id'])) {
                $ids[] = (int) $spec['supplier_id'];
            }
        }

        return $ids;
    }

    /**
     * Saved bindings for orders that do not exist yet are kept only when that
     * supplier account is still active. Persisted orders are left unchanged.
     *
     * @param  list<array<string, mixed>>  $specs
     * @param  array<string, Order>  $existing
     * @param  list<int>  $activeSupplierIds
     * @return list<array<string, mixed>>
     */
    private function releaseInactiveUnpersistedBindings(array $specs, array $existing, array $activeSupplierIds): array
    {
        $active = array_fill_keys($activeSupplierIds, true);
        foreach ($specs as $index => $spec) {
            if (isset($existing[$spec['marker']]) || ! isset($spec['supplier_id'])) {
                continue;
            }
            if (! isset($active[(int) $spec['supplier_id']])) {
                unset($specs[$index]['supplier_id'], $specs[$index]['variant_ids']);
            }
        }

        return $specs;
    }

    /**
     * @param  list<string>  $markers
     * @return array<string, Order>
     */
    private function existingOrdersByMarker(array $markers): array
    {
        $existing = [];
        foreach (array_chunk($markers, 500) as $chunk) {
            $orders = Order::query()
                ->with(['items', 'shipment.courier', 'shipment.service'])
                ->whereIn('legacy_order_number', $chunk)
                ->get();
            foreach ($orders as $order) {
                $existing[(string) $order->legacy_order_number] = $order;
            }
        }

        return $existing;
    }

    /**
     * @param  list<array<string, mixed>>  $specs
     * @param  array<string, mixed>  $bindings
     * @param  array<string, Order>  $existing
     * @return list<array<string, mixed>>
     */
    private function bindRecoveredSpecs(array $specs, array $bindings, array $existing): array
    {
        foreach ($specs as $index => $spec) {
            $saved = $bindings[(string) $spec['sequence']] ?? null;
            $savedBinding = is_array($saved) ? $saved : null;
            $order = $existing[$spec['marker']] ?? null;

            if ($order instanceof Order) {
                $recovered = $this->recoverBinding($spec, $order);
                if ($savedBinding !== null && $this->savedBindingHasSupplierAndVariants($savedBinding)) {
                    $this->assertSavedBindingAgrees($spec, $savedBinding, $recovered);
                }
                $specs[$index]['supplier_id'] = $recovered['supplier_id'];
                $specs[$index]['variant_ids'] = $recovered['variant_ids'];
                $specs[$index]['courier'] = $recovered['courier'];
                $specs[$index]['tracking_number'] = $recovered['tracking_number'];

                continue;
            }

            if ($savedBinding === null || ! $this->savedBindingHasSupplierAndVariants($savedBinding)) {
                continue;
            }

            $specs[$index]['supplier_id'] = (int) $savedBinding['supplier_id'];
            $specs[$index]['variant_ids'] = array_map('intval', $savedBinding['variant_ids']);
            if (isset($savedBinding['courier']) && is_string($savedBinding['courier']) && trim($savedBinding['courier']) !== '') {
                $specs[$index]['courier'] = $savedBinding['courier'];
            }
            if (array_key_exists('tracking_number', $savedBinding)) {
                $specs[$index]['tracking_number'] = $savedBinding['tracking_number'];
            }
        }

        return $specs;
    }

    /**
     * @param  array<string, mixed>  $saved
     */
    private function savedBindingHasSupplierAndVariants(array $saved): bool
    {
        return isset($saved['supplier_id'], $saved['variant_ids']) && is_array($saved['variant_ids']);
    }

    /**
     * Supplier and variant identity must already agree. Courier and tracking
     * come from the shipment when one exists, including when the saved courier
     * is absent or stale. Persisted order and shipment rows are not rewritten.
     *
     * @param  array<string, mixed>  $spec
     * @param  array<string, mixed>  $saved
     * @param  array{supplier_id: int, variant_ids: list<int>, courier: string, tracking_number: string}  $recovered
     */
    private function assertSavedBindingAgrees(array $spec, array $saved, array $recovered): void
    {
        $marker = (string) $spec['marker'];
        if ((int) $saved['supplier_id'] !== $recovered['supplier_id']) {
            throw new RuntimeException(
                'Load-test order '.$marker.' manifest supplier does not match the persisted order. Refusing to rebind it.'
            );
        }

        $savedVariants = array_values(array_map(fn (mixed $id): int => (int) $id, $saved['variant_ids']));
        if ($savedVariants !== $recovered['variant_ids']) {
            throw new RuntimeException(
                'Load-test order '.$marker.' manifest variants do not match the persisted order. Refusing to rebind it.'
            );
        }
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array{supplier_id: int, variant_ids: list<int>, courier: string, tracking_number: string}
     */
    private function recoverBinding(array $spec, Order $order): array
    {
        $marker = (string) $spec['marker'];
        $shipment = $order->shipment;
        $hasMatchingShipment = $shipment instanceof Shipment
            && (int) $shipment->order_id === (int) $order->id;

        if (! $hasMatchingShipment) {
            if ($this->plan->needsBooking($spec)) {
                throw new RuntimeException(
                    'Load-test order '.$marker.' exists but it has no matching shipment. Refusing to rebind it to the planned courier.'
                );
            }

            return [
                'supplier_id' => $this->persistedSupplierId($order, $marker),
                'variant_ids' => $this->persistedVariantIds($order, $marker),
                'courier' => '',
                'tracking_number' => '',
            ];
        }

        $supplierId = (int) $order->supplier_id;
        if ($supplierId <= 0 || (int) $shipment->supplier_id !== $supplierId) {
            throw new RuntimeException(
                'Load-test order '.$marker.' supplier does not match its shipment. Refusing to rebind it.'
            );
        }

        $variantIds = $this->persistedVariantIds($order, $marker);

        $courier = $shipment->courier;
        $service = $shipment->service;
        $courierId = (int) $shipment->courier_id;
        $courierCode = strtoupper(trim((string) ($courier instanceof Courier ? $courier->code : '')));
        if (
            ! $courier instanceof Courier
            || ! $service instanceof CourierService
            || $courierId <= 0
            || (int) $courier->id !== $courierId
            || (int) $shipment->courier_service_id <= 0
            || (int) $service->id !== (int) $shipment->courier_service_id
            || (int) $service->courier_id !== $courierId
            || $courierCode === ''
        ) {
            throw new RuntimeException(
                'Load-test order '.$marker.' shipment courier is incomplete or inconsistent. Refusing to rebind it to the planned courier.'
            );
        }

        $tracking = trim((string) $shipment->tracking_number);
        if ($tracking === '') {
            throw new RuntimeException(
                'Load-test order '.$marker.' shipment has no tracking number. Refusing to rebind it to the planned courier.'
            );
        }

        return [
            'supplier_id' => $supplierId,
            'variant_ids' => $variantIds,
            'courier' => $courierCode,
            'tracking_number' => $tracking,
        ];
    }

    private function persistedSupplierId(Order $order, string $marker): int
    {
        $supplierId = (int) $order->supplier_id;
        if ($supplierId <= 0) {
            throw new RuntimeException(
                'Load-test order '.$marker.' has no persisted supplier. Refusing to rebind it.'
            );
        }

        return $supplierId;
    }

    /**
     * @return list<int>
     */
    private function persistedVariantIds(Order $order, string $marker): array
    {
        $variantIds = [];
        foreach ($order->items as $item) {
            if (! $item instanceof OrderItem || (int) $item->order_id !== (int) $order->id) {
                throw new RuntimeException(
                    'Load-test order '.$marker.' has a product line that does not belong to it. Refusing to rebind it.'
                );
            }
            $variantId = (int) $item->product_variant_id;
            if ($variantId <= 0) {
                throw new RuntimeException(
                    'Load-test order '.$marker.' has a product line without a variant. Refusing to rebind it.'
                );
            }
            $variantIds[] = $variantId;
        }
        if ($variantIds === []) {
            throw new RuntimeException(
                'Load-test order '.$marker.' has no persisted product variants. Refusing to rebind it.'
            );
        }

        return $variantIds;
    }

    /**
     * @param  list<array<string, mixed>>  $specs
     * @param  array<string, mixed>  $protected
     * @return array<string, mixed>
     */
    private function validate(string $runId, array $specs, array $protected): array
    {
        $current = $this->protectedSnapshot();
        foreach (['batch_id', 'batch_status', 'invoice_id', 'payment_status', 'line_count', 'non_marker_orders', 'introducer_batches', 'reseller_batches'] as $key) {
            if ($current[$key] !== $protected[$key]) {
                throw new RuntimeException('Protected '.$key.' changed from '.$protected[$key].' to '.$current[$key].'.');
            }
        }

        $orders = $this->markerOrders($runId);
        if ($orders->count() !== LoadTestOrderPlan::ORDER_COUNT) {
            throw new RuntimeException('Run '.$runId.' has '.$orders->count().' orders.');
        }

        $byStatus = [];
        $byMarketMonth = [];
        $ids = [];
        foreach ($orders as $order) {
            $status = $order->status instanceof OrderStatus ? $order->status->value : (string) $order->status;
            $byStatus[$status] = ($byStatus[$status] ?? 0) + 1;
            $market = strtolower((string) $order->market_code_snapshot);
            $date = $this->businessDates->businessDateString($order->market, $order->created_at);
            $byMarketMonth[$market][substr($date, 0, 7)] = ($byMarketMonth[$market][substr($date, 0, 7)] ?? 0) + 1;
            $ids[] = (int) $order->id;
            $this->assertChronology($order);
        }

        $expected = $this->plan->summary($specs)['by_status'];
        foreach ($expected as $status => $count) {
            $actual = $byStatus[$status] ?? 0;
            if ($status === 'DELIVERED') {
                $actual = $byStatus['DELIVERED'] ?? 0;
            }
            if ($actual !== $count) {
                throw new RuntimeException($status.' validation count is '.$actual.', expected '.$count.'.');
            }
        }

        foreach (['lk', 'my'] as $market) {
            foreach (['2026-08', '2026-09', '2026-10'] as $month) {
                if (($byMarketMonth[$market][$month] ?? 0) < 1) {
                    throw new RuntimeException($market.' has no generated orders in '.$month.'.');
                }
            }
        }

        $itemOrders = OrderItem::query()->whereIn('order_id', $ids)->distinct()->count('order_id');
        if ($itemOrders !== LoadTestOrderPlan::ORDER_COUNT) {
            throw new RuntimeException('Not every generated order has items.');
        }

        $missingCost = OrderItem::query()
            ->whereIn('order_id', $ids)
            ->where(function ($query): void {
                $query->whereNull('unit_cost_snapshot')->orWhere('unit_cost_snapshot', '<=', 0);
            })
            ->count();
        if ($missingCost > 0) {
            throw new RuntimeException($missingCost.' generated order items have no positive cost snapshot.');
        }

        $deliveredIds = $orders
            ->filter(fn (Order $order): bool => ($order->status instanceof OrderStatus ? $order->status->value : (string) $order->status) === OrderStatus::DELIVERED->value)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $applications = CourierRemittanceApplication::query()->whereIn('order_id', $deliveredIds)->count();
        if ($applications !== count($deliveredIds)) {
            throw new RuntimeException('Delivered orders with remittance applications: '.$applications.' of '.count($deliveredIds).'.');
        }

        $earnings = ResellerEarningObligation::query()->whereIn('order_id', $deliveredIds)->count();
        if ($earnings !== count($deliveredIds)) {
            throw new RuntimeException('Delivered orders with earning obligations: '.$earnings.' of '.count($deliveredIds).'.');
        }

        $this->assertNoProtectedDeliveryDate($orders);
        $this->assertTrackingUnique($ids);

        return [
            'orders' => $orders->count(),
            'by_status' => $byStatus,
            'by_market_month' => $byMarketMonth,
            'remittance_applications' => $applications,
            'earning_obligations' => $earnings,
        ];
    }

    /**
     * @param  Collection<int, Order>  $orders
     */
    private function assertNoProtectedDeliveryDate($orders): void
    {
        foreach ($orders as $order) {
            if (strtolower((string) $order->market_code_snapshot) !== 'lk' || $order->delivered_at === null) {
                continue;
            }
            $date = $this->businessDates->businessDateString($order->market, $order->delivered_at);
            if ($date === '2026-10-14') {
                throw new RuntimeException('Generated Sri Lankan order '.$order->order_number.' was delivered on 2026-10-14.');
            }
        }
    }

    /**
     * @param  list<int>  $orderIds
     */
    private function assertTrackingUnique(array $orderIds): void
    {
        $seen = [];
        Shipment::query()
            ->whereIn('order_id', $orderIds)
            ->get(['courier_service_id', 'tracking_number'])
            ->each(function (Shipment $shipment) use (&$seen): void {
                $key = $shipment->courier_service_id.'|'.trim((string) $shipment->tracking_number);
                if (isset($seen[$key])) {
                    throw new RuntimeException('Duplicate tracking '.$key.'.');
                }
                $seen[$key] = true;
            });
    }

    private function assertChronology(Order $order): void
    {
        $previous = $order->created_at;
        $histories = OrderStatusHistory::query()
            ->where('order_id', $order->id)
            ->orderBy('id')
            ->get();

        foreach ($histories as $history) {
            if ($previous !== null && $history->created_at !== null && $history->created_at->lt($previous)) {
                throw new RuntimeException('Order '.$order->order_number.' has a status history before its previous timestamp.');
            }
            $previous = $history->created_at;
        }

        foreach (['confirmed_at', 'delivered_at', 'returned_at', 'cancelled_at'] as $column) {
            $value = $order->{$column};
            if ($value !== null && $order->created_at !== null && $value->lt($order->created_at)) {
                throw new RuntimeException('Order '.$order->order_number.' has '.$column.' before created_at.');
            }
        }
    }

    /**
     * @return Collection<int, Order>
     */
    private function markerOrders(string $runId)
    {
        return Order::query()
            ->with('market')
            ->where('legacy_order_number', 'like', $this->likePrefix($runId))
            ->get();
    }

    private function markerCount(string $runId): int
    {
        return Order::query()->where('legacy_order_number', 'like', $this->likePrefix($runId))->count();
    }

    private function nonMarkerOrderCount(): int
    {
        return Order::query()
            ->where(function ($query): void {
                $query->whereNull('legacy_order_number')
                    ->orWhere('legacy_order_number', 'not like', 'LOADTEST:%');
            })
            ->count();
    }

    private function likePrefix(string $runId): string
    {
        $prefix = LoadTestOrderPlan::MARKER_PREFIX.':'.$runId.':';

        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix).'%';
    }

    /**
     * @return array<string, mixed>
     */
    private function readManifest(string $path, string $runId): array
    {
        if (! is_file($path)) {
            return [
                'run_id' => $runId,
                'database' => LoadTestEnvironmentGuard::SHARED_DATABASE,
                'marker_prefix' => LoadTestOrderPlan::MARKER_PREFIX,
                'protected' => null,
                'bindings' => [],
                'orders' => [],
                'imports' => [],
                'completed' => false,
            ];
        }

        $decoded = json_decode((string) file_get_contents($path), true);
        if (! is_array($decoded) || ($decoded['run_id'] ?? null) !== $runId) {
            throw new RuntimeException('Manifest '.$path.' does not belong to run '.$runId.'.');
        }

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function writeManifest(string $path, array $manifest): void
    {
        $encoded = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (! is_string($encoded)) {
            throw new RuntimeException('Unable to encode the load-test manifest.');
        }

        $temporary = $path.'.tmp';
        try {
            $handle = fopen($temporary, 'wb');
        } catch (Throwable) {
            $handle = false;
        }
        if ($handle === false) {
            throw new RuntimeException('Unable to open a temporary load-test manifest.');
        }

        try {
            $this->writeManifestBytes($handle, $encoded);
            $this->writeManifestBytes($handle, PHP_EOL);
            if (! fflush($handle)) {
                throw new RuntimeException('Unable to flush the load-test manifest.');
            }
            if (function_exists('fsync') && ! fsync($handle)) {
                throw new RuntimeException('Unable to flush the load-test manifest.');
            }
        } catch (Throwable $exception) {
            fclose($handle);
            $this->deleteTemporaryManifest($temporary);
            if ($exception instanceof RuntimeException) {
                throw $exception;
            }

            throw new RuntimeException('Unable to write the load-test manifest.', 0, $exception);
        }

        if (! fclose($handle)) {
            $this->deleteTemporaryManifest($temporary);
            throw new RuntimeException('Unable to close the load-test manifest.');
        }

        $this->replaceManifest($temporary, $path);
    }

    /**
     * @param  resource  $handle
     */
    private function writeManifestBytes($handle, string $bytes): void
    {
        $length = strlen($bytes);
        $written = 0;
        while ($written < $length) {
            $pending = $written === 0 ? $bytes : substr($bytes, $written);
            $result = fwrite($handle, $pending);
            if (! is_int($result) || $result < 1) {
                throw new RuntimeException('Unable to write the load-test manifest.');
            }
            $written += $result;
        }
    }

    private function replaceManifest(string $temporary, string $path): void
    {
        if (! is_file($path)) {
            if (! rename($temporary, $path)) {
                $this->deleteTemporaryManifest($temporary);
                throw new RuntimeException('Unable to store the load-test manifest.');
            }

            return;
        }

        $backup = $path.'.bak';
        if (is_file($backup) && ! unlink($backup)) {
            $this->deleteTemporaryManifest($temporary);
            throw new RuntimeException('Unable to prepare the load-test manifest backup.');
        }

        if (! rename($path, $backup)) {
            $this->deleteTemporaryManifest($temporary);
            throw new RuntimeException('Unable to preserve the existing load-test manifest.');
        }

        if (! rename($temporary, $path)) {
            if (! rename($backup, $path)) {
                throw new RuntimeException('Unable to restore the load-test manifest after a failed replacement.');
            }
            $this->deleteTemporaryManifest($temporary);
            throw new RuntimeException('Unable to replace the load-test manifest.');
        }

        if (is_file($backup)) {
            unlink($backup);
        }
    }

    private function deleteTemporaryManifest(string $temporary): void
    {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }

    private function directory(string $outputDir): string
    {
        $path = $this->outputPath($outputDir);
        File::ensureDirectoryExists($path);

        return $path;
    }

    private function manifestFile(string $outputDir, string $runId): string
    {
        return $this->outputPath($outputDir).DIRECTORY_SEPARATOR.$runId.'.json';
    }

    private function outputPath(string $outputDir): string
    {
        return str_starts_with($outputDir, DIRECTORY_SEPARATOR) || preg_match('/^[A-Za-z]:[\\\\\\/]/', $outputDir) === 1
            ? $outputDir
            : base_path($outputDir);
    }
}
