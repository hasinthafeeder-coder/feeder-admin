<?php

namespace App\Services\Settlement;

use Feeder\Core\Enums\ProductStatus;
use Feeder\Core\Enums\ResellerReturnReason;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Models\Country;
use Feeder\Core\Models\Courier;
use Feeder\Core\Models\CourierCity;
use Feeder\Core\Models\CourierService;
use Feeder\Core\Models\Currency;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\Product;
use Feeder\Core\Models\ProductCategory;
use Feeder\Core\Models\ProductVariant;
use Feeder\Core\Models\ResellerSupplierAssignment;
use Feeder\Core\Models\SupplierCourierAccount;
use Feeder\Core\Models\User;
use Feeder\Core\Services\GoodsReceivedNoteService;
use Feeder\Core\Services\StockService;
use Illuminate\Database\Connection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Copies a SETTLETEST DISPATCHED-order graph from dropshipping_settlement_gen_test
 * into the existing development database (default connection), remapping accounts
 * and lookup FKs by verified natural keys.
 *
 * Never creates dispatch notes, courier receipt imports, settlement batches, or
 * supplier/reseller payment records. Never calls courier HTTP APIs.
 */
class SettlementDispatchedTestOrdersCopyService
{
    public const MARKER = 'SETTLETEST';

    public const SOURCE_DATABASE = 'dropshipping_settlement_gen_test';

    public const DEFAULT_RUN_ID = 'run-20261014-111351';

    public const DEFAULT_RESELLER_PHONE = '0799000001';

    /** Phone used by the generator / source fixture (10 digits). */
    public const REQUESTED_SUPPLIER_PHONE = '0770000005';

    /**
     * Existing shared-dev Supplier 5 owner phone (9 digits in seed data).
     * Resolved only when REQUESTED_SUPPLIER_PHONE is absent on the target.
     */
    public const TARGET_SUPPLIER_PHONE_ALIAS = '077000005';

    public const SOURCE_CONNECTION = 'settlement_gen_source';

    private const FIXTURE_PRODUCT_SLUG = 'settlecopy-dispatched-product';

    private const FIXTURE_BARCODE = 'STLCPY100001';

    private const FIXTURE_STOCK_UNITS = 1500;

    private const CHUNK_SIZE = 100;

    /** @var list<string> */
    private const COURIER_CODES = ['ROYAL', 'TRANSEXPRESS', 'FARDAR'];

    public function __construct(
        private readonly GoodsReceivedNoteService $grnService,
        private readonly StockService $stockService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function copy(
        string $runId = self::DEFAULT_RUN_ID,
        string $resellerPhone = self::DEFAULT_RESELLER_PHONE,
        string $supplierPhone = self::REQUESTED_SUPPLIER_PHONE,
    ): array {
        $this->assertTargetConnectionSafe();
        $this->assertSourceDatabaseReachable();

        $marker = self::MARKER.':'.$runId;
        $target = $this->target();
        $source = $this->source();

        $existing = (int) $target->table('orders')->where('legacy_order_number', $marker)->count();
        if ($existing > 0) {
            throw new RuntimeException(
                'Refusing to copy: target already has '.$existing.' order(s) with legacy_order_number "'
                .$marker.'". Idempotent stop — no duplicates inserted.'
            );
        }

        $sourceOrderCount = (int) $source->table('orders')->where('legacy_order_number', $marker)->count();
        if ($sourceOrderCount !== 1000) {
            throw new RuntimeException(
                'Source run "'.$runId.'" has '.$sourceOrderCount.' orders; expected exactly 1000.'
            );
        }

        $nonDispatched = (int) $source->table('orders')
            ->where('legacy_order_number', $marker)
            ->where('status', '!=', 'DISPATCHED')
            ->count();
        if ($nonDispatched > 0) {
            throw new RuntimeException(
                'Source run has '.$nonDispatched.' non-DISPATCHED order(s); refusing to copy.'
            );
        }

        $mappings = $this->resolveMappings($resellerPhone, $supplierPhone, $source, $marker);
        $fixture = $this->ensureProductFixture($mappings);

        $startedAt = microtime(true);
        $idMaps = [
            'customers' => [],
            'orders' => [],
            'order_items' => [],
            'fulfillments' => [],
            'reservations' => [],
        ];
        $copied = [
            'customers' => 0,
            'customer_phones' => 0,
            'orders' => 0,
            'order_addresses' => 0,
            'order_items' => 0,
            'order_status_histories' => 0,
            'shipments' => 0,
            'order_fulfillments' => 0,
            'order_fulfillment_events' => 0,
            'stock_reservations' => 0,
            'stock_consumptions' => 0,
        ];

        try {
            $target->transaction(function () use (
                $source,
                $target,
                $marker,
                $mappings,
                $fixture,
                &$idMaps,
                &$copied,
            ): void {
                $source->table('orders')
                    ->where('legacy_order_number', $marker)
                    ->orderBy('id')
                    ->chunkById(self::CHUNK_SIZE, function ($orders) use (
                        $source,
                        $target,
                        $mappings,
                        $fixture,
                        &$idMaps,
                        &$copied,
                    ): void {
                        $this->copyChunk(
                            $orders,
                            $source,
                            $target,
                            $mappings,
                            $fixture,
                            $idMaps,
                            $copied,
                        );
                    });
            });
        } catch (Throwable $e) {
            throw new RuntimeException(
                'Copy failed and was rolled back (fixture rows created before the copy transaction may remain): '
                .$e->getMessage(),
                0,
                $e
            );
        }

        $verification = $this->verify($runId, $marker, $mappings, $fixture);

        return [
            'run_id' => $runId,
            'marker' => $marker,
            'source_database' => self::SOURCE_DATABASE,
            'target_database' => (string) $target->getDatabaseName(),
            'mappings' => [
                'reseller' => [
                    'phone' => $mappings['reseller']->phone,
                    'user_id' => (int) $mappings['reseller']->id,
                    'company_id' => (int) $mappings['reseller']->company_id,
                ],
                'supplier' => [
                    'requested_phone' => $supplierPhone,
                    'resolved_phone' => (string) $mappings['supplier']->phone,
                    'phone_resolution' => $mappings['supplier_phone_resolution'],
                    'user_id' => (int) $mappings['supplier']->id,
                    'company_id' => (int) $mappings['supplier']->company_id,
                ],
                'market_id' => $mappings['market_id'],
                'country_id' => $mappings['country_id'],
                'currency_id' => $mappings['currency_id'],
                'couriers' => $mappings['courier_public'],
                'cities' => $mappings['city_public'],
                'supplier_courier_accounts' => $mappings['sca_public'],
            ],
            'fixture' => $fixture,
            'copied' => $copied,
            'verification' => $verification,
            'duration_seconds' => round(microtime(true) - $startedAt, 3),
        ];
    }

    private function assertTargetConnectionSafe(): void
    {
        $env = strtolower((string) config('app.env'));
        if (! in_array($env, ['local', 'testing'], true)) {
            throw new RuntimeException(
                'Refusing to copy: APP_ENV must be local or testing (current: '.config('app.env').').'
            );
        }

        $connection = (string) config('database.default');
        $database = (string) config("database.connections.{$connection}.database");
        $host = strtolower((string) config("database.connections.{$connection}.host"));

        if (strcasecmp($database, 'dropshipping') !== 0) {
            throw new RuntimeException(
                'Refusing to copy: default database must be "dropshipping" (current: '.$database.'). '
                .'Do not change .env — this copy targets the existing development database.'
            );
        }

        $allowedHosts = ['127.0.0.1', 'localhost', 'mysql', 'mariadb', 'db', '::1'];
        if (! in_array($host, $allowedHosts, true) && ! str_ends_with($host, '.local')) {
            throw new RuntimeException(
                'Refusing to copy: database host "'.$host.'" is not a recognized local development host.'
            );
        }
    }

    private function assertSourceDatabaseReachable(): void
    {
        $target = $this->target();
        $exists = $target->selectOne(
            'SELECT SCHEMA_NAME AS name FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?',
            [self::SOURCE_DATABASE]
        );

        if ($exists === null) {
            throw new RuntimeException(
                'Source schema "'.self::SOURCE_DATABASE.'" is not reachable from the current MySQL connection.'
            );
        }

        $source = $this->source();
        if (! Schema::connection(self::SOURCE_CONNECTION)->hasTable('orders')) {
            throw new RuntimeException(
                'Source schema "'.self::SOURCE_DATABASE.'" has no orders table.'
            );
        }

        // Keep $source referenced so the connection is initialized.
        unset($source);
    }

    private function target(): Connection
    {
        return DB::connection();
    }

    private function source(): Connection
    {
        $default = (string) config('database.default');
        $base = config('database.connections.'.$default);
        if (! is_array($base)) {
            throw new RuntimeException('Default database connection config is missing.');
        }

        config([
            'database.connections.'.self::SOURCE_CONNECTION => array_merge($base, [
                'database' => self::SOURCE_DATABASE,
            ]),
        ]);

        DB::purge(self::SOURCE_CONNECTION);

        return DB::connection(self::SOURCE_CONNECTION);
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveMappings(string $resellerPhone, string $supplierPhone, Connection $source, string $marker): array
    {
        $reseller = User::query()
            ->where('phone', $resellerPhone)
            ->with(['company.portal'])
            ->first();

        if ($reseller === null) {
            throw new RuntimeException(
                'Target reseller with phone '.$resellerPhone.' was not found. Refusing to create users.'
            );
        }

        if ($reseller->company === null || ! $reseller->company->isResellerCompany()) {
            throw new RuntimeException('User '.$resellerPhone.' is not attached to a reseller company.');
        }

        $this->assertActiveUser($reseller, 'Reseller');

        [$supplier, $supplierResolution] = $this->resolveSupplier($supplierPhone);

        if ($supplier->company === null || ! $supplier->company->isSupplierCompany()) {
            throw new RuntimeException(
                'Resolved supplier phone '.$supplier->phone.' is not attached to a supplier company.'
            );
        }

        $this->assertActiveUser($supplier, 'Supplier');

        $assigned = ResellerSupplierAssignment::query()
            ->where('reseller_id', $reseller->id)
            ->where('supplier_id', $supplier->id)
            ->exists();

        if (! $assigned) {
            throw new RuntimeException(
                'Reseller '.$resellerPhone.' is not assigned to supplier '.$supplier->phone.'.'
            );
        }

        $market = Market::query()->where('code', 'lk')->where('is_active', true)->first();
        if ($market === null) {
            throw new RuntimeException('Target market code "lk" was not found or is inactive.');
        }

        $country = Country::query()->where('iso_code', 'LK')->where('is_active', true)->first();
        if ($country === null) {
            throw new RuntimeException('Target country iso_code "LK" was not found or is inactive.');
        }

        $currency = Currency::query()->where('iso_code', 'LKR')->where('is_active', true)->first();
        if ($currency === null) {
            throw new RuntimeException('Target currency iso_code "LKR" was not found or is inactive.');
        }

        if ((int) $market->country_id !== (int) $country->id) {
            throw new RuntimeException('Target market "lk" country_id does not match country LK.');
        }

        if ((int) $market->currency_id !== (int) $currency->id) {
            throw new RuntimeException('Target market "lk" currency_id does not match currency LKR.');
        }

        $resellerHasMarket = $reseller->company->allowedMarkets()
            ->where('markets.id', $market->id)
            ->exists();
        if (! $resellerHasMarket) {
            throw new RuntimeException(
                'Reseller company "'.$reseller->company->name.'" does not have market access for lk.'
            );
        }

        $sourceResellerId = (int) $source->table('users')->where('phone', self::DEFAULT_RESELLER_PHONE)->value('id');
        $sourceSupplierId = (int) $source->table('users')->where('phone', self::REQUESTED_SUPPLIER_PHONE)->value('id');
        if ($sourceResellerId < 1 || $sourceSupplierId < 1) {
            throw new RuntimeException('Could not resolve source reseller/supplier user ids by phone.');
        }

        $sourceResellerCompanyId = (int) $source->table('users')->where('id', $sourceResellerId)->value('company_id');
        $sourceSupplierCompanyId = (int) $source->table('users')->where('id', $sourceSupplierId)->value('company_id');

        $courierMap = [];
        $serviceMap = [];
        $cityMap = [];
        $scaMap = [];
        $courierPublic = [];
        $cityPublic = [];
        $scaPublic = [];

        foreach (self::COURIER_CODES as $code) {
            $sourceCourierId = (int) $source->table('couriers')->where('code', $code)->value('id');
            $targetCourier = Courier::query()->where('code', $code)->where('is_active', true)->first();
            if ($sourceCourierId < 1 || $targetCourier === null) {
                throw new RuntimeException('Courier "'.$code.'" missing on source or target.');
            }

            $sourceService = $source->table('courier_services')
                ->where('courier_id', $sourceCourierId)
                ->where('is_active', 1)
                ->orderBy('id')
                ->first();
            $targetService = CourierService::query()
                ->where('courier_id', $targetCourier->id)
                ->where('code', 'STANDARD')
                ->where('is_active', true)
                ->orderBy('id')
                ->first();

            if ($sourceService === null || $targetService === null) {
                throw new RuntimeException(
                    'Active STANDARD courier service for "'.$code.'" missing on source or target.'
                );
            }

            if ((string) $sourceService->external_service_id !== (string) $targetService->external_service_id) {
                // Still allow when both are STANDARD; log via public map.
            }

            $sourceCityId = (int) $source->table('orders as o')
                ->join('courier_cities as cc', 'cc.id', '=', 'o.draft_courier_city_id')
                ->where('o.legacy_order_number', $marker)
                ->where('cc.courier_id', $sourceCourierId)
                ->value('cc.id');

            $targetCity = CourierCity::query()
                ->where('courier_id', $targetCourier->id)
                ->where('is_active', true)
                ->where('district_name', 'Colombo')
                ->where('city_name', 'like', 'Colombo%')
                ->orderBy('id')
                ->first();

            if ($sourceCityId < 1 || $targetCity === null) {
                throw new RuntimeException(
                    'Could not map courier city for "'.$code.'" (source city used by run → target Colombo*).'
                );
            }

            $targetSca = SupplierCourierAccount::query()
                ->where('supplier_id', $supplier->id)
                ->where('courier_id', $targetCourier->id)
                ->where('is_active', true)
                ->orderBy('id')
                ->first();

            $sourceScaId = (int) $source->table('shipments as s')
                ->join('orders as o', 'o.id', '=', 's.order_id')
                ->where('o.legacy_order_number', $marker)
                ->where('s.courier_id', $sourceCourierId)
                ->value('s.supplier_courier_account_id');

            if ($targetSca === null) {
                throw new RuntimeException(
                    'Supplier '.$supplier->phone.' has no active courier account for '.$code.'.'
                );
            }

            $courierMap[$sourceCourierId] = (int) $targetCourier->id;
            $serviceMap[(int) $sourceService->id] = (int) $targetService->id;
            $cityMap[$sourceCityId] = (int) $targetCity->id;
            if ($sourceScaId > 0) {
                $scaMap[$sourceScaId] = (int) $targetSca->id;
            }

            $courierPublic[$code] = [
                'source_courier_id' => $sourceCourierId,
                'target_courier_id' => (int) $targetCourier->id,
                'source_service_id' => (int) $sourceService->id,
                'target_service_id' => (int) $targetService->id,
                'external_service_id' => (string) $targetService->external_service_id,
            ];
            $cityPublic[$code] = [
                'source_city_id' => $sourceCityId,
                'target_city_id' => (int) $targetCity->id,
                'target_city_name' => (string) $targetCity->city_name,
                'match' => 'courier.code + district_name=Colombo + city_name LIKE Colombo% (lowest id)',
            ];
            $scaPublic[$code] = [
                'source_account_id' => $sourceScaId,
                'target_account_id' => (int) $targetSca->id,
                'account_label' => (string) $targetSca->account_label,
            ];
        }

        return [
            'reseller' => $reseller,
            'supplier' => $supplier,
            'supplier_phone_resolution' => $supplierResolution,
            'market_id' => (int) $market->id,
            'country_id' => (int) $country->id,
            'currency_id' => (int) $currency->id,
            'source_reseller_id' => $sourceResellerId,
            'source_supplier_id' => $sourceSupplierId,
            'source_reseller_company_id' => $sourceResellerCompanyId,
            'source_supplier_company_id' => $sourceSupplierCompanyId,
            'courier_map' => $courierMap,
            'service_map' => $serviceMap,
            'city_map' => $cityMap,
            'sca_map' => $scaMap,
            'courier_public' => $courierPublic,
            'city_public' => $cityPublic,
            'sca_public' => $scaPublic,
            'user_map' => [
                $sourceResellerId => (int) $reseller->id,
                $sourceSupplierId => (int) $supplier->id,
            ],
            'company_map' => [
                $sourceResellerCompanyId => (int) $reseller->company_id,
                $sourceSupplierCompanyId => (int) $supplier->company_id,
            ],
        ];
    }

    /**
     * @return array{0: User, 1: string}
     */
    private function resolveSupplier(string $supplierPhone): array
    {
        $exact = User::query()->where('phone', $supplierPhone)->with(['company.portal'])->first();
        if ($exact !== null) {
            return [$exact, 'exact_phone_match'];
        }

        if ($supplierPhone === self::REQUESTED_SUPPLIER_PHONE) {
            $alias = User::query()
                ->where('phone', self::TARGET_SUPPLIER_PHONE_ALIAS)
                ->with(['company.portal'])
                ->first();

            if ($alias !== null
                && $alias->company !== null
                && $alias->company->isSupplierCompany()
                && (string) $alias->company->name === 'Supplier 5'
            ) {
                return [
                    $alias,
                    'alias_seed_digit_length: '.self::REQUESTED_SUPPLIER_PHONE
                        .' → '.self::TARGET_SUPPLIER_PHONE_ALIAS.' (Supplier 5)',
                ];
            }
        }

        throw new RuntimeException(
            'Target supplier with phone '.$supplierPhone.' was not found. '
            .'No safe alias mapping available. Refusing to invent a supplier mapping.'
        );
    }

    private function assertActiveUser(User $user, string $label): void
    {
        $status = $user->status instanceof UserStatus
            ? $user->status
            : UserStatus::tryFrom((string) $user->status);

        if ($status !== UserStatus::ACTIVE) {
            throw new RuntimeException($label.' '.$user->phone.' is not ACTIVE.');
        }
    }

    /**
     * @param  array<string, mixed>  $mappings
     * @return array<string, mixed>
     */
    private function ensureProductFixture(array $mappings): array
    {
        /** @var User $supplier */
        $supplier = $mappings['supplier'];
        $marketId = (int) $mappings['market_id'];

        $category = ProductCategory::query()->where('slug', 'settlecopy-general')->first();
        if ($category === null) {
            $category = ProductCategory::query()->create([
                'id' => (string) Str::uuid(),
                'name' => 'SETTLECOPY General',
                'slug' => 'settlecopy-general',
                'sort_order' => 999,
                'is_active' => true,
            ]);
        }

        $barcodeClash = ProductVariant::query()
            ->where('barcode', self::FIXTURE_BARCODE)
            ->whereHas('product', static function ($q) use ($supplier): void {
                $q->where('supplier_id', '!=', $supplier->id);
            })
            ->exists();
        if ($barcodeClash) {
            throw new RuntimeException(
                'Fixture barcode '.self::FIXTURE_BARCODE.' is already owned by another supplier.'
            );
        }

        $product = Product::query()->firstOrCreate(
            ['slug' => self::FIXTURE_PRODUCT_SLUG],
            [
                'uuid' => (string) Str::uuid(),
                'supplier_id' => $supplier->id,
                'category_id' => $category->id,
                'market_id' => $marketId,
                'name' => 'SETTLECOPY Dispatched Product',
                'status' => ProductStatus::ACTIVE->value,
                'system_visible' => true,
                'web_visible' => false,
                'price_locked' => true,
                'created_by' => $supplier->id,
                'updated_by' => $supplier->id,
            ]
        );

        if ((int) $product->supplier_id !== (int) $supplier->id) {
            throw new RuntimeException(
                'Fixture product slug '.self::FIXTURE_PRODUCT_SLUG.' exists but belongs to another supplier.'
            );
        }

        $product->forceFill([
            'supplier_id' => $supplier->id,
            'category_id' => $category->id,
            'market_id' => $marketId,
            'status' => ProductStatus::ACTIVE->value,
            'system_visible' => true,
            'web_visible' => false,
            'price_locked' => true,
            'updated_by' => $supplier->id,
        ])->save();

        $variant = ProductVariant::query()->where('product_id', $product->id)->orderBy('id')->first();
        if ($variant === null) {
            $variant = ProductVariant::query()->create([
                'uuid' => (string) Str::uuid(),
                'product_id' => $product->id,
                'name' => 'Default',
                'barcode' => self::FIXTURE_BARCODE,
                'cost' => 500.00,
                'selling_price' => 1500.00,
                'weight' => 0.500,
                'company_commission' => 100.00,
                'is_active' => true,
                'created_by' => $supplier->id,
                'updated_by' => $supplier->id,
            ]);
        } else {
            if ($variant->barcode !== self::FIXTURE_BARCODE
                && ProductVariant::query()->where('barcode', self::FIXTURE_BARCODE)->where('id', '!=', $variant->id)->exists()
            ) {
                throw new RuntimeException('Fixture barcode '.self::FIXTURE_BARCODE.' already in use.');
            }

            $variant->forceFill([
                'barcode' => self::FIXTURE_BARCODE,
                'cost' => 500.00,
                'selling_price' => 1500.00,
                'weight' => 0.500,
                'company_commission' => 100.00,
                'is_active' => true,
                'updated_by' => $supplier->id,
            ])->save();
        }

        $available = $this->stockService->availableQuantityForVariant((int) $variant->id);
        $received = $this->stockService->receivedQuantityForVariant((int) $variant->id);
        $grnCreated = false;

        // Dispatched copy inserts 1000 CONSUMED reservations/consumptions. Ensure GRN
        // received quantity covers that historical consumption plus a safety buffer.
        $neededReceived = self::FIXTURE_STOCK_UNITS;
        if ($received < $neededReceived) {
            $this->grnService->createGrn(
                (int) $supplier->id,
                [
                    'received_date' => now()->toDateString(),
                    'notes' => 'SETTLECOPY stock fixture for settlement dispatched order copy',
                    'invoice_number' => 'SETTLECOPY-GRN-run20261014111351',
                    'created_by' => $supplier->id,
                    'updated_by' => $supplier->id,
                ],
                [[
                    'product_id' => (int) $product->id,
                    'product_variant_id' => (int) $variant->id,
                    'received_quantity' => $neededReceived - $received,
                    'damaged_quantity' => 0,
                    'unit_cost' => '500.00',
                ]]
            );
            $grnCreated = true;
        }

        $availableAfter = $this->stockService->availableQuantityForVariant((int) $variant->id);

        return [
            'product_id' => (int) $product->id,
            'product_variant_id' => (int) $variant->id,
            'barcode' => self::FIXTURE_BARCODE,
            'slug' => self::FIXTURE_PRODUCT_SLUG,
            'category_id' => (string) $category->id,
            'grn_created' => $grnCreated,
            'available_before_copy' => $availableAfter,
            'unit_cost' => '500.00',
        ];
    }

    /**
     * @param  Collection<int, object>  $orders
     * @param  array<string, mixed>  $mappings
     * @param  array<string, mixed>  $fixture
     * @param  array<string, array<int, int>>  $idMaps
     * @param  array<string, int>  $copied
     */
    private function copyChunk(
        $orders,
        Connection $source,
        Connection $target,
        array $mappings,
        array $fixture,
        array &$idMaps,
        array &$copied,
    ): void {
        $sourceOrderIds = $orders->pluck('id')->map(static fn ($id) => (int) $id)->all();
        if ($sourceOrderIds === []) {
            return;
        }

        $customersById = $source->table('customers')
            ->whereIn('id', $orders->pluck('customer_id')->unique()->all())
            ->get()
            ->keyBy('id');

        $phones = $source->table('customer_phones')
            ->whereIn('customer_id', $customersById->keys()->all())
            ->get()
            ->groupBy('customer_id');

        $addresses = $source->table('order_addresses')
            ->whereIn('order_id', $sourceOrderIds)
            ->get()
            ->keyBy('order_id');

        $items = $source->table('order_items')
            ->whereIn('order_id', $sourceOrderIds)
            ->get()
            ->groupBy('order_id');

        $histories = $source->table('order_status_histories')
            ->whereIn('order_id', $sourceOrderIds)
            ->orderBy('id')
            ->get()
            ->groupBy('order_id');

        $shipments = $source->table('shipments')
            ->whereIn('order_id', $sourceOrderIds)
            ->get()
            ->keyBy('order_id');

        $fulfillments = $source->table('order_fulfillments')
            ->whereIn('order_id', $sourceOrderIds)
            ->get()
            ->keyBy('order_id');

        $fulfillmentIds = $fulfillments->pluck('id')->map(static fn ($id) => (int) $id)->all();
        $events = $fulfillmentIds === []
            ? collect()
            : $source->table('order_fulfillment_events')
                ->whereIn('order_fulfillment_id', $fulfillmentIds)
                ->orderBy('id')
                ->get()
                ->groupBy('order_fulfillment_id');

        $reservations = $source->table('stock_reservations')
            ->whereIn('order_id', $sourceOrderIds)
            ->get()
            ->keyBy('order_id');

        $consumptions = $source->table('stock_consumptions')
            ->whereIn('order_id', $sourceOrderIds)
            ->get()
            ->keyBy('order_id');

        foreach ($orders as $order) {
            $sourceOrderId = (int) $order->id;
            $sourceCustomerId = (int) $order->customer_id;
            $customer = $customersById->get($sourceCustomerId);
            if ($customer === null) {
                throw new RuntimeException('Missing source customer '.$sourceCustomerId.' for order '.$sourceOrderId);
            }

            if (! isset($idMaps['customers'][$sourceCustomerId])) {
                $newCustomerId = $target->table('customers')->insertGetId([
                    'uuid' => (string) $customer->uuid,
                    'display_name' => (string) $customer->display_name,
                    'primary_country_id' => (int) $mappings['country_id'],
                    'is_banned' => (int) $customer->is_banned,
                    'created_by' => $this->mapUserId($customer->created_by, $mappings),
                    'updated_by' => $this->mapUserId($customer->updated_by, $mappings),
                    'created_at' => $customer->created_at,
                    'updated_at' => $customer->updated_at,
                ]);
                $idMaps['customers'][$sourceCustomerId] = (int) $newCustomerId;
                $copied['customers']++;

                foreach ($phones->get($sourceCustomerId, collect()) as $phone) {
                    $target->table('customer_phones')->insert([
                        'uuid' => (string) $phone->uuid,
                        'customer_id' => (int) $newCustomerId,
                        'country_id' => (int) $mappings['country_id'],
                        'normalized_phone' => (string) $phone->normalized_phone,
                        'raw_phone' => (string) $phone->raw_phone,
                        'label' => $phone->label,
                        'is_primary' => (int) $phone->is_primary,
                        'verified_at' => $phone->verified_at,
                        'created_at' => $phone->created_at,
                        'updated_at' => $phone->updated_at,
                    ]);
                    $copied['customer_phones']++;
                }
            }

            $targetCustomerId = $idMaps['customers'][$sourceCustomerId];
            $draftCourierId = $this->mapRequired(
                (int) $order->draft_courier_id,
                $mappings['courier_map'],
                'draft_courier_id'
            );
            $draftServiceId = $this->mapRequired(
                (int) $order->draft_courier_service_id,
                $mappings['service_map'],
                'draft_courier_service_id'
            );
            $draftCityId = $this->mapRequired(
                (int) $order->draft_courier_city_id,
                $mappings['city_map'],
                'draft_courier_city_id'
            );

            $newOrderId = $target->table('orders')->insertGetId([
                'uuid' => (string) $order->uuid,
                'order_number' => $order->order_number,
                'legacy_order_number' => (string) $order->legacy_order_number,
                'source' => (string) $order->source,
                'order_type' => (string) $order->order_type,
                'status' => (string) $order->status,
                'market_id' => (int) $mappings['market_id'],
                'currency_id' => (int) $mappings['currency_id'],
                'market_code_snapshot' => (string) $order->market_code_snapshot,
                'currency_code_snapshot' => (string) $order->currency_code_snapshot,
                'reseller_id' => (int) $mappings['reseller']->id,
                'reseller_company_id' => (int) $mappings['reseller']->company_id,
                'supplier_id' => (int) $mappings['supplier']->id,
                'customer_id' => $targetCustomerId,
                'cca_id' => null,
                'available_in_pool' => (int) $order->available_in_pool,
                'draft_courier_id' => $draftCourierId,
                'draft_courier_service_id' => $draftServiceId,
                'draft_courier_city_id' => $draftCityId,
                'customer_name_snapshot' => (string) $order->customer_name_snapshot,
                'primary_phone_snapshot' => (string) $order->primary_phone_snapshot,
                'secondary_phone_snapshot' => $order->secondary_phone_snapshot,
                'primary_phone_country_id' => (int) $mappings['country_id'],
                'secondary_phone_country_id' => $order->secondary_phone_country_id !== null
                    ? (int) $mappings['country_id']
                    : null,
                'items_subtotal' => $order->items_subtotal,
                'discount_amount' => $order->discount_amount,
                'courier_fee_amount' => $order->courier_fee_amount,
                'customer_payable_amount' => $order->customer_payable_amount,
                'total_weight' => $order->total_weight,
                'reseller_commission_amount' => $order->reseller_commission_amount,
                'supplier_commission_amount' => $order->supplier_commission_amount,
                'company_commission_amount' => $order->company_commission_amount,
                'agent_commission_amount' => $order->agent_commission_amount,
                'after_hours' => (int) $order->after_hours,
                'after_hours_penalty_amount' => $order->after_hours_penalty_amount,
                'duplicate_reference_order_id' => null,
                'duplicate_order_penalty_amount' => $order->duplicate_order_penalty_amount,
                'return_penalty_amount' => $order->return_penalty_amount,
                'cancelled_at' => $order->cancelled_at,
                'reactivated_at' => $order->reactivated_at,
                'operations_hidden_at' => $order->operations_hidden_at,
                'confirmed_at' => $order->confirmed_at,
                'discount_locked_at' => $order->discount_locked_at,
                'delivered_at' => $order->delivered_at,
                'returned_at' => $order->returned_at,
                'return_is_damaged' => (int) $order->return_is_damaged,
                'return_reason' => $order->return_reason instanceof ResellerReturnReason
                    ? $order->return_reason->value
                    : $order->return_reason,
                'created_by' => $this->mapUserId($order->created_by, $mappings),
                'updated_by' => $this->mapUserId($order->updated_by, $mappings),
                'created_at' => $order->created_at,
                'updated_at' => $order->updated_at,
            ]);
            $idMaps['orders'][$sourceOrderId] = (int) $newOrderId;
            $copied['orders']++;

            $address = $addresses->get($sourceOrderId);
            if ($address === null) {
                throw new RuntimeException('Missing order_address for source order '.$sourceOrderId);
            }
            $target->table('order_addresses')->insert([
                'uuid' => (string) $address->uuid,
                'order_id' => (int) $newOrderId,
                'recipient_name' => (string) $address->recipient_name,
                'line1' => (string) $address->line1,
                'line2' => $address->line2,
                'city_name' => (string) $address->city_name,
                'district_name' => $address->district_name,
                'postal_code' => $address->postal_code,
                'country_id' => (int) $mappings['country_id'],
                'full_address_text' => (string) $address->full_address_text,
                'created_at' => $address->created_at,
                'updated_at' => $address->updated_at,
            ]);
            $copied['order_addresses']++;

            $orderItems = $items->get($sourceOrderId, collect());
            if ($orderItems->count() !== 1) {
                throw new RuntimeException(
                    'Expected exactly 1 order_item for source order '.$sourceOrderId
                    .'; found '.$orderItems->count()
                );
            }

            foreach ($orderItems as $item) {
                $newItemId = $target->table('order_items')->insertGetId([
                    'uuid' => (string) $item->uuid,
                    'order_id' => (int) $newOrderId,
                    'product_id' => (int) $fixture['product_id'],
                    'product_variant_id' => (int) $fixture['product_variant_id'],
                    'product_name_snapshot' => (string) $item->product_name_snapshot,
                    'variant_name_snapshot' => (string) $item->variant_name_snapshot,
                    'barcode_snapshot' => (string) $fixture['barcode'],
                    'quantity' => (int) $item->quantity,
                    'unit_selling_price' => $item->unit_selling_price,
                    'unit_cost_snapshot' => $item->unit_cost_snapshot,
                    'unit_company_commission_snapshot' => $item->unit_company_commission_snapshot,
                    'unit_weight_snapshot' => $item->unit_weight_snapshot,
                    'line_selling_total' => $item->line_selling_total,
                    'line_weight_total' => $item->line_weight_total,
                    'created_at' => $item->created_at,
                    'updated_at' => $item->updated_at,
                ]);
                $idMaps['order_items'][(int) $item->id] = (int) $newItemId;
                $copied['order_items']++;
            }

            foreach ($histories->get($sourceOrderId, collect()) as $history) {
                $changedByCompanyId = $history->changed_by_company_id;
                $mappedCompanyId = null;
                if ($changedByCompanyId !== null) {
                    $mappedCompanyId = $mappings['company_map'][(int) $changedByCompanyId]
                        ?? null;
                    if ($mappedCompanyId === null) {
                        throw new RuntimeException(
                            'Unmapped changed_by_company_id '.$changedByCompanyId
                            .' on history for source order '.$sourceOrderId
                        );
                    }
                }

                $target->table('order_status_histories')->insert([
                    'uuid' => (string) $history->uuid,
                    'order_id' => (int) $newOrderId,
                    'from_status' => $history->from_status,
                    'to_status' => $history->to_status,
                    'reason' => $history->reason,
                    'changed_by' => $this->mapUserId($history->changed_by, $mappings),
                    'changed_by_company_id' => $mappedCompanyId,
                    'created_at' => $history->created_at,
                ]);
                $copied['order_status_histories']++;
            }

            $shipment = $shipments->get($sourceOrderId);
            if ($shipment === null) {
                throw new RuntimeException('Missing shipment for source order '.$sourceOrderId);
            }

            $scaId = $shipment->supplier_courier_account_id !== null
                ? $this->mapRequired(
                    (int) $shipment->supplier_courier_account_id,
                    $mappings['sca_map'],
                    'supplier_courier_account_id'
                )
                : null;

            $target->table('shipments')->insert([
                'uuid' => (string) $shipment->uuid,
                'order_id' => (int) $newOrderId,
                'supplier_id' => (int) $mappings['supplier']->id,
                'courier_id' => $this->mapRequired((int) $shipment->courier_id, $mappings['courier_map'], 'shipment.courier_id'),
                'courier_service_id' => $this->mapRequired((int) $shipment->courier_service_id, $mappings['service_map'], 'shipment.courier_service_id'),
                'courier_city_id' => $this->mapRequired((int) $shipment->courier_city_id, $mappings['city_map'], 'shipment.courier_city_id'),
                'supplier_courier_account_id' => $scaId,
                'tracking_number' => (string) $shipment->tracking_number,
                'weight_snapshot' => $shipment->weight_snapshot,
                'courier_fee_snapshot' => $shipment->courier_fee_snapshot,
                'currency_id' => (int) $mappings['currency_id'],
                'pricing_rule_snapshot' => $shipment->pricing_rule_snapshot,
                'status' => (string) $shipment->status,
                'booked_at' => $shipment->booked_at,
                'booked_by' => $this->mapUserId($shipment->booked_by, $mappings),
                'external_booking_ref' => $shipment->external_booking_ref,
                'created_at' => $shipment->created_at,
                'updated_at' => $shipment->updated_at,
            ]);
            $copied['shipments']++;

            $fulfillment = $fulfillments->get($sourceOrderId);
            if ($fulfillment === null) {
                throw new RuntimeException('Missing fulfillment for source order '.$sourceOrderId);
            }

            $newFulfillmentId = $target->table('order_fulfillments')->insertGetId([
                'uuid' => (string) $fulfillment->uuid,
                'order_id' => (int) $newOrderId,
                'status' => (string) $fulfillment->status,
                'invoice_number' => $fulfillment->invoice_number,
                'invoice_generated_at' => $fulfillment->invoice_generated_at,
                'cancelled_at' => $fulfillment->cancelled_at,
                'cancelled_by' => $this->mapUserId($fulfillment->cancelled_by, $mappings),
                'created_by' => $this->mapUserId($fulfillment->created_by, $mappings),
                'updated_by' => $this->mapUserId($fulfillment->updated_by, $mappings),
                'created_at' => $fulfillment->created_at,
                'updated_at' => $fulfillment->updated_at,
            ]);
            $idMaps['fulfillments'][(int) $fulfillment->id] = (int) $newFulfillmentId;
            $copied['order_fulfillments']++;

            foreach ($events->get((int) $fulfillment->id, collect()) as $event) {
                $target->table('order_fulfillment_events')->insert([
                    'uuid' => (string) $event->uuid,
                    'order_id' => (int) $newOrderId,
                    'order_fulfillment_id' => (int) $newFulfillmentId,
                    'event_type' => (string) $event->event_type,
                    'actor_user_id' => $this->mapUserId($event->actor_user_id, $mappings),
                    'metadata' => $event->metadata,
                    'created_at' => $event->created_at,
                ]);
                $copied['order_fulfillment_events']++;
            }

            $reservation = $reservations->get($sourceOrderId);
            $sourceItem = $orderItems->first();
            if ($reservation === null || $sourceItem === null) {
                throw new RuntimeException('Missing stock reservation for source order '.$sourceOrderId);
            }

            $newItemId = $idMaps['order_items'][(int) $sourceItem->id];
            $newReservationId = $target->table('stock_reservations')->insertGetId([
                'uuid' => (string) $reservation->uuid,
                'order_id' => (int) $newOrderId,
                'order_item_id' => $newItemId,
                'product_variant_id' => (int) $fixture['product_variant_id'],
                'quantity' => (int) $reservation->quantity,
                'status' => (string) $reservation->status,
                'reserved_by' => $this->mapUserId($reservation->reserved_by, $mappings),
                'reserved_at' => $reservation->reserved_at,
                'released_at' => $reservation->released_at,
                'released_by' => $this->mapUserId($reservation->released_by, $mappings),
                'consumed_at' => $reservation->consumed_at,
                'created_at' => $reservation->created_at,
                'updated_at' => $reservation->updated_at,
            ]);
            $idMaps['reservations'][(int) $reservation->id] = (int) $newReservationId;
            $copied['stock_reservations']++;

            $consumption = $consumptions->get($sourceOrderId);
            if ($consumption === null) {
                throw new RuntimeException('Missing stock consumption for source order '.$sourceOrderId);
            }

            $target->table('stock_consumptions')->insert([
                'uuid' => (string) $consumption->uuid,
                'order_id' => (int) $newOrderId,
                'order_item_id' => $newItemId,
                'product_variant_id' => (int) $fixture['product_variant_id'],
                'stock_reservation_id' => (int) $newReservationId,
                'quantity' => (int) $consumption->quantity,
                'consumed_by' => $this->mapUserId($consumption->consumed_by, $mappings),
                'consumed_at' => $consumption->consumed_at,
                'created_at' => $consumption->created_at,
                'updated_at' => $consumption->updated_at,
            ]);
            $copied['stock_consumptions']++;
        }
    }

    /**
     * @param  array<string, mixed>  $mappings
     */
    private function mapUserId(mixed $sourceUserId, array $mappings): ?int
    {
        if ($sourceUserId === null) {
            return null;
        }

        $id = (int) $sourceUserId;
        if (! isset($mappings['user_map'][$id])) {
            throw new RuntimeException('Unmapped user id '.$id.' encountered during copy.');
        }

        return (int) $mappings['user_map'][$id];
    }

    /**
     * @param  array<int, int>  $map
     */
    private function mapRequired(int $sourceId, array $map, string $label): int
    {
        if (! isset($map[$sourceId])) {
            throw new RuntimeException('Unmapped '.$label.' source id '.$sourceId.'.');
        }

        return (int) $map[$sourceId];
    }

    /**
     * @param  array<string, mixed>  $mappings
     * @param  array<string, mixed>  $fixture
     * @return array<string, mixed>
     */
    private function verify(string $runId, string $marker, array $mappings, array $fixture): array
    {
        $target = $this->target();
        $resellerId = (int) $mappings['reseller']->id;
        $supplierId = (int) $mappings['supplier']->id;

        $orderCount = (int) $target->table('orders')->where('legacy_order_number', $marker)->count();
        $dispatched = (int) $target->table('orders')
            ->where('legacy_order_number', $marker)
            ->where('status', 'DISPATCHED')
            ->count();
        $resellerOwned = (int) $target->table('orders')
            ->where('legacy_order_number', $marker)
            ->where('reseller_id', $resellerId)
            ->count();
        $supplierOwned = (int) $target->table('orders')
            ->where('legacy_order_number', $marker)
            ->where('supplier_id', $supplierId)
            ->count();

        $courierSplit = $target->table('orders as o')
            ->join('shipments as s', 's.order_id', '=', 'o.id')
            ->join('couriers as c', 'c.id', '=', 's.courier_id')
            ->where('o.legacy_order_number', $marker)
            ->groupBy('c.code')
            ->orderBy('c.code')
            ->selectRaw('c.code, COUNT(*) as cnt')
            ->pluck('cnt', 'code')
            ->all();

        $shipments = (int) $target->table('shipments as s')
            ->join('orders as o', 'o.id', '=', 's.order_id')
            ->where('o.legacy_order_number', $marker)
            ->count();
        $items = (int) $target->table('order_items as oi')
            ->join('orders as o', 'o.id', '=', 'oi.order_id')
            ->where('o.legacy_order_number', $marker)
            ->where('oi.product_variant_id', (int) $fixture['product_variant_id'])
            ->where('oi.unit_cost_snapshot', '500.00')
            ->count();
        $addresses = (int) $target->table('order_addresses as oa')
            ->join('orders as o', 'o.id', '=', 'oa.order_id')
            ->where('o.legacy_order_number', $marker)
            ->count();
        $histories = (int) $target->table('order_status_histories as h')
            ->join('orders as o', 'o.id', '=', 'h.order_id')
            ->where('o.legacy_order_number', $marker)
            ->count();
        $fulfillments = (int) $target->table('order_fulfillments as f')
            ->join('orders as o', 'o.id', '=', 'f.order_id')
            ->where('o.legacy_order_number', $marker)
            ->count();
        $events = (int) $target->table('order_fulfillment_events as e')
            ->join('orders as o', 'o.id', '=', 'e.order_id')
            ->where('o.legacy_order_number', $marker)
            ->count();
        $reservations = (int) $target->table('stock_reservations as r')
            ->join('orders as o', 'o.id', '=', 'r.order_id')
            ->where('o.legacy_order_number', $marker)
            ->where('r.status', 'CONSUMED')
            ->count();
        $consumptions = (int) $target->table('stock_consumptions as c')
            ->join('orders as o', 'o.id', '=', 'c.order_id')
            ->where('o.legacy_order_number', $marker)
            ->count();

        $receiptImports = (int) $target->table('courier_receipt_imports')
            ->where('original_filename', 'like', '%settletest%'.$runId.'%')
            ->count();
        $receiptRows = (int) $target->table('courier_receipt_import_rows as r')
            ->join('orders as o', 'o.id', '=', 'r.matched_order_id')
            ->where('o.legacy_order_number', $marker)
            ->count();
        $settlementLines = (int) $target->table('supplier_settlement_invoice_lines as l')
            ->join('orders as o', 'o.id', '=', 'l.order_id')
            ->where('o.legacy_order_number', $marker)
            ->count();
        $settlementBatches = 0;
        if (Schema::hasTable('supplier_settlement_batches')) {
            // This copy never inserts settlement batches; count any rows tied to the run marker if a text column exists.
            $batchQuery = $target->table('supplier_settlement_batches');
            if (Schema::hasColumn('supplier_settlement_batches', 'notes')) {
                $settlementBatches = (int) $batchQuery->where('notes', 'like', '%'.$runId.'%')->count();
            } elseif (Schema::hasColumn('supplier_settlement_batches', 'remark')) {
                $settlementBatches = (int) $batchQuery->where('remark', 'like', '%'.$runId.'%')->count();
            }
        }

        $dispatchNoteTables = [
            'dispatch_notes',
            'dispatch_note_orders',
            'dispatch_note_items',
        ];
        $dispatchLinks = 0;
        foreach ($dispatchNoteTables as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            if (Schema::hasColumn($table, 'order_id')) {
                $dispatchLinks += (int) $target->table($table.' as d')
                    ->join('orders as o', 'o.id', '=', 'd.order_id')
                    ->where('o.legacy_order_number', $marker)
                    ->count();
            }
        }

        $trackingMatch = (int) $target->table('shipments as ts')
            ->join('orders as to_orders', 'to_orders.id', '=', 'ts.order_id')
            ->join(self::SOURCE_DATABASE.'.shipments as ss', 'ss.tracking_number', '=', 'ts.tracking_number')
            ->join(self::SOURCE_DATABASE.'.orders as so', 'so.id', '=', 'ss.order_id')
            ->where('to_orders.legacy_order_number', $marker)
            ->where('so.legacy_order_number', $marker)
            ->count();

        $failures = [];
        if ($orderCount !== 1000) {
            $failures[] = 'order_count='.$orderCount;
        }
        if ($dispatched !== 1000) {
            $failures[] = 'dispatched='.$dispatched;
        }
        if ($resellerOwned !== 1000) {
            $failures[] = 'reseller_owned='.$resellerOwned;
        }
        if ($supplierOwned !== 1000) {
            $failures[] = 'supplier_owned='.$supplierOwned;
        }
        if ((int) ($courierSplit['ROYAL'] ?? 0) !== 334
            || (int) ($courierSplit['TRANSEXPRESS'] ?? 0) !== 333
            || (int) ($courierSplit['FARDAR'] ?? 0) !== 333
        ) {
            $failures[] = 'courier_split='.json_encode($courierSplit);
        }
        foreach (
            [
                'shipments' => [$shipments, 1000],
                'items' => [$items, 1000],
                'addresses' => [$addresses, 1000],
                'histories' => [$histories, 6000],
                'fulfillments' => [$fulfillments, 1000],
                'events' => [$events, 9000],
                'reservations' => [$reservations, 1000],
                'consumptions' => [$consumptions, 1000],
                'tracking_match' => [$trackingMatch, 1000],
            ] as $label => [$actual, $expected]
        ) {
            if ($actual !== $expected) {
                $failures[] = $label.'='.$actual.' (expected '.$expected.')';
            }
        }
        if ($dispatchLinks !== 0) {
            $failures[] = 'dispatch_links='.$dispatchLinks;
        }
        if ($receiptImports !== 0 || $receiptRows !== 0) {
            $failures[] = 'receipt_imports='.$receiptImports.'/'.$receiptRows;
        }
        if ($settlementLines !== 0 || $settlementBatches !== 0) {
            $failures[] = 'settlement='.$settlementLines.'/'.$settlementBatches;
        }

        return [
            'ok' => $failures === [],
            'failures' => $failures,
            'counts' => [
                'orders' => $orderCount,
                'dispatched' => $dispatched,
                'reseller_owned' => $resellerOwned,
                'supplier_owned' => $supplierOwned,
                'courier_split' => $courierSplit,
                'shipments' => $shipments,
                'order_items' => $items,
                'addresses' => $addresses,
                'histories' => $histories,
                'fulfillments' => $fulfillments,
                'fulfillment_events' => $events,
                'reservations' => $reservations,
                'consumptions' => $consumptions,
                'tracking_match_source' => $trackingMatch,
                'dispatch_links' => $dispatchLinks,
                'receipt_imports' => $receiptImports,
                'receipt_rows' => $receiptRows,
                'settlement_lines' => $settlementLines,
                'settlement_batches' => $settlementBatches,
            ],
        ];
    }
}
