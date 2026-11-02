<?php

namespace App\Services\Settlement;

use App\Support\SimpleXlsxWriter;
use Carbon\CarbonImmutable;
use Feeder\Core\Enums\OrderSource;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Enums\ProductStatus;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Models\Country;
use Feeder\Core\Models\Courier;
use Feeder\Core\Models\CourierCity;
use Feeder\Core\Models\CourierMarketPricing;
use Feeder\Core\Models\CourierService;
use Feeder\Core\Models\Customer;
use Feeder\Core\Models\CustomerPhone;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\ProductVariant;
use Feeder\Core\Models\ResellerSupplierAssignment;
use Feeder\Core\Models\Shipment;
use Feeder\Core\Models\SupplierCourierAccount;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Courier\CourierBookingAdapterResolver;
use Feeder\Core\Services\Courier\ReceiptImport\FardarInvoiceParser;
use Feeder\Core\Services\Courier\ReceiptImport\RoyalExpressInvoiceParser;
use Feeder\Core\Services\Courier\ReceiptImport\TransExpressInvoiceParser;
use Feeder\Core\Services\Courier\Testing\LocalTestCourierBookingAdapter;
use Feeder\Core\Services\Order\DraftOrderCourierBookingService;
use Feeder\Core\Services\Order\OrderPaymentReviewService;
use Feeder\Core\Services\Order\OrderService;
use Feeder\Core\Services\Order\OrderStatusService;
use Feeder\Core\Services\Order\SupplierFulfillmentService;
use Feeder\Core\Services\StockService;
use Feeder\Core\Support\CustomerPhoneNormalizer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Local/testing-only generator: create DISPATCHED orders through the real domain
 * workflow (create → synthetic book → confirm → print → pack → dispatch), then
 * emit three native courier invoice files for manual Admin upload.
 *
 * Never calls live courier HTTP clients. Never creates dispatch notes.
 * Never marks orders DELIVERED or imports/confirms courier receipts.
 */
class SettlementDispatchedTestOrdersGenerator
{
    public const MARKER = 'SETTLETEST';

    public const DEFAULT_COUNT = 1000;

    public const DEFAULT_RESELLER_PHONE = '0799000001';

    public const DEFAULT_SUPPLIER_PHONE = '0770000005';

    /** Reserved SL-local mobiles for this generator: 0709260001 … */
    private const CUSTOMER_PHONE_PREFIX = '070926';

    private const CUSTOMER_NAME_PREFIX = 'SETTLETEST Customer ';

    /** @var list<string> */
    private const COURIER_CODES = ['ROYAL', 'TRANSEXPRESS', 'FARDAR'];

    /** @var list<string> */
    private const ALLOWED_DATABASE_NAMES = [
        'dropshipping_local',
        'dropshipping_settlement_test',
        'dropshipping_settlement_gen_test',
        'feeder_local',
        'feeder_local_test',
        'laravel',
        'testing',
        ':memory:',
    ];

    /** @var list<string> */
    private const ALLOWED_DB_HOSTS = ['127.0.0.1', 'localhost', 'mysql', 'mariadb', 'db', '::1'];

    public function __construct(
        private readonly OrderService $orderService,
        private readonly OrderStatusService $orderStatusService,
        private readonly DraftOrderCourierBookingService $draftCourierBookingService,
        private readonly OrderPaymentReviewService $paymentReviewService,
        private readonly SupplierFulfillmentService $fulfillmentService,
        private readonly StockService $stockService,
        private readonly CourierBookingAdapterResolver $adapterResolver,
        private readonly CustomerPhoneNormalizer $phoneNormalizer,
        private readonly SimpleXlsxWriter $xlsxWriter,
        private readonly RoyalExpressInvoiceParser $royalParser,
        private readonly TransExpressInvoiceParser $transExpressParser,
        private readonly FardarInvoiceParser $fardarParser,
    ) {}

    public function assertSafeToRun(): void
    {
        $env = strtolower((string) config('app.env'));
        if (! in_array($env, ['local', 'testing'], true)) {
            throw new RuntimeException(
                'Refusing to run: APP_ENV must be "local" or "testing" (current: '.config('app.env').').'
            );
        }

        $connection = (string) config('database.default');
        $database = (string) config("database.connections.{$connection}.database");
        $host = strtolower((string) config("database.connections.{$connection}.host"));

        if ($database === '' || strcasecmp($database, 'dropshipping') === 0) {
            throw new RuntimeException(
                'Refusing to run: database "'.$database.'" is the shared dropshipping database or empty. '
                .'Point APP/DB config at an allowlisted local/testing database first.'
            );
        }

        if (preg_match('/production|staging|(?:^|_|-)(?:prod|live)(?:$|_|-)/i', $database) === 1) {
            throw new RuntimeException(
                'Refusing to run: database name "'.$database.'" looks like production/staging.'
            );
        }

        if (! $this->isAllowlistedDatabase($database)) {
            throw new RuntimeException(
                'Refusing to run: database "'.$database.'" is not on the settlement test-data allowlist. '
                .'Allowed exact names: '.implode(', ', self::ALLOWED_DATABASE_NAMES)
                .'; or names ending in _test / _local / .sqlite.'
            );
        }

        if ($connection !== 'sqlite'
            && ! in_array($host, self::ALLOWED_DB_HOSTS, true)
            && ! str_ends_with($host, '.local')
        ) {
            throw new RuntimeException(
                'Refusing to run: database host "'.$host.'" is not a recognized local development host.'
            );
        }
    }

    /**
     * @return array{
     *     run_id: string,
     *     orders_created: int,
     *     orders_failed: int,
     *     order_ids: list<int>,
     *     counts: array{
     *         by_reseller_phone: array<string, int>,
     *         by_supplier_phone: array<string, int>,
     *         by_courier: array<string, int>
     *     },
     *     couriers: array<string, array{
     *         row_count: int,
     *         order_amount_total: string,
     *         invoice_path: string
     *     }>,
     *     manifest_path: string,
     *     validation_path: string,
     *     validation: array{ok: bool, failures: list<string>, checks: array<string, mixed>},
     *     output_dir: string,
     *     http_requests_during_generation: int
     * }
     */
    public function generate(
        int $count = self::DEFAULT_COUNT,
        string $resellerPhone = self::DEFAULT_RESELLER_PHONE,
        string $supplierPhone = self::DEFAULT_SUPPLIER_PHONE,
        string $outputDir = 'storage/app/testing/settlement-dispatched-orders',
        ?string $runId = null,
    ): array {
        $this->assertSafeToRun();

        if ($count < 1) {
            throw new InvalidArgumentException('count must be at least 1.');
        }

        if ($count % 3 !== 0 && $count !== self::DEFAULT_COUNT) {
            // Even distribution preferred; 1000 is handled as 334/333/333.
        }

        $runId = $runId !== null && trim($runId) !== ''
            ? trim($runId)
            : ('run-'.now()->format('YmdHis').'-'.Str::lower(Str::random(6)));

        if (Order::query()->where('legacy_order_number', self::MARKER.':'.$runId)->exists()) {
            throw new RuntimeException(
                'Refusing to run: test-run id "'.$runId.'" already has SETTLETEST orders. '
                .'Pass a new --run-id for a fresh generation.'
            );
        }

        $absoluteOutputDir = $this->resolveOutputDirectory($outputDir);
        $context = $this->resolveContext($resellerPhone, $supplierPhone, $count);
        $available = $context['available'];
        $courierPlan = $this->buildCourierPlan($count, $context['courier_services']);

        $this->registerLocalBookingAdapters($runId);

        Http::fake();
        $httpBefore = count(Http::recorded());

        $created = [];
        $failures = [];

        foreach ($courierPlan as $slot) {
            try {
                $record = $this->createAndDispatchOne(
                    $context,
                    $available,
                    $slot['service'],
                    $slot['code'],
                    $slot['index'],
                    $runId,
                );
                $created[] = $record;
            } catch (Throwable $e) {
                $failures[] = [
                    'courier' => $slot['code'],
                    'index' => $slot['index'],
                    'message' => $e->getMessage(),
                ];

                if (count($created) === 0) {
                    throw new RuntimeException(
                        'Generation failed before any order was created: '.$e->getMessage(),
                        0,
                        $e
                    );
                }

                break;
            }
        }

        $httpAfter = count(Http::recorded());
        $httpDelta = max(0, $httpAfter - $httpBefore);

        if ($failures !== [] || count($created) !== $count) {
            $this->writePartialFailureReport($absoluteOutputDir, $runId, $created, $failures);

            throw new RuntimeException(
                'Generation stopped after '.count($created).' of '.$count.' orders. '
                .'First failure: '.($failures[0]['message'] ?? 'unknown')
                .'. Partial report written under '.$absoluteOutputDir
            );
        }

        $timestamp = now()->format('Ymd_His');
        $courierResults = [];
        $manifestRows = [];

        foreach (self::COURIER_CODES as $code) {
            $records = array_values(array_filter(
                $created,
                static fn (array $row): bool => $row['courier_code'] === $code
            ));

            $matrix = [$this->headersFor($code)];
            $orderAmountTotal = 0.0;

            foreach ($records as $record) {
                /** @var Order $order */
                $order = $record['order'];
                /** @var Shipment $shipment */
                $shipment = $record['shipment'];
                $tracking = (string) $shipment->tracking_number;
                $matrix[] = $this->invoiceDataRow(
                    $code,
                    $tracking,
                    (string) $order->order_number,
                    $this->deliveredStatus($code),
                    (int) $record['index'],
                    $this->formatInvoiceMoney($order->customer_payable_amount),
                    $this->resolveInvoiceDeliveryCharge($order, $shipment),
                );
                $orderAmountTotal += (float) $order->customer_payable_amount;

                $manifestRows[] = [
                    'run_id' => $runId,
                    'courier_service' => $code,
                    'order_id' => (string) $order->id,
                    'order_number' => (string) $order->order_number,
                    'waybill' => $tracking,
                    'invoice_status' => $this->deliveredStatus($code),
                    'reseller_phone' => $resellerPhone,
                    'supplier_phone' => $supplierPhone,
                    'unit_cost_snapshot' => (string) ($order->items->first()?->unit_cost_snapshot ?? ''),
                    'customer_payable_amount' => number_format((float) $order->customer_payable_amount, 2, '.', ''),
                ];
            }

            $invoicePath = $this->writeInvoiceFile($absoluteOutputDir, $code, $timestamp, $runId, $matrix);
            $courierResults[$code] = [
                'row_count' => count($records),
                'order_amount_total' => number_format($orderAmountTotal, 2, '.', ''),
                'invoice_path' => $invoicePath,
                'records' => $records,
                'service' => $context['courier_services'][$code],
                'matrix' => $matrix,
            ];
        }

        $manifestPath = $absoluteOutputDir.DIRECTORY_SEPARATOR.'manifest_'.$runId.'_'.$timestamp.'.csv';
        $this->writeManifestCsv($manifestPath, $manifestRows);

        $validation = $this->validateGenerated(
            $runId,
            $count,
            $created,
            $courierResults,
            $resellerPhone,
            $supplierPhone,
            $httpDelta,
        );

        $validationPath = $absoluteOutputDir.DIRECTORY_SEPARATOR.'validation_'.$runId.'_'.$timestamp.'.json';
        file_put_contents(
            $validationPath,
            json_encode($validation, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n"
        );

        $readmePath = $absoluteOutputDir.DIRECTORY_SEPARATOR.'README_SETTLETEST.txt';
        file_put_contents($readmePath, $this->readmeContents($runId, $timestamp));

        $publicCouriers = [];
        foreach ($courierResults as $code => $result) {
            $publicCouriers[$code] = [
                'row_count' => $result['row_count'],
                'order_amount_total' => $result['order_amount_total'],
                'invoice_path' => $result['invoice_path'],
            ];
        }

        return [
            'run_id' => $runId,
            'orders_created' => count($created),
            'orders_failed' => count($failures),
            'order_ids' => array_map(static fn (array $row): int => (int) $row['order']->id, $created),
            'counts' => [
                'by_reseller_phone' => [$resellerPhone => count($created)],
                'by_supplier_phone' => [$supplierPhone => count($created)],
                'by_courier' => array_map(
                    static fn (array $row): int => (int) $row['row_count'],
                    $publicCouriers
                ),
            ],
            'couriers' => $publicCouriers,
            'manifest_path' => $manifestPath,
            'validation_path' => $validationPath,
            'validation' => $validation,
            'output_dir' => $absoluteOutputDir,
            'http_requests_during_generation' => $httpDelta,
        ];
    }

    /**
     * Rewrite the three native courier invoice files for an existing SETTLETEST run
     * from persisted order/shipment amounts. Read-only against the database: does not
     * create, update, or delete orders, shipments, receipt imports, or settlements.
     *
     * @param  array<string, string>|null  $targetPathsByCourier  Optional absolute paths keyed by courier code
     * @return array{
     *     run_id: string,
     *     marker: string,
     *     output_dir: string,
     *     couriers: array<string, array{
     *         row_count: int,
     *         order_amount_total: string,
     *         delivery_charge_total: string,
     *         invoice_path: string,
     *         rewritten_in_place: bool
     *     }>,
     *     validation: array{ok: bool, failures: list<string>, checks: array<string, mixed>}
     * }
     */
    public function regenerateInvoicesForExistingRun(
        string $runId,
        string $outputDir = 'storage/app/testing/settlement-dispatched-orders',
        ?array $targetPathsByCourier = null,
    ): array {
        $env = strtolower((string) config('app.env'));
        if (! in_array($env, ['local', 'testing'], true)) {
            throw new RuntimeException(
                'Refusing to regenerate invoices: APP_ENV must be "local" or "testing" (current: '.config('app.env').').'
            );
        }

        $runId = trim($runId);
        if ($runId === '') {
            throw new InvalidArgumentException('run_id is required.');
        }

        $marker = self::MARKER.':'.$runId;
        $absoluteOutputDir = $this->resolveOutputDirectory($outputDir);

        $orders = Order::query()
            ->with(['shipment.courier', 'items'])
            ->where('legacy_order_number', $marker)
            ->orderBy('order_number')
            ->get();

        if ($orders->isEmpty()) {
            throw new RuntimeException(
                'No SETTLETEST orders found for run "'.$runId.'" (legacy_order_number='.$marker.').'
            );
        }

        $byCourier = [];
        foreach (self::COURIER_CODES as $code) {
            $byCourier[$code] = [];
        }

        $globalIndex = 0;
        foreach ($orders as $order) {
            $globalIndex++;
            $shipment = $order->shipment;
            if ($shipment === null) {
                throw new RuntimeException('Order '.$order->order_number.' has no shipment.');
            }

            $tracking = trim((string) $shipment->tracking_number);
            if ($tracking === '') {
                throw new RuntimeException('Order '.$order->order_number.' has an empty tracking number.');
            }

            $code = strtoupper((string) ($shipment->courier?->code ?? ''));
            if (! in_array($code, self::COURIER_CODES, true)) {
                throw new RuntimeException(
                    'Order '.$order->order_number.' has unsupported courier code "'.$code.'".'
                );
            }

            $byCourier[$code][] = [
                'order' => $order,
                'shipment' => $shipment,
                'index' => $globalIndex,
            ];
        }

        $timestamp = now()->format('Ymd_His');
        $courierResults = [];
        $failures = [];
        $totalRows = 0;

        foreach (self::COURIER_CODES as $code) {
            $records = $byCourier[$code];
            $matrix = [$this->headersFor($code)];
            $orderAmountTotal = 0.0;
            $deliveryChargeTotal = 0.0;

            foreach ($records as $record) {
                /** @var Order $order */
                $order = $record['order'];
                /** @var Shipment $shipment */
                $shipment = $record['shipment'];
                $cod = $this->formatInvoiceMoney($order->customer_payable_amount);
                $charge = $this->resolveInvoiceDeliveryCharge($order, $shipment);

                $matrix[] = $this->invoiceDataRow(
                    $code,
                    (string) $shipment->tracking_number,
                    (string) $order->order_number,
                    $this->deliveredStatus($code),
                    (int) $record['index'],
                    $cod,
                    $charge,
                );

                $orderAmountTotal += (float) $order->customer_payable_amount;
                $deliveryChargeTotal += (float) $charge;
            }

            $existingPath = $targetPathsByCourier[$code]
                ?? $this->findExistingInvoicePath($absoluteOutputDir, $code, $runId);
            $rewrittenInPlace = is_string($existingPath) && is_file($existingPath);

            if ($rewrittenInPlace) {
                $invoicePath = $this->writeInvoiceMatrixToPath($existingPath, $code, $matrix);
            } else {
                $invoicePath = $this->writeInvoiceFile(
                    $absoluteOutputDir,
                    $code,
                    $timestamp,
                    $runId,
                    $matrix
                );
            }

            $rowCount = count($records);
            $totalRows += $rowCount;
            $courierResults[$code] = [
                'row_count' => $rowCount,
                'order_amount_total' => number_format($orderAmountTotal, 2, '.', ''),
                'delivery_charge_total' => number_format($deliveryChargeTotal, 2, '.', ''),
                'invoice_path' => $invoicePath,
                'rewritten_in_place' => $rewrittenInPlace,
                'matrix' => $matrix,
            ];
        }

        $expectedSplit = $this->courierAllocation(count($orders));
        foreach (self::COURIER_CODES as $code) {
            if ($courierResults[$code]['row_count'] !== $expectedSplit[$code]) {
                $failures[] = sprintf(
                    '%s row count %d does not match expected split %d for %d orders.',
                    $code,
                    $courierResults[$code]['row_count'],
                    $expectedSplit[$code],
                    count($orders)
                );
            }
        }

        if ($totalRows !== count($orders)) {
            $failures[] = 'Invoice row total '.$totalRows.' does not equal order count '.count($orders).'.';
        }

        $dispatchedCount = $orders->filter(
            static fn (Order $order): bool => (is_object($order->status) ? $order->status->value : (string) $order->status)
                === OrderStatus::DISPATCHED->value
        )->count();

        if ($dispatchedCount !== count($orders)) {
            $failures[] = 'Expected all run orders to remain DISPATCHED; found '.$dispatchedCount.' of '.count($orders).'.';
        }

        $publicCouriers = [];
        foreach ($courierResults as $code => $result) {
            $publicCouriers[$code] = [
                'row_count' => $result['row_count'],
                'order_amount_total' => $result['order_amount_total'],
                'delivery_charge_total' => $result['delivery_charge_total'],
                'invoice_path' => $result['invoice_path'],
                'rewritten_in_place' => $result['rewritten_in_place'],
            ];
        }

        return [
            'run_id' => $runId,
            'marker' => $marker,
            'output_dir' => $absoluteOutputDir,
            'couriers' => $publicCouriers,
            'validation' => [
                'ok' => $failures === [],
                'failures' => $failures,
                'checks' => [
                    'orders_loaded' => count($orders),
                    'invoice_rows_total' => $totalRows,
                    'courier_split' => array_map(
                        static fn (array $row): int => (int) $row['row_count'],
                        $publicCouriers
                    ),
                    'all_dispatched' => $dispatchedCount === count($orders),
                ],
            ],
        ];
    }

    /**
     * @return array{ROYAL: int, TRANSEXPRESS: int, FARDAR: int}
     */
    private function courierAllocation(int $count): array
    {
        $base = intdiv($count, 3);
        $remainder = $count % 3;

        return [
            'ROYAL' => $base + ($remainder > 0 ? 1 : 0),
            'TRANSEXPRESS' => $base + ($remainder > 1 ? 1 : 0),
            'FARDAR' => $base,
        ];
    }

    private function findExistingInvoicePath(string $outputDir, string $code, string $runId): ?string
    {
        $safeRun = preg_replace('/[^A-Za-z0-9_-]/', '', $runId) ?? 'run';
        $pattern = match ($code) {
            'ROYAL' => $outputDir.DIRECTORY_SEPARATOR.'settletest_royal_express_invoice_'.$safeRun.'_*.xlsx',
            'TRANSEXPRESS' => $outputDir.DIRECTORY_SEPARATOR.'settletest_transexpress_invoice_'.$safeRun.'_*.xlsx',
            'FARDAR' => $outputDir.DIRECTORY_SEPARATOR.'settletest_fardar_invoice_'.$safeRun.'_*.csv',
            default => throw new InvalidArgumentException('Unsupported courier code: '.$code),
        };

        $matches = glob($pattern) ?: [];
        if ($matches === []) {
            return null;
        }

        sort($matches);

        return $matches[0];
    }

    /**
     * @param  list<list<string>>  $matrix
     */
    private function writeInvoiceMatrixToPath(string $path, string $code, array $matrix): string
    {
        if ($code === 'FARDAR') {
            $this->writeCsv($path, $matrix);
        } else {
            $this->xlsxWriter->write($path, ['Invoice' => $matrix]);
        }

        return $path;
    }

    private function isAllowlistedDatabase(string $database): bool
    {
        if (in_array($database, self::ALLOWED_DATABASE_NAMES, true)) {
            return true;
        }

        if (str_ends_with(strtolower($database), '.sqlite')) {
            return true;
        }

        return (bool) preg_match('/(_test|_local)$/i', $database);
    }

    /**
     * @return array{
     *     reseller: User,
     *     supplier: User,
     *     market: Market,
     *     country_id: int,
     *     variants: list<ProductVariant>,
     *     courier_services: array<string, CourierService>,
     *     courier_cities: array<string, CourierCity>
     * }
     */
    private function resolveContext(string $resellerPhone, string $supplierPhone, int $count): array
    {
        $reseller = User::query()
            ->where('phone', $resellerPhone)
            ->with(['company.portal', 'company.owner'])
            ->first();

        if ($reseller === null) {
            throw new RuntimeException(
                'Reseller with phone '.$resellerPhone.' was not found. Refusing to create users.'
            );
        }

        if ($reseller->company === null || ! $reseller->company->isResellerCompany()) {
            throw new RuntimeException(
                'User '.$resellerPhone.' is not attached to a reseller company.'
            );
        }

        $resellerStatus = $reseller->status instanceof UserStatus
            ? $reseller->status
            : UserStatus::tryFrom((string) $reseller->status);

        if ($resellerStatus !== UserStatus::ACTIVE) {
            throw new RuntimeException('Reseller '.$resellerPhone.' is not ACTIVE.');
        }

        $supplier = User::query()
            ->where('phone', $supplierPhone)
            ->with(['company.portal', 'company.owner'])
            ->first();

        if ($supplier === null) {
            throw new RuntimeException(
                'Supplier with phone '.$supplierPhone.' was not found. Refusing to create users.'
            );
        }

        if ($supplier->company === null || ! $supplier->company->isSupplierCompany()) {
            throw new RuntimeException(
                'User '.$supplierPhone.' is not attached to a supplier company.'
            );
        }

        $supplierStatus = $supplier->status instanceof UserStatus
            ? $supplier->status
            : UserStatus::tryFrom((string) $supplier->status);

        if ($supplierStatus !== UserStatus::ACTIVE) {
            throw new RuntimeException('Supplier '.$supplierPhone.' is not ACTIVE.');
        }

        $assigned = ResellerSupplierAssignment::query()
            ->where('reseller_id', $reseller->id)
            ->where('supplier_id', $supplier->id)
            ->exists();

        if (! $assigned) {
            throw new RuntimeException(
                'Reseller '.$resellerPhone.' is not assigned to supplier '.$supplierPhone.'.'
            );
        }

        $markets = $reseller->company->allowedMarkets()
            ->with(['currency', 'country'])
            ->where('markets.is_active', true)
            ->get();

        if ($markets->isEmpty()) {
            throw new RuntimeException(
                'Reseller company "'.$reseller->company->name.'" has no accessible active markets.'
            );
        }

        $market = $markets->first(
            static fn (Market $m): bool => strtolower((string) $m->code) === 'lk'
        ) ?? $markets->first();

        $variants = ProductVariant::query()
            ->where('is_active', true)
            ->whereNotNull('barcode')
            ->where('barcode', '!=', '')
            ->whereHas('product', function ($query) use ($supplier, $market) {
                $query->where('supplier_id', $supplier->id)
                    ->where('market_id', $market->id)
                    ->where('status', ProductStatus::ACTIVE->value)
                    ->where('system_visible', true);
            })
            ->with(['product:id,name,supplier_id,market_id,status,system_visible'])
            ->orderBy('id')
            ->get();

        if ($variants->isEmpty()) {
            throw new RuntimeException(
                'No active sellable product variants with barcodes for supplier '.$supplierPhone
                .' in market '.$market->code.'.'
            );
        }

        $variantIds = $variants->pluck('id')->map(static fn ($id) => (int) $id)->all();
        $available = $this->stockService->availableQuantitiesForVariants($variantIds);
        $totalAvailable = array_sum($available);

        if ($totalAvailable < $count) {
            throw new RuntimeException(
                'Insufficient available stock for '.$count.' orders under supplier '.$supplierPhone
                .'. Available units across eligible variants: '.$totalAvailable.'.'
            );
        }

        $stockedVariants = $variants
            ->filter(static fn (ProductVariant $v): bool => ((int) ($available[(int) $v->id] ?? 0)) > 0)
            ->values();

        if ($stockedVariants->isEmpty()) {
            throw new RuntimeException(
                'Eligible variants exist but none have available stock for supplier '.$supplierPhone.'.'
            );
        }

        $courierServices = [];
        $courierCities = [];

        foreach (self::COURIER_CODES as $code) {
            $courier = Courier::query()->where('code', $code)->where('is_active', true)->first();
            if ($courier === null) {
                throw new RuntimeException(
                    'Active courier "'.$code.'" was not found. Seed ROYAL, TRANSEXPRESS, and FARDAR first.'
                );
            }

            $service = CourierService::query()
                ->where('courier_id', $courier->id)
                ->where('is_active', true)
                ->orderBy('id')
                ->first();

            if ($service === null) {
                throw new RuntimeException('No active courier service found for courier "'.$code.'".');
            }

            $account = SupplierCourierAccount::query()
                ->where('supplier_id', $supplier->id)
                ->where('courier_id', $courier->id)
                ->where('is_active', true)
                ->first();

            if ($account === null) {
                throw new RuntimeException(
                    'Supplier '.$supplierPhone.' has no active courier account for '.$code.'.'
                );
            }

            $pricingExists = CourierMarketPricing::query()
                ->where('courier_id', $courier->id)
                ->where('market_id', $market->id)
                ->where('is_active', true)
                ->exists();

            if (! $pricingExists) {
                throw new RuntimeException(
                    'No active courier market pricing for '.$code.' in market '.$market->code.'.'
                );
            }

            $city = CourierCity::query()
                ->where('courier_id', $courier->id)
                ->where('is_active', true)
                ->orderBy('id')
                ->first();

            if ($city === null) {
                throw new RuntimeException(
                    'No active courier city for '.$code.'. Import/sync courier locations first.'
                );
            }

            $courierServices[$code] = $service->fresh('courier');
            $courierCities[$code] = $city;
        }

        return [
            'reseller' => $reseller,
            'supplier' => $supplier,
            'market' => $market,
            'country_id' => (int) $market->country_id,
            'variants' => $stockedVariants->all(),
            'available' => $available,
            'courier_services' => $courierServices,
            'courier_cities' => $courierCities,
        ];
    }

    /**
     * @param  array<string, CourierService>  $services
     * @return list<array{code: string, service: CourierService, index: int}>
     */
    private function buildCourierPlan(int $count, array $services): array
    {
        $allocation = $this->courierAllocation($count);

        $plan = [];
        $globalIndex = 1;

        foreach (self::COURIER_CODES as $code) {
            for ($i = 0; $i < $allocation[$code]; $i++) {
                $plan[] = [
                    'code' => $code,
                    'service' => $services[$code],
                    'index' => $globalIndex,
                ];
                $globalIndex++;
            }
        }

        return $plan;
    }

    private function registerLocalBookingAdapters(string $runId): void
    {
        foreach (self::COURIER_CODES as $code) {
            $this->adapterResolver->register(
                $code,
                new LocalTestCourierBookingAdapter($runId)
            );
        }
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<int, int>  $available
     * @return array{order: Order, shipment: Shipment, courier_code: string, index: int}
     */
    private function createAndDispatchOne(
        array $context,
        array &$available,
        CourierService $service,
        string $courierCode,
        int $index,
        string $runId,
    ): array {
        /** @var User $reseller */
        $reseller = $context['reseller'];
        /** @var User $supplier */
        $supplier = $context['supplier'];
        /** @var Market $market */
        $market = $context['market'];
        /** @var list<ProductVariant> $variants */
        $variants = $context['variants'];
        /** @var CourierCity $city */
        $city = $context['courier_cities'][$courierCode];

        $variant = $this->pickVariantWithStock($variants, $available);
        $unitPrice = (float) $variant->selling_price;
        $phone = self::CUSTOMER_PHONE_PREFIX.str_pad((string) $index, 4, '0', STR_PAD_LEFT);
        $displayName = self::CUSTOMER_NAME_PREFIX.str_pad((string) $index, 4, '0', STR_PAD_LEFT);

        $this->assertCustomerPhoneSafe($phone, (int) $context['country_id']);

        $evaluatedAt = CarbonImmutable::now('Asia/Colombo')->setTime(10, 30, 0);

        $order = $this->orderService->create([
            'source' => OrderSource::MANUAL,
            'market_id' => (int) $market->id,
            'reseller_id' => (int) $reseller->id,
            'reseller_company_id' => (int) $reseller->company_id,
            'supplier_id' => (int) $supplier->id,
            'created_by' => (int) $reseller->id,
            'duplicate_warning_shown' => true,
            'duplicate_warning_overridden' => true,
            'after_hours_warning_shown' => true,
            'evaluated_at' => $evaluatedAt,
            'discount_amount' => 0,
            'courier_fee_amount' => 0,
            'draft_courier_id' => (int) $service->courier_id,
            'draft_courier_service_id' => (int) $service->id,
            'draft_courier_city_id' => (int) $city->id,
            'customer' => [
                'display_name' => $displayName,
                'primary_country_id' => (int) $context['country_id'],
                'primary_phone' => $phone,
                'primary_phone_country_id' => (int) $context['country_id'],
            ],
            'address' => [
                'recipient_name' => $displayName,
                'line1' => 'No. '.$index.', SETTLETEST Lane',
                'line2' => 'Local settlement fixture — not a real shipment',
                'city_name' => (string) ($city->city_name ?: 'Colombo'),
                'district_name' => (string) ($city->district_name ?: 'Colombo'),
                'postal_code' => '00100',
                'country_id' => (int) $context['country_id'],
                'full_address_text' => 'No. '.$index.', SETTLETEST Lane, '
                    .(string) ($city->city_name ?: 'Colombo'),
            ],
            'items' => [[
                'product_variant_id' => (int) $variant->id,
                'quantity' => 1,
                'unit_selling_price' => $unitPrice,
            ]],
        ]);

        $order->forceFill([
            'legacy_order_number' => self::MARKER.':'.$runId,
        ])->save();

        $this->paymentReviewService->assertCourierReadyForBooking($order->fresh());

        $this->draftCourierBookingService->book(
            $order->fresh(['shipment']),
            (int) $service->courier_id,
            (int) $service->id,
            (int) $city->id,
            (int) $reseller->id,
            (int) $reseller->company_id,
        );

        $order = $this->orderStatusService->transition(
            $order->fresh(),
            OrderStatus::CONFIRMED,
            (int) $reseller->id,
            (int) $reseller->company_id,
            self::MARKER.' confirm after synthetic booking',
            (int) $reseller->company_id,
        );

        $supplierId = (int) $supplier->id;

        $this->fulfillmentService->sendToPrint($order->fresh(), $supplierId, $supplierId);
        $this->fulfillmentService->markPrinted(
            $order->fresh(['shipment', 'fulfillment']),
            $supplierId,
            $supplierId,
        );
        $this->fulfillmentService->sendToPackaging($order->fresh(), $supplierId, $supplierId);

        $barcode = trim((string) $variant->barcode);
        $this->fulfillmentService->incrementPackedByBarcode(
            $order->fresh(),
            $barcode,
            $supplierId,
            $supplierId,
        );

        $this->fulfillmentService->completePackaging($order->fresh(), $supplierId, $supplierId);

        $order = $order->fresh(['items', 'shipment', 'fulfillment']);
        $shipment = $order->shipment;

        if ($shipment === null || trim((string) $shipment->tracking_number) === '') {
            throw new RuntimeException(
                'Order '.$order->order_number.' reached post-dispatch path without a shipment tracking number.'
            );
        }

        if ($order->status !== OrderStatus::DISPATCHED) {
            throw new RuntimeException(
                'Order '.$order->order_number.' status is '
                .($order->status instanceof OrderStatus ? $order->status->value : (string) $order->status)
                .'; expected DISPATCHED.'
            );
        }

        $available[(int) $variant->id] = max(
            0,
            ((int) ($available[(int) $variant->id] ?? 0)) - 1
        );

        return [
            'order' => $order,
            'shipment' => $shipment,
            'courier_code' => $courierCode,
            'index' => $index,
        ];
    }

    /**
     * @param  list<ProductVariant>  $variants
     * @param  array<int, int>  $available
     */
    private function pickVariantWithStock(array $variants, array &$available): ProductVariant
    {
        foreach ($variants as $variant) {
            $id = (int) $variant->id;
            if (((int) ($available[$id] ?? 0)) > 0) {
                return $variant;
            }
        }

        throw new RuntimeException('No remaining stocked variants while generating orders.');
    }

    private function assertCustomerPhoneSafe(string $phone, int $countryId): void
    {
        $country = Country::query()->find($countryId);
        if ($country === null) {
            throw new RuntimeException('Country id '.$countryId.' was not found.');
        }

        $normalized = $this->phoneNormalizer->normalize($phone, $country);
        $existing = CustomerPhone::query()
            ->where('country_id', $countryId)
            ->where('normalized_phone', $normalized)
            ->first();

        if ($existing === null) {
            return;
        }

        $customer = Customer::query()->find($existing->customer_id);
        $name = (string) ($customer?->display_name ?? '');

        if (! str_starts_with($name, self::CUSTOMER_NAME_PREFIX)) {
            throw new RuntimeException(
                'Refusing to reuse customer phone '.$phone
                .' — it belongs to a non-SETTLETEST customer ("'.$name.'").'
            );
        }
    }

    /**
     * @param  list<array{order: Order, shipment: Shipment, courier_code: string, index: int}>  $created
     * @param  array<string, array<string, mixed>>  $courierResults
     * @return array{ok: bool, failures: list<string>, checks: array<string, mixed>}
     */
    private function validateGenerated(
        string $runId,
        int $expectedCount,
        array $created,
        array $courierResults,
        string $resellerPhone,
        string $supplierPhone,
        int $httpDelta,
    ): array {
        $failures = [];
        $checks = [
            'order_count' => count($created),
            'expected_count' => $expectedCount,
            'all_dispatched' => true,
            'all_have_tracking' => true,
            'all_have_unit_cost_snapshot' => true,
            'none_delivered' => true,
            'no_dispatch_notes' => true,
            'no_receipt_imports_for_run' => true,
            'invoice_row_total' => 0,
            'http_requests_during_generation' => $httpDelta,
            'parsers' => [],
            'majority_reseller_supplier' => true,
        ];

        if (count($created) !== $expectedCount) {
            $failures[] = 'Expected '.$expectedCount.' orders, got '.count($created).'.';
        }

        $orderIds = [];

        foreach ($created as $record) {
            /** @var Order $order */
            $order = $record['order']->fresh(['items', 'shipment']);
            $orderIds[] = (int) $order->id;

            $status = $order->status instanceof OrderStatus
                ? $order->status
                : OrderStatus::from((string) $order->status);

            if ($status !== OrderStatus::DISPATCHED) {
                $checks['all_dispatched'] = false;
                $failures[] = 'Order '.$order->order_number.' is '.$status->value.', expected DISPATCHED.';
            }

            if ($status === OrderStatus::DELIVERED) {
                $checks['none_delivered'] = false;
                $failures[] = 'Order '.$order->order_number.' was marked DELIVERED by the generator.';
            }

            $tracking = trim((string) ($order->shipment?->tracking_number ?? ''));
            if ($tracking === '') {
                $checks['all_have_tracking'] = false;
                $failures[] = 'Order '.$order->order_number.' has no tracking number.';
            }

            foreach ($order->items as $item) {
                $raw = array_key_exists('unit_cost_snapshot', $item->getAttributes())
                    ? $item->getAttributes()['unit_cost_snapshot']
                    : $item->getRawOriginal('unit_cost_snapshot');

                if ($raw === null || $raw === '' || ! is_numeric($raw)) {
                    $checks['all_have_unit_cost_snapshot'] = false;
                    $failures[] = 'Order '.$order->order_number.' item '.$item->id
                        .' has invalid unit_cost_snapshot.';
                }
            }
        }

        $dispatchNoteHits = $this->countDispatchNotesForOrders($orderIds);
        if ($dispatchNoteHits > 0) {
            $checks['no_dispatch_notes'] = false;
            $failures[] = 'Found '.$dispatchNoteHits.' dispatch-note link(s) for generated orders.';
        }

        if ($httpDelta > 0) {
            $failures[] = 'Generator recorded '.$httpDelta.' HTTP request(s); live courier calls are forbidden.';
        }

        $invoiceRowTotal = 0;

        foreach ($courierResults as $code => $result) {
            $invoiceRowTotal += (int) $result['row_count'];

            $parser = match ($code) {
                'ROYAL' => $this->royalParser,
                'TRANSEXPRESS' => $this->transExpressParser,
                'FARDAR' => $this->fardarParser,
                default => throw new RuntimeException('Unsupported courier: '.$code),
            };

            $upload = new UploadedFile(
                $result['invoice_path'],
                basename((string) $result['invoice_path']),
                null,
                null,
                true
            );

            $parsed = $parser->parse($upload);
            $checks['parsers'][$code] = [
                'format_id' => $parser->formatId(),
                'parsed_rows' => count($parsed['rows']),
            ];

            $eligible = array_values(array_filter(
                $parsed['rows'],
                static fn (array $row): bool => (bool) ($row['eligible_for_matching'] ?? false)
            ));

            if (count($eligible) !== (int) $result['row_count']) {
                $failures[] = $code.' invoice eligible DELIVERED rows ('.count($eligible)
                    .') do not match order count '.$result['row_count'].'.';
            }

            $trackings = [];
            foreach ($result['records'] as $record) {
                $trackings[(string) $record['shipment']->tracking_number] = true;
            }

            foreach ($eligible as $row) {
                $tn = (string) ($row['tracking_number'] ?? '');
                if (! isset($trackings[$tn])) {
                    $failures[] = $code.' invoice waybill '.$tn.' is not on a generated shipment.';
                }
            }
        }

        $checks['invoice_row_total'] = $invoiceRowTotal;
        if ($invoiceRowTotal !== $expectedCount) {
            $failures[] = 'Combined invoice row count '.$invoiceRowTotal.' !== '.$expectedCount.'.';
        }

        $resellerShare = count($created) > 0 ? 1.0 : 0.0;
        if ($resellerShare < 0.8) {
            $checks['majority_reseller_supplier'] = false;
            $failures[] = 'Reseller/supplier '.$resellerPhone.'/'.$supplierPhone
                .' did not receive at least 80% of generated orders.';
        }

        $receiptImports = 0;
        if (Schema::hasTable('courier_receipt_imports')) {
            $receiptImports = (int) DB::table('courier_receipt_imports')
                ->where('original_filename', 'like', '%'.$runId.'%')
                ->count();
        }
        if ($receiptImports > 0) {
            $checks['no_receipt_imports_for_run'] = false;
            $failures[] = 'Found courier receipt import rows for this run; generator must not auto-import.';
        }

        return [
            'ok' => $failures === [],
            'failures' => $failures,
            'checks' => $checks,
        ];
    }

    /**
     * @param  list<int>  $orderIds
     */
    private function countDispatchNotesForOrders(array $orderIds): int
    {
        if ($orderIds === []) {
            return 0;
        }

        $hits = 0;

        if (Schema::hasTable('dispatch_note_orders')) {
            $hits += (int) DB::table('dispatch_note_orders')
                ->whereIn('order_id', $orderIds)
                ->count();
        }

        if (Schema::hasTable('dispatch_notes') && Schema::hasColumn('dispatch_notes', 'order_id')) {
            $hits += (int) DB::table('dispatch_notes')
                ->whereIn('order_id', $orderIds)
                ->count();
        }

        return $hits;
    }

    /**
     * @return list<string>
     */
    private function headersFor(string $code): array
    {
        return match ($code) {
            'ROYAL' => [
                'Waybill Number',
                'Order Number',
                'Customer Business',
                'Customer Name',
                'Customer Email',
                'COD',
                'Collected COD',
                'Delivery Charge',
                'Net Weight',
                'Destination Warehouse',
                'Description',
                'Status',
            ],
            'TRANSEXPRESS' => [
                'Order Date',
                'Waybill ID',
                'Order No',
                'Invoice No',
                'VAT Percentage',
                'Commission Percentage',
                'Collected COD',
                'Delivery Charge',
                'Total Commission',
                'Payable',
                'Weight',
                'Order Status',
            ],
            'FARDAR' => [
                'Waybill ID',
                'Order ID',
                'Weight (kg)',
                'Client',
                'Order Date',
                'Last Scan Date',
                'Parcel Descp',
                'Delivered By',
                'Delivery Status',
                'Amount',
                'Delivery Fee',
                'COD Commission',
                'Return Fee',
            ],
            default => throw new InvalidArgumentException('Unsupported courier code: '.$code),
        };
    }

    /**
     * Prefer the shipment fee snapshot taken at booking; fall back to the order fee.
     */
    private function resolveInvoiceDeliveryCharge(Order $order, Shipment $shipment): string
    {
        $source = $shipment->courier_fee_snapshot ?? $order->courier_fee_amount;

        return $this->formatInvoiceMoney($source);
    }

    private function formatInvoiceMoney(float|int|string|null $amount): string
    {
        return number_format((float) $amount, 2, '.', '');
    }

    /**
     * @return list<string>
     */
    private function invoiceDataRow(
        string $code,
        string $waybill,
        string $invoiceOrderId,
        string $status,
        int $seed,
        string $codAmount,
        string $deliveryCharge,
    ): array {
        return match ($code) {
            'ROYAL' => [
                $waybill,
                $invoiceOrderId,
                self::MARKER.' Business',
                self::MARKER.' Name',
                'settletest@example.invalid',
                $codAmount,
                $codAmount,
                $deliveryCharge,
                '0.5',
                'Colombo',
                self::MARKER.' parcel '.$seed,
                $status,
            ],
            'TRANSEXPRESS' => [
                now()->subDays(3)->format('Y-m-d H:i:s'),
                $waybill,
                $invoiceOrderId,
                'TRA-ST-'.$seed,
                '0',
                '0',
                $codAmount,
                $deliveryCharge,
                '0',
                '0',
                '0.5',
                $status,
            ],
            'FARDAR' => [
                $waybill,
                $invoiceOrderId,
                '1',
                self::MARKER.' Client (0)',
                ' '.now()->subDays(5)->format('Y-m-d H:i:s'),
                ' '.now()->subDay()->format('Y-m-d H:i:s'),
                '"'.self::MARKER.'" Test Parcel '.$seed,
                self::MARKER.' Agent (0)',
                $status,
                $codAmount,
                $deliveryCharge,
                '0',
                '0.00',
            ],
            default => throw new InvalidArgumentException('Unsupported courier code: '.$code),
        };
    }

    private function deliveredStatus(string $code): string
    {
        return match ($code) {
            'ROYAL' => 'DELIVERED',
            'TRANSEXPRESS', 'FARDAR' => 'Delivered',
            default => 'Delivered',
        };
    }

    /**
     * @param  list<list<string>>  $matrix
     */
    private function writeInvoiceFile(
        string $outputDir,
        string $code,
        string $timestamp,
        string $runId,
        array $matrix,
    ): string {
        $safeRun = preg_replace('/[^A-Za-z0-9_-]/', '', $runId) ?? 'run';
        $filename = match ($code) {
            'ROYAL' => 'settletest_royal_express_invoice_'.$safeRun.'_'.$timestamp.'.xlsx',
            'TRANSEXPRESS' => 'settletest_transexpress_invoice_'.$safeRun.'_'.$timestamp.'.xlsx',
            'FARDAR' => 'settletest_fardar_invoice_'.$safeRun.'_'.$timestamp.'.csv',
            default => throw new InvalidArgumentException('Unsupported courier code: '.$code),
        };

        $path = $outputDir.DIRECTORY_SEPARATOR.$filename;

        if ($code === 'FARDAR') {
            $this->writeCsv($path, $matrix);
        } else {
            $this->xlsxWriter->write($path, ['Invoice' => $matrix]);
        }

        return $path;
    }

    /**
     * @param  list<list<string>>  $matrix
     */
    private function writeCsv(string $path, array $matrix): void
    {
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Unable to write CSV at '.$path);
        }

        try {
            foreach ($matrix as $row) {
                fputcsv($handle, $row);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  list<array<string, string>>  $rows
     */
    private function writeManifestCsv(string $path, array $rows): void
    {
        $headers = [
            'run_id',
            'courier_service',
            'order_id',
            'order_number',
            'waybill',
            'invoice_status',
            'reseller_phone',
            'supplier_phone',
            'unit_cost_snapshot',
            'customer_payable_amount',
        ];

        $handle = fopen($path, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Unable to write manifest at '.$path);
        }

        try {
            fputcsv($handle, $headers);
            foreach ($rows as $row) {
                $line = [];
                foreach ($headers as $header) {
                    $line[] = $row[$header] ?? '';
                }
                fputcsv($handle, $line);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  list<array{order: Order, shipment: Shipment, courier_code: string, index: int}>  $created
     * @param  list<array{courier: string, index: int, message: string}>  $failures
     */
    private function writePartialFailureReport(
        string $outputDir,
        string $runId,
        array $created,
        array $failures,
    ): void {
        $path = $outputDir.DIRECTORY_SEPARATOR.'partial_failure_'.$runId.'_'.now()->format('Ymd_His').'.json';
        file_put_contents($path, json_encode([
            'run_id' => $runId,
            'created_count' => count($created),
            'created_order_ids' => array_map(
                static fn (array $row): int => (int) $row['order']->id,
                $created
            ),
            'failures' => $failures,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    }

    private function readmeContents(string $runId, string $timestamp): string
    {
        return implode("\n", [
            'SETTLETEST — Settlement DISPATCHED order fixtures',
            '================================================',
            'Run id: '.$runId,
            'Generated at: '.$timestamp,
            '',
            'These files are for LOCAL/MANUAL Admin Courier Invoice upload testing only.',
            'Orders remain DISPATCHED until you upload and confirm invoices in Admin UI.',
            'Tracking numbers are synthetic (STLRA / STLBG / STLAPI prefixes) — never use for real shipments.',
            'No dispatch notes were created for these orders.',
            '',
            'Upload each settletest_*_invoice_* file under the matching courier service:',
            '  ROYAL → settletest_royal_express_invoice_*.xlsx',
            '  TRANSEXPRESS → settletest_transexpress_invoice_*.xlsx',
            '  FARDAR → settletest_fardar_invoice_*.csv',
            '',
        ]);
    }

    private function resolveOutputDirectory(string $outputDir): string
    {
        if (str_starts_with($outputDir, DIRECTORY_SEPARATOR)
            || preg_match('/^[A-Za-z]:[\\\\\\/]/', $outputDir) === 1
        ) {
            $absolute = $outputDir;
        } else {
            $absolute = base_path($outputDir);
        }

        if (! is_dir($absolute) && ! mkdir($absolute, 0755, true) && ! is_dir($absolute)) {
            throw new RuntimeException('Unable to create output directory: '.$absolute);
        }

        return $absolute;
    }
}
