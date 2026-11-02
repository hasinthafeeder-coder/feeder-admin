<?php

namespace App\Services\Payment;

use App\Support\SimpleXlsxWriter;
use Feeder\Core\Enums\CompanyStatus;
use Feeder\Core\Enums\CourierReceiptImportRowMatchResult;
use Feeder\Core\Enums\OrderSource;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\ProductStatus;
use Feeder\Core\Enums\ShipmentStatus;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\Country;
use Feeder\Core\Models\Courier;
use Feeder\Core\Models\CourierCity;
use Feeder\Core\Models\CourierService;
use Feeder\Core\Models\Customer;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\OrderItem;
use Feeder\Core\Models\OrderStatusHistory;
use Feeder\Core\Models\Portal;
use Feeder\Core\Models\Product;
use Feeder\Core\Models\ProductCategory;
use Feeder\Core\Models\ProductVariant;
use Feeder\Core\Models\Shipment;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Courier\ReceiptImport\CourierReceiptImportMatcher;
use Feeder\Core\Services\Courier\ReceiptImport\FardarInvoiceParser;
use Feeder\Core\Services\Courier\ReceiptImport\RoyalExpressInvoiceParser;
use Feeder\Core\Services\Courier\ReceiptImport\TransExpressInvoiceParser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Local/testing-only fixture generator for Admin Courier Payment Update preview.
 *
 * Creates identifiable COURIERTEST DISPATCHED orders + shipments (no courier APIs,
 * no stock mutations, no financial side effects) and matching native invoices.
 * Repeat-safe: existing COURIERTEST order numbers are reused, never duplicated.
 */
class CourierPaymentUpdateTestDataGenerator
{
    public const MARKER = 'COURIERTEST';

    public const DEFAULT_PER_COURIER = 75;

    public const NON_DELIVERED_PER_COURIER = 5;

    /** Reserved synthetic phones for this generator (avoids DummyOrderSeeder / import fixtures). */
    private const PHONE_PREFIX = '070924';

    /** @var list<string> */
    private const COURIER_CODES = ['ROYAL', 'TRANSEXPRESS', 'FARDAR'];

    /** @var array<string, string> */
    private const ORDER_NUMBER_SLUG = [
        'ROYAL' => 'ROYAL',
        'TRANSEXPRESS' => 'TX',
        'FARDAR' => 'FARDAR',
    ];

    /** @var array<string, string> */
    private const WAYBILL_PREFIX = [
        'ROYAL' => 'CTRA',
        'TRANSEXPRESS' => 'CTBG',
        'FARDAR' => 'CTAPI',
    ];

    public function __construct(
        private readonly SimpleXlsxWriter $xlsxWriter,
        private readonly CourierReceiptImportMatcher $matcher,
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

        if ($database === '' || preg_match('/production|staging|(?:^|_|-)(?:prod|live)(?:$|_|-)/i', $database) === 1) {
            throw new RuntimeException(
                'Refusing to run: database name "'.$database.'" is missing or looks like production/staging.'
            );
        }

        $allowedHosts = ['127.0.0.1', 'localhost', 'mysql', 'mariadb', 'db', '::1'];
        if (! in_array($host, $allowedHosts, true) && ! str_ends_with($host, '.local')) {
            throw new RuntimeException(
                'Refusing to run: database host "'.$host.'" is not a recognized local development host.'
            );
        }
    }

    /**
     * @return array{
     *     orders_created: int,
     *     orders_reused: int,
     *     couriers: array<string, array{
     *         orders: int,
     *         invoice_rows: int,
     *         delivered_rows: int,
     *         non_delivered_rows: int,
     *         invoice_path: string
     *     }>,
     *     manifest_path: string,
     *     validation_path: string,
     *     validation: array{ok: bool, failures: list<string>, checks: array<string, mixed>},
     *     output_dir: string
     * }
     */
    public function generate(int $perCourier = self::DEFAULT_PER_COURIER, string $outputDir = 'storage/app/testing/courier-update'): array
    {
        $this->assertSafeToRun();

        if ($perCourier < 1) {
            throw new InvalidArgumentException('per-courier must be at least 1.');
        }

        if ($perCourier < self::NON_DELIVERED_PER_COURIER + 2) {
            throw new InvalidArgumentException(
                'per-courier must be at least '.(self::NON_DELIVERED_PER_COURIER + 2)
                .' so delivered, non-delivered, and edge-case waybills can be allocated.'
            );
        }

        $absoluteOutputDir = $this->resolveOutputDirectory($outputDir);
        $context = $this->resolveFixtureContext();
        $services = $this->resolveCourierServices();

        $ordersCreated = 0;
        $ordersReused = 0;
        $courierPayloads = [];
        $manifestRows = [];

        DB::transaction(function () use (
            $perCourier,
            $context,
            $services,
            &$ordersCreated,
            &$ordersReused,
            &$courierPayloads,
            &$manifestRows,
        ): void {
            foreach (self::COURIER_CODES as $code) {
                $service = $services[$code];
                $records = [];

                for ($index = 1; $index <= $perCourier; $index++) {
                    $orderNumber = $this->orderNumber($code, $index);
                    $existing = Order::query()
                        ->where('order_number', $orderNumber)
                        ->first();

                    if ($existing !== null) {
                        $this->assertExistingIsCourierTestOrder($existing);
                        $shipment = Shipment::query()->where('order_id', $existing->id)->first();
                        if ($shipment === null || trim((string) $shipment->tracking_number) === '') {
                            throw new RuntimeException(
                                'Existing COURIERTEST order '.$orderNumber.' is missing a shipment tracking number.'
                            );
                        }
                        $ordersReused++;
                        $records[] = [
                            'order' => $existing,
                            'shipment' => $shipment,
                            'index' => $index,
                        ];

                        continue;
                    }

                    $created = $this->createDispatchedOrder(
                        $context,
                        $service,
                        $code,
                        $index,
                        $orderNumber,
                    );
                    $ordersCreated++;
                    $records[] = [
                        'order' => $created['order'],
                        'shipment' => $created['shipment'],
                        'index' => $index,
                    ];
                }

                $courierPayloads[$code] = [
                    'service' => $service,
                    'records' => $records,
                ];
            }
        });

        $timestamp = now()->format('Ymd_His');
        $courierResults = [];

        foreach (self::COURIER_CODES as $code) {
            $payload = $courierPayloads[$code];
            /** @var list<array{order: Order, shipment: Shipment, index: int}> $records */
            $records = $payload['records'];
            $invoiceBuild = $this->buildInvoiceMatrix($code, $records, $courierPayloads);
            $invoicePath = $this->writeInvoiceFile($absoluteOutputDir, $code, $timestamp, $invoiceBuild['matrix']);

            foreach ($invoiceBuild['manifest'] as $row) {
                $manifestRows[] = $row;
            }

            $courierResults[$code] = [
                'orders' => count($records),
                'invoice_rows' => count($invoiceBuild['matrix']) - 1, // exclude header; blank rows still counted in matrix
                'delivered_rows' => $invoiceBuild['delivered_rows'],
                'non_delivered_rows' => $invoiceBuild['non_delivered_rows'],
                'invoice_path' => $invoicePath,
                'edge_cases' => $invoiceBuild['edge_cases'],
                'records' => $records,
                'service' => $payload['service'],
                'matrix' => $invoiceBuild['matrix'],
            ];
        }

        $manifestPath = $absoluteOutputDir.DIRECTORY_SEPARATOR.'manifest_'.$timestamp.'.csv';
        $this->writeManifestCsv($manifestPath, $manifestRows);

        $validation = $this->validateGenerated($courierResults);
        $validationPath = $absoluteOutputDir.DIRECTORY_SEPARATOR.'validation_'.$timestamp.'.json';
        file_put_contents(
            $validationPath,
            json_encode($validation, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n"
        );

        $publicCouriers = [];
        foreach ($courierResults as $code => $result) {
            $publicCouriers[$code] = [
                'orders' => $result['orders'],
                'invoice_rows' => $result['invoice_rows'],
                'delivered_rows' => $result['delivered_rows'],
                'non_delivered_rows' => $result['non_delivered_rows'],
                'invoice_path' => $result['invoice_path'],
            ];
        }

        return [
            'orders_created' => $ordersCreated,
            'orders_reused' => $ordersReused,
            'couriers' => $publicCouriers,
            'manifest_path' => $manifestPath,
            'validation_path' => $validationPath,
            'validation' => $validation,
            'output_dir' => $absoluteOutputDir,
        ];
    }

    /**
     * @return array{
     *     market: Market,
     *     country: Country,
     *     reseller: User,
     *     resellerCompany: Company,
     *     supplier: User,
     *     supplierCompany: Company,
     *     customer: Customer,
     *     product: Product,
     *     variant: ProductVariant
     * }
     */
    private function resolveFixtureContext(): array
    {
        $market = Market::query()->where('code', 'lk')->first()
            ?? Market::query()->orderBy('id')->first();

        if ($market === null) {
            throw new RuntimeException('No market found. Seed markets before generating courier payment test data.');
        }

        $country = Country::query()->where('iso_code', 'LK')->first()
            ?? Country::query()->orderBy('id')->first();

        if ($country === null) {
            throw new RuntimeException('No country found. Seed countries before generating courier payment test data.');
        }

        $supplierPortal = Portal::query()->firstOrCreate(
            ['code' => PortalCode::SUPPLIER->value],
            [
                'uuid' => (string) Str::uuid(),
                'name' => 'Supplier Portal',
                'subdomain' => 'supplier',
                'description' => 'Supplier Portal',
                'is_active' => true,
            ]
        );

        $resellerPortal = Portal::query()->firstOrCreate(
            ['code' => PortalCode::RESELLER->value],
            [
                'uuid' => (string) Str::uuid(),
                'name' => 'Reseller Portal',
                'subdomain' => 'reseller',
                'description' => 'Reseller Portal',
                'is_active' => true,
            ]
        );

        $supplierCompany = Company::query()->firstOrCreate(
            ['email' => 'couriertest-supplier@feeder.local'],
            [
                'uuid' => (string) Str::uuid(),
                'portal_id' => $supplierPortal->id,
                'name' => self::MARKER.' Supplier Co',
                'phone' => self::PHONE_PREFIX.'9001',
                'registration_number' => self::MARKER.'-SUP',
                'status' => CompanyStatus::ACTIVE->value,
                'operation_market_id' => $market->id,
            ]
        );
        $supplierCompany->forceFill([
            'name' => self::MARKER.' Supplier Co',
            'status' => CompanyStatus::ACTIVE->value,
            'operation_market_id' => $market->id,
        ])->save();

        $resellerCompany = Company::query()->firstOrCreate(
            ['email' => 'couriertest-reseller@feeder.local'],
            [
                'uuid' => (string) Str::uuid(),
                'portal_id' => $resellerPortal->id,
                'name' => self::MARKER.' Reseller Co',
                'phone' => self::PHONE_PREFIX.'9002',
                'registration_number' => self::MARKER.'-RES',
                'status' => CompanyStatus::ACTIVE->value,
            ]
        );
        $resellerCompany->forceFill([
            'name' => self::MARKER.' Reseller Co',
            'status' => CompanyStatus::ACTIVE->value,
        ])->save();

        $supplier = User::query()->firstOrCreate(
            ['email' => 'couriertest-supplier-owner@feeder.local'],
            [
                'uuid' => (string) Str::uuid(),
                'company_id' => $supplierCompany->id,
                'phone' => self::PHONE_PREFIX.'9101',
                'password' => Hash::make('password'),
                'user_type' => UserType::OWNER->value,
                'status' => UserStatus::ACTIVE->value,
                'phone_verified_at' => now(),
            ]
        );
        $supplier->forceFill([
            'company_id' => $supplierCompany->id,
            'status' => UserStatus::ACTIVE->value,
        ])->save();
        $supplierCompany->forceFill(['owner_user_id' => $supplier->id])->save();

        $reseller = User::query()->firstOrCreate(
            ['email' => 'couriertest-reseller-owner@feeder.local'],
            [
                'uuid' => (string) Str::uuid(),
                'company_id' => $resellerCompany->id,
                'phone' => self::PHONE_PREFIX.'9102',
                'password' => Hash::make('password'),
                'user_type' => UserType::OWNER->value,
                'status' => UserStatus::ACTIVE->value,
                'phone_verified_at' => now(),
            ]
        );
        $reseller->forceFill([
            'company_id' => $resellerCompany->id,
            'status' => UserStatus::ACTIVE->value,
        ])->save();
        $resellerCompany->forceFill(['owner_user_id' => $reseller->id])->save();

        $customer = Customer::query()->firstOrCreate(
            ['display_name' => self::MARKER.' Customer'],
            [
                'uuid' => (string) Str::uuid(),
                'primary_country_id' => $country->id,
                'is_banned' => false,
            ]
        );

        $category = ProductCategory::query()->firstOrCreate(
            ['slug' => 'couriertest-general'],
            [
                'id' => (string) Str::uuid(),
                'name' => self::MARKER.' General',
                'sort_order' => 1,
                'is_active' => true,
            ]
        );

        $product = Product::query()->firstOrCreate(
            ['slug' => 'couriertest-product'],
            [
                'uuid' => (string) Str::uuid(),
                'supplier_id' => $supplier->id,
                'category_id' => $category->id,
                'market_id' => $market->id,
                'name' => self::MARKER.' Product',
                'status' => ProductStatus::ACTIVE->value,
                'system_visible' => true,
                'web_visible' => false,
                'price_locked' => true,
                'created_by' => $supplier->id,
                'updated_by' => $supplier->id,
            ]
        );

        $variant = ProductVariant::query()->firstOrCreate(
            ['barcode' => self::MARKER.'-VARIANT'],
            [
                'uuid' => (string) Str::uuid(),
                'product_id' => $product->id,
                'name' => 'Default',
                'cost' => 500.00,
                'selling_price' => 1500.00,
                'weight' => 0.500,
                'company_commission' => 100.00,
                'is_active' => true,
                'created_by' => $supplier->id,
                'updated_by' => $supplier->id,
            ]
        );

        return [
            'market' => $market,
            'country' => $country,
            'reseller' => $reseller->fresh('company'),
            'resellerCompany' => $resellerCompany->fresh(),
            'supplier' => $supplier->fresh('company'),
            'supplierCompany' => $supplierCompany->fresh(),
            'customer' => $customer,
            'product' => $product,
            'variant' => $variant,
        ];
    }

    /**
     * @return array<string, CourierService>
     */
    private function resolveCourierServices(): array
    {
        $services = [];

        foreach (self::COURIER_CODES as $code) {
            $courier = Courier::query()->where('code', $code)->where('is_active', true)->first();
            if ($courier === null) {
                throw new RuntimeException(
                    'Active courier "'.$code.'" was not found. Seed ROYAL, TRANSEXPRESS, and FARDAR before running this generator.'
                );
            }

            $service = CourierService::query()
                ->where('courier_id', $courier->id)
                ->where('is_active', true)
                ->orderBy('id')
                ->first();

            if ($service === null) {
                throw new RuntimeException(
                    'No active courier service found for courier "'.$code.'".'
                );
            }

            $city = CourierCity::query()
                ->where('courier_id', $courier->id)
                ->where('is_active', true)
                ->orderBy('id')
                ->first();

            if ($city === null) {
                CourierCity::query()->create([
                    'courier_id' => $courier->id,
                    'external_id' => self::MARKER.'-city-'.$code,
                    'name' => self::MARKER.' City '.$code,
                    'city_name' => 'Colombo',
                    'district_name' => 'Colombo',
                    'is_active' => true,
                ]);
            }

            $services[$code] = $service->fresh('courier');
        }

        return $services;
    }

    /**
     * @param  array{
     *     market: Market,
     *     country: Country,
     *     reseller: User,
     *     resellerCompany: Company,
     *     supplier: User,
     *     customer: Customer,
     *     product: Product,
     *     variant: ProductVariant
     * }  $context
     * @return array{order: Order, shipment: Shipment}
     */
    private function createDispatchedOrder(
        array $context,
        CourierService $service,
        string $courierCode,
        int $index,
        string $orderNumber,
    ): array {
        $unitPrice = 1500.00;
        $qty = 1;
        $itemsSubtotal = $unitPrice * $qty;
        $orderCourierFee = 300 + ($index % 40);
        $shipmentCourierFee = 350 + ($index % 50);
        $customerPayable = $itemsSubtotal + $orderCourierFee;
        $tracking = $this->waybill($courierCode, $index);

        $order = Order::query()->create([
            'uuid' => (string) Str::uuid(),
            'order_number' => $orderNumber,
            'legacy_order_number' => self::MARKER,
            'source' => OrderSource::MANUAL,
            'status' => OrderStatus::DISPATCHED,
            'market_id' => $context['market']->id,
            'currency_id' => $context['market']->currency_id,
            'market_code_snapshot' => $context['market']->code,
            'currency_code_snapshot' => 'LKR',
            'reseller_id' => $context['reseller']->id,
            'reseller_company_id' => $context['resellerCompany']->id,
            'supplier_id' => $context['supplier']->id,
            'customer_id' => $context['customer']->id,
            'customer_name_snapshot' => self::MARKER.' Customer',
            'primary_phone_snapshot' => self::PHONE_PREFIX.str_pad((string) (($index % 8999) + 1000), 4, '0', STR_PAD_LEFT),
            'primary_phone_country_id' => $context['country']->id,
            'items_subtotal' => $itemsSubtotal,
            'discount_amount' => 0,
            'courier_fee_amount' => $orderCourierFee,
            'customer_payable_amount' => $customerPayable,
            'total_weight' => 0.500,
            'draft_courier_id' => $service->courier_id,
            'draft_courier_service_id' => $service->id,
            'created_by' => $context['reseller']->id,
            'updated_by' => $context['reseller']->id,
        ]);

        OrderItem::query()->create([
            'uuid' => (string) Str::uuid(),
            'order_id' => $order->id,
            'product_id' => $context['product']->id,
            'product_variant_id' => $context['variant']->id,
            'product_name_snapshot' => self::MARKER.' Product',
            'variant_name_snapshot' => 'Default',
            'barcode_snapshot' => (string) $context['variant']->barcode,
            'quantity' => $qty,
            'unit_selling_price' => $unitPrice,
            'unit_cost_snapshot' => 500.00,
            'unit_company_commission_snapshot' => 100.00,
            'unit_weight_snapshot' => 0.500,
            'line_selling_total' => $itemsSubtotal,
            'line_weight_total' => 0.500,
        ]);

        OrderStatusHistory::query()->create([
            'order_id' => $order->id,
            'from_status' => OrderStatus::PENDING,
            'to_status' => OrderStatus::DISPATCHED,
            'changed_by' => $context['reseller']->id,
            'changed_by_company_id' => $context['resellerCompany']->id,
            'reason' => self::MARKER.' fixture — direct DISPATCHED seed (no courier API / no stock mutation)',
        ]);

        $city = CourierCity::query()
            ->where('courier_id', $service->courier_id)
            ->where('is_active', true)
            ->orderBy('id')
            ->firstOrFail();

        $shipment = Shipment::query()->create([
            'uuid' => (string) Str::uuid(),
            'order_id' => $order->id,
            'supplier_id' => $context['supplier']->id,
            'courier_id' => $service->courier_id,
            'courier_service_id' => $service->id,
            'courier_city_id' => $city->id,
            'tracking_number' => $tracking,
            'status' => ShipmentStatus::BOOKED,
            'weight_snapshot' => 0.500,
            'courier_fee_snapshot' => $shipmentCourierFee,
            'currency_id' => $context['market']->currency_id,
            'booked_at' => now()->subDays(2),
            'booked_by' => $context['supplier']->id,
            'external_booking_ref' => self::MARKER,
            'pricing_rule_snapshot' => [
                'source' => self::MARKER,
                'note' => 'Synthetic booking snapshot — no courier API call',
            ],
        ]);

        return [
            'order' => $order->fresh(),
            'shipment' => $shipment->fresh(),
        ];
    }

    /**
     * @param  list<array{order: Order, shipment: Shipment, index: int}>  $records
     * @param  array<string, array{service: CourierService, records: list<array{order: Order, shipment: Shipment, index: int}>}>  $allCouriers
     * @return array{
     *     matrix: list<list<string>>,
     *     manifest: list<array<string, string>>,
     *     delivered_rows: int,
     *     non_delivered_rows: int,
     *     edge_cases: list<array<string, string>>
     * }
     */
    private function buildInvoiceMatrix(string $code, array $records, array $allCouriers): array
    {
        $nonDeliveredCount = min(self::NON_DELIVERED_PER_COURIER, max(1, intdiv(count($records), 10)));
        $deliveredCutoff = count($records) - $nonDeliveredCount;

        $matrix = [$this->headersFor($code)];
        $manifest = [];
        $deliveredRows = 0;
        $nonDeliveredRows = 0;
        $edgeCases = [];

        foreach ($records as $record) {
            $index = $record['index'];
            $tracking = (string) $record['shipment']->tracking_number;
            $order = $record['order'];
            $isDelivered = $index <= $deliveredCutoff;
            $invoiceStatus = $this->invoiceStatus($code, $isDelivered);

            $matrix[] = $this->invoiceDataRow(
                $code,
                $tracking,
                (string) $order->order_number,
                $invoiceStatus,
                $index,
            );

            $expected = $isDelivered
                ? CourierReceiptImportRowMatchResult::MATCHED->value
                : CourierReceiptImportRowMatchResult::SKIPPED->value;

            if ($isDelivered) {
                $deliveredRows++;
            } else {
                $nonDeliveredRows++;
            }

            $manifest[] = [
                'courier_service' => $code,
                'order_number' => (string) $order->order_number,
                'waybill' => $tracking,
                'invoice_status' => $invoiceStatus,
                'expected_match_result' => $expected,
                'row_kind' => $isDelivered ? 'normal_delivered' : 'normal_non_delivered',
                'feeder_order_amount' => number_format((float) $order->customer_payable_amount, 2, '.', ''),
                'feeder_courier_charge' => number_format((float) $record['shipment']->courier_fee_snapshot, 2, '.', ''),
                'invoice_dummy_amount' => '99.00',
                'invoice_dummy_delivery_charge' => '1.00',
                'notes' => 'Invoice financials intentionally differ from Feeder saved values.',
            ];
        }

        // Edge cases (do not consume unique test-order slots).
        $firstDelivered = $records[0];
        $dupWaybill = (string) $firstDelivered['shipment']->tracking_number;
        $matrix[] = $this->invoiceDataRow(
            $code,
            $dupWaybill,
            'EDGE-DUP-ORDER',
            $this->invoiceStatus($code, true),
            9001,
        );
        $edgeCases[] = [
            'kind' => 'duplicate_waybill',
            'waybill' => $dupWaybill,
            'expected_match_result' => CourierReceiptImportRowMatchResult::DUPLICATE->value,
            'notes' => 'Second occurrence of an already-listed waybill within the same invoice.',
        ];
        $manifest[] = [
            'courier_service' => $code,
            'order_number' => 'EDGE-DUP-ORDER',
            'waybill' => $dupWaybill,
            'invoice_status' => $this->invoiceStatus($code, true),
            'expected_match_result' => CourierReceiptImportRowMatchResult::DUPLICATE->value,
            'row_kind' => 'edge_duplicate_waybill',
            'feeder_order_amount' => '',
            'feeder_courier_charge' => '',
            'invoice_dummy_amount' => '99.00',
            'invoice_dummy_delivery_charge' => '1.00',
            'notes' => 'Duplicate waybill within invoice — expected DUPLICATE.',
        ];

        $fakeWaybill = 'CTFAKE-'.self::ORDER_NUMBER_SLUG[$code].'-UNMATCHED';
        $matrix[] = $this->invoiceDataRow(
            $code,
            $fakeWaybill,
            'EDGE-UNMATCHED',
            $this->invoiceStatus($code, true),
            9002,
        );
        $edgeCases[] = [
            'kind' => 'unmatched_fake_waybill',
            'waybill' => $fakeWaybill,
            'expected_match_result' => CourierReceiptImportRowMatchResult::UNMATCHED->value,
            'notes' => 'Synthetic waybill with no shipment row.',
        ];
        $manifest[] = [
            'courier_service' => $code,
            'order_number' => 'EDGE-UNMATCHED',
            'waybill' => $fakeWaybill,
            'invoice_status' => $this->invoiceStatus($code, true),
            'expected_match_result' => CourierReceiptImportRowMatchResult::UNMATCHED->value,
            'row_kind' => 'edge_unmatched',
            'feeder_order_amount' => '',
            'feeder_courier_charge' => '',
            'invoice_dummy_amount' => '99.00',
            'invoice_dummy_delivery_charge' => '1.00',
            'notes' => 'Fake waybill — expected UNMATCHED.',
        ];

        $otherCode = match ($code) {
            'ROYAL' => 'TRANSEXPRESS',
            'TRANSEXPRESS' => 'FARDAR',
            default => 'ROYAL',
        };
        $crossWaybill = (string) $allCouriers[$otherCode]['records'][0]['shipment']->tracking_number;
        $matrix[] = $this->invoiceDataRow(
            $code,
            $crossWaybill,
            'EDGE-CROSS-SERVICE',
            $this->invoiceStatus($code, true),
            9003,
        );
        $edgeCases[] = [
            'kind' => 'service_mismatch',
            'waybill' => $crossWaybill,
            'expected_match_result' => CourierReceiptImportRowMatchResult::SERVICE_MISMATCH->value,
            'notes' => 'Waybill belongs to '.$otherCode.' shipment; selected service is '.$code.'.',
        ];
        $manifest[] = [
            'courier_service' => $code,
            'order_number' => 'EDGE-CROSS-SERVICE',
            'waybill' => $crossWaybill,
            'invoice_status' => $this->invoiceStatus($code, true),
            'expected_match_result' => CourierReceiptImportRowMatchResult::SERVICE_MISMATCH->value,
            'row_kind' => 'edge_service_mismatch',
            'feeder_order_amount' => '',
            'feeder_courier_charge' => '',
            'invoice_dummy_amount' => '99.00',
            'invoice_dummy_delivery_charge' => '1.00',
            'notes' => 'Cross-courier waybill — expected SERVICE_MISMATCH.',
        ];

        $extraSkipStatus = $this->invoiceStatus($code, false);
        $extraSkipWaybill = 'CTSKIP-'.self::ORDER_NUMBER_SLUG[$code].'-EXTRA';
        $matrix[] = $this->invoiceDataRow(
            $code,
            $extraSkipWaybill,
            'EDGE-SKIP',
            $extraSkipStatus,
            9004,
        );
        $edgeCases[] = [
            'kind' => 'extra_non_delivered',
            'waybill' => $extraSkipWaybill,
            'expected_match_result' => CourierReceiptImportRowMatchResult::SKIPPED->value,
            'notes' => 'Additional non-delivered row (not tied to a generated test order).',
        ];
        $manifest[] = [
            'courier_service' => $code,
            'order_number' => 'EDGE-SKIP',
            'waybill' => $extraSkipWaybill,
            'invoice_status' => $extraSkipStatus,
            'expected_match_result' => CourierReceiptImportRowMatchResult::SKIPPED->value,
            'row_kind' => 'edge_non_delivered',
            'feeder_order_amount' => '',
            'feeder_courier_charge' => '',
            'invoice_dummy_amount' => '0.00',
            'invoice_dummy_delivery_charge' => '0.00',
            'notes' => 'Non-delivered edge row — expected SKIPPED.',
        ];
        $nonDeliveredRows++;

        // Blank row (reader/parser ignore empty waybill+status).
        $matrix[] = array_fill(0, count($matrix[0]), '');
        $edgeCases[] = [
            'kind' => 'blank_row',
            'waybill' => '',
            'expected_match_result' => '(ignored)',
            'notes' => 'Completely blank row — spreadsheet reader skips empty rows; not present in preview.',
        ];
        $manifest[] = [
            'courier_service' => $code,
            'order_number' => '',
            'waybill' => '',
            'invoice_status' => '',
            'expected_match_result' => '(ignored)',
            'row_kind' => 'edge_blank_row',
            'feeder_order_amount' => '',
            'feeder_courier_charge' => '',
            'invoice_dummy_amount' => '',
            'invoice_dummy_delivery_charge' => '',
            'notes' => 'Blank row — ignored by reader/parser; not shown in preview.',
        ];

        return [
            'matrix' => $matrix,
            'manifest' => $manifest,
            'delivered_rows' => $deliveredRows,
            'non_delivered_rows' => $nonDeliveredRows,
            'edge_cases' => $edgeCases,
        ];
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
     * @return list<string>
     */
    private function invoiceDataRow(
        string $code,
        string $waybill,
        string $invoiceOrderId,
        string $status,
        int $seed,
    ): array {
        $dummyAmount = '99.00';
        $dummyCharge = '1.00';

        return match ($code) {
            'ROYAL' => [
                $waybill,
                $invoiceOrderId,
                self::MARKER.' Business',
                self::MARKER.' Name',
                'couriertest@example.invalid',
                $dummyAmount,
                $dummyAmount,
                $dummyCharge,
                '0.5',
                'Colombo',
                self::MARKER.' parcel '.$seed,
                $status,
            ],
            'TRANSEXPRESS' => [
                now()->subDays(3)->format('Y-m-d H:i:s'),
                $waybill,
                $invoiceOrderId,
                'TRA-CT-'.$seed,
                '0',
                '0',
                $dummyAmount,
                $dummyCharge,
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
                $dummyAmount,
                $dummyCharge,
                '0',
                '0.00',
            ],
            default => throw new InvalidArgumentException('Unsupported courier code: '.$code),
        };
    }

    private function invoiceStatus(string $code, bool $delivered): string
    {
        if ($delivered) {
            return match ($code) {
                'ROYAL' => 'DELIVERED',
                'TRANSEXPRESS', 'FARDAR' => 'Delivered',
                default => 'Delivered',
            };
        }

        return match ($code) {
            'ROYAL' => 'RETURNED TO MERCHANT',
            'TRANSEXPRESS' => 'Returned',
            'FARDAR' => 'Returned',
            default => 'Returned',
        };
    }

    /**
     * @param  list<list<string>>  $matrix
     */
    private function writeInvoiceFile(string $outputDir, string $code, string $timestamp, array $matrix): string
    {
        $filename = match ($code) {
            'ROYAL' => 'royal_express_invoice_'.$timestamp.'.xlsx',
            'TRANSEXPRESS' => 'transexpress_invoice_'.$timestamp.'.xlsx',
            'FARDAR' => 'fardar_invoice_'.$timestamp.'.csv',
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
            'courier_service',
            'order_number',
            'waybill',
            'invoice_status',
            'expected_match_result',
            'row_kind',
            'feeder_order_amount',
            'feeder_courier_charge',
            'invoice_dummy_amount',
            'invoice_dummy_delivery_charge',
            'notes',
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
     * @param  array<string, array<string, mixed>>  $courierResults
     * @return array{ok: bool, failures: list<string>, checks: array<string, mixed>}
     */
    private function validateGenerated(array $courierResults): array
    {
        $failures = [];
        $checks = [
            'environment_safe' => true,
            'all_orders_dispatched' => true,
            'waybill_matches' => [],
            'parsers' => [],
            'invoice_order_ids_not_used_for_matching' => true,
            'invoice_financials_not_applied' => true,
            'non_delivered_skipped' => true,
        ];

        foreach ($courierResults as $code => $result) {
            /** @var CourierService $service */
            $service = $result['service'];
            /** @var list<array{order: Order, shipment: Shipment, index: int}> $records */
            $records = $result['records'];

            foreach ($records as $record) {
                $status = $record['order']->status instanceof OrderStatus
                    ? $record['order']->status
                    : OrderStatus::from((string) $record['order']->status);

                if ($status !== OrderStatus::DISPATCHED) {
                    $checks['all_orders_dispatched'] = false;
                    $failures[] = $code.' order '.$record['order']->order_number.' is '.$status->value.', expected DISPATCHED.';
                }
            }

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
                'file_has_cod_amounts' => $parsed['file_has_cod_amounts'],
                'file_has_delivery_charges' => $parsed['file_has_delivery_charges'],
            ];

            if ($parsed['file_has_cod_amounts'] || $parsed['file_has_delivery_charges']) {
                $checks['invoice_financials_not_applied'] = false;
                $failures[] = $code.' parser unexpectedly exposed invoice financial columns.';
            }

            foreach ($parsed['rows'] as $parsedRow) {
                if (($parsedRow['order_number'] ?? '') !== '') {
                    $checks['invoice_order_ids_not_used_for_matching'] = false;
                    $failures[] = $code.' parser exposed invoice order number for matching/display.';
                    break;
                }
            }

            $matched = $this->matcher->matchRows($service, $parsed['rows']);
            $matchedByTracking = [];

            foreach ($matched as $row) {
                $resultValue = $row['match_result'] instanceof CourierReceiptImportRowMatchResult
                    ? $row['match_result']->value
                    : (string) $row['match_result'];
                $tracking = (string) ($row['normalized_tracking_number'] ?? '');

                if ($resultValue === CourierReceiptImportRowMatchResult::SKIPPED->value) {
                    continue;
                }

                if ($resultValue === CourierReceiptImportRowMatchResult::MATCHED->value) {
                    $matchedByTracking[$tracking] = $row;
                }
            }

            $nonDeliveredCount = min(self::NON_DELIVERED_PER_COURIER, max(1, intdiv(count($records), 10)));
            $deliveredCutoff = count($records) - $nonDeliveredCount;

            foreach ($records as $record) {
                $tracking = (string) $record['shipment']->tracking_number;
                $isDelivered = $record['index'] <= $deliveredCutoff;

                if (! $isDelivered) {
                    $skipRow = collect($matched)->first(
                        static fn (array $row): bool => ($row['normalized_tracking_number'] ?? null) === $tracking
                            && (
                                ($row['match_result'] instanceof CourierReceiptImportRowMatchResult
                                    ? $row['match_result']->value
                                    : (string) $row['match_result']) === CourierReceiptImportRowMatchResult::SKIPPED->value
                            )
                    );
                    if ($skipRow === null) {
                        $checks['non_delivered_skipped'] = false;
                        $failures[] = $code.' waybill '.$tracking.' should be SKIPPED (non-delivered).';
                    }

                    continue;
                }

                if (! isset($matchedByTracking[$tracking])) {
                    $failures[] = $code.' delivered waybill '.$tracking.' did not MATCH under selected service.';
                    $checks['waybill_matches'][$code][$tracking] = 'MISSING';

                    continue;
                }

                $row = $matchedByTracking[$tracking];
                if ((int) $row['matched_order_id'] !== (int) $record['order']->id
                    || (int) $row['matched_shipment_id'] !== (int) $record['shipment']->id
                ) {
                    $failures[] = $code.' waybill '.$tracking.' matched unexpected order/shipment.';
                    $checks['waybill_matches'][$code][$tracking] = 'WRONG_TARGET';
                } else {
                    $checks['waybill_matches'][$code][$tracking] = 'MATCHED';
                }
            }

            // Edge-case assertions from matched rows.
            $resultCounts = [
                CourierReceiptImportRowMatchResult::DUPLICATE->value => 0,
                CourierReceiptImportRowMatchResult::UNMATCHED->value => 0,
                CourierReceiptImportRowMatchResult::SERVICE_MISMATCH->value => 0,
            ];
            foreach ($matched as $row) {
                $value = $row['match_result'] instanceof CourierReceiptImportRowMatchResult
                    ? $row['match_result']->value
                    : (string) $row['match_result'];
                if (array_key_exists($value, $resultCounts)) {
                    $resultCounts[$value]++;
                }
            }

            if ($resultCounts[CourierReceiptImportRowMatchResult::DUPLICATE->value] < 1) {
                $failures[] = $code.' invoice missing expected DUPLICATE edge-case result.';
            }
            if ($resultCounts[CourierReceiptImportRowMatchResult::UNMATCHED->value] < 1) {
                $failures[] = $code.' invoice missing expected UNMATCHED edge-case result.';
            }
            if ($resultCounts[CourierReceiptImportRowMatchResult::SERVICE_MISMATCH->value] < 1) {
                $failures[] = $code.' invoice missing expected SERVICE_MISMATCH edge-case result.';
            }
        }

        return [
            'ok' => $failures === [],
            'failures' => $failures,
            'checks' => $checks,
        ];
    }

    private function assertExistingIsCourierTestOrder(Order $order): void
    {
        $name = (string) $order->customer_name_snapshot;
        $legacy = (string) ($order->legacy_order_number ?? '');
        $number = (string) $order->order_number;

        if (! str_starts_with($number, self::MARKER.'-')
            && $name !== self::MARKER.' Customer'
            && $legacy !== self::MARKER
        ) {
            throw new RuntimeException(
                'Refusing to reuse order '.$number.' — it is not marked as '.self::MARKER.' fixture data.'
            );
        }
    }

    private function orderNumber(string $courierCode, int $index): string
    {
        $slug = self::ORDER_NUMBER_SLUG[$courierCode];

        return self::MARKER.'-'.$slug.'-'.str_pad((string) $index, 3, '0', STR_PAD_LEFT);
    }

    private function waybill(string $courierCode, int $index): string
    {
        return self::WAYBILL_PREFIX[$courierCode].str_pad((string) $index, 6, '0', STR_PAD_LEFT);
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
