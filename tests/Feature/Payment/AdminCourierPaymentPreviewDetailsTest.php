<?php

namespace Tests\Feature\Payment;

use App\Models\User;
use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Enums\CompanyStatus;
use Feeder\Core\Enums\CourierReceiptImportRowMatchResult;
use Feeder\Core\Enums\CourierReceiptImportStatus;
use Feeder\Core\Enums\OrderSource;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\ShipmentStatus;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\Country;
use Feeder\Core\Models\Courier;
use Feeder\Core\Models\CourierCity;
use Feeder\Core\Models\CourierReceiptImport;
use Feeder\Core\Models\CourierReceiptImportRow;
use Feeder\Core\Models\CourierService;
use Feeder\Core\Models\Customer;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\Portal;
use Feeder\Core\Models\Shipment;
use Feeder\Core\Services\Courier\ReceiptImport\CourierReceiptImportService;
use Feeder\Core\Services\Courier\ReceiptImport\RoyalExpressInvoiceParser;
use Feeder\Core\Services\UuidService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Mockery;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

class AdminCourierPaymentPreviewDetailsTest extends TestCase
{
    use UsesMysqlTestDatabase;

    /** @var list<string> */
    private array $allowedPermissions = [];

    private ?CourierService $royalService = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpMysqlTestDatabase();
        config(['cache.default' => 'array']);
        $this->allowPermissions(['orders.view']);
        $this->royalService = $this->seedRoyalService();
    }

    protected function tearDown(): void
    {
        $this->tearDownMysqlTestDatabase();

        parent::tearDown();
    }

    public function test_preview_exposes_feeder_order_amount_courier_charge_and_reseller_company_for_matched_rows(): void
    {
        $tracking = 'RA-PV-'.Str::upper(Str::random(8));
        $orderNumber = 'ORD-PV-'.Str::upper(Str::random(6));

        $order = $this->seedDispatchedOrder(
            tracking: $tracking,
            orderNumber: $orderNumber,
            customerPayable: '1440.00',
            orderCourierFee: '999.00',
            shipmentCourierFee: '425.50',
            resellerCompanyName: 'Acme Reseller Co',
        );

        // Invoice financials intentionally differ from Feeder saved values.
        $csv = "Waybill Number,Order Number,Status,COD,Collected COD,Delivery Charge\n"
            .$tracking.",999999,DELIVERED,1,1,1\n";

        $payload = $this->previewCsv($csv, orderCount: 1);

        $this->assertFalse($payload['mutated_orders']);
        $this->assertTrue($payload['import']['delivery_status_import']);
        $this->assertSame(25, $payload['import']['pagination']['per_page']);
        $this->assertCount(1, $payload['rows']);

        $row = $payload['rows'][0];
        $this->assertSame($tracking, $row['waybill_number']);
        $this->assertSame($orderNumber, $row['order_number']);
        $this->assertSame('Acme Reseller Co', $row['reseller_company_name']);
        $this->assertSame('1440.00', $row['order_amount']);
        $this->assertSame('425.50', $row['courier_charge']);
        $this->assertSame(OrderStatus::DISPATCHED->value, $row['courier_status']);
        $this->assertSame('MATCHED', $row['match_result']);
        $this->assertNull($row['collected_cod']);
        $this->assertNull($row['delivery_charge']);
        $this->assertNotEquals('1.00', $row['courier_charge']);
        $this->assertNotEquals(number_format((float) $order->courier_fee_amount, 2, '.', ''), $row['courier_charge']);
        $this->assertSame(1, $payload['import']['summary']['matched']);
        $this->assertSame(1, $payload['import']['summary']['rows_in_file']);
    }

    public function test_preview_falls_back_to_order_courier_fee_when_matched_shipment_row_is_null(): void
    {
        $tracking = 'RA-FB-'.Str::upper(Str::random(8));

        $order = $this->seedDispatchedOrder(
            tracking: $tracking,
            orderNumber: 'ORD-FB-'.Str::upper(Str::random(6)),
            customerPayable: '500.00',
            orderCourierFee: '175.25',
            shipmentCourierFee: '10.00',
            resellerCompanyName: 'Fallback Reseller',
        );

        $admin = $this->makeAdmin();
        $import = CourierReceiptImport::query()->create([
            'courier_service_id' => $this->royalService->id,
            'uploaded_by' => $admin->id,
            'original_filename' => 'fallback.csv',
            'file_type' => 'csv',
            'stored_path' => 'courier-receipt-imports/test/fallback-'.Str::random(6).'.csv',
            'content_hash' => hash('sha256', 'fallback-'.Str::uuid()),
            'format_id' => RoyalExpressInvoiceParser::FORMAT_ID,
            'entered_order_count' => 1,
            'entered_total_collected_cod' => '0.00',
            'entered_delivery_charge' => '0.00',
            'entered_net_income' => '0.00',
            'file_row_count' => 1,
            'matched_count' => 1,
            'unmatched_count' => 0,
            'ambiguous_count' => 0,
            'duplicate_count' => 0,
            'previously_processed_count' => 0,
            'service_mismatch_count' => 0,
            'invalid_count' => 0,
            'file_has_cod_amounts' => false,
            'file_has_delivery_charges' => false,
            'order_count_matches' => true,
            'cod_totals_match' => null,
            'delivery_charge_totals_match' => null,
            'net_income_consistent' => true,
            'totals_reconcile' => true,
            'reconciliation_notes' => ['notes' => []],
            'status' => CourierReceiptImportStatus::PREVIEWED,
        ]);

        CourierReceiptImportRow::query()->create([
            'courier_receipt_import_id' => $import->id,
            'row_number' => 2,
            'raw_tracking_number' => $tracking,
            'normalized_tracking_number' => $tracking,
            'raw_order_number' => null,
            'raw_collected_cod' => '1.00',
            'raw_delivery_charge' => '1.00',
            'collected_cod' => null,
            'delivery_charge' => null,
            'match_result' => CourierReceiptImportRowMatchResult::MATCHED,
            'matched_order_id' => $order->id,
            'matched_shipment_id' => null,
            'matched_supplier_id' => $order->supplier_id,
            'matched_order_number' => $order->order_number,
            'matched_supplier_label' => 'Supplier',
            'order_status_snapshot' => OrderStatus::DISPATCHED->value,
            'message' => 'Matched',
        ]);

        $payload = $this->app->make(CourierReceiptImportService::class)
            ->getPreview($admin, $import->fresh(['rows', 'courierService.courier']));

        $row = $payload['rows'][0];
        $this->assertSame('500.00', $row['order_amount']);
        $this->assertSame('175.25', $row['courier_charge']);
        $this->assertSame('Fallback Reseller', $row['reseller_company_name']);
        $this->assertNotEquals('1.00', $row['courier_charge']);
        $this->assertNotEquals('10.00', $row['courier_charge']);
    }

    public function test_missing_reseller_company_name_does_not_break_preview_and_unmatched_omits_order_details(): void
    {
        $tracking = 'RA-MR-'.Str::upper(Str::random(8));
        $missingWaybill = 'RA-MISS-'.Str::upper(Str::random(8));

        $order = $this->seedDispatchedOrder(
            tracking: $tracking,
            orderNumber: 'ORD-MR-'.Str::upper(Str::random(6)),
            customerPayable: '200.00',
            orderCourierFee: '50.00',
            shipmentCourierFee: '50.00',
            resellerCompanyName: 'Temp Reseller',
            blankResellerCompanyName: true,
        );

        $csv = "Waybill Number,Order Number,Status\n"
            .$tracking.','.$order->order_number.",DELIVERED\n"
            .$missingWaybill.",999,DELIVERED\n";

        $payload = $this->previewCsv($csv, orderCount: 1);

        $this->assertSame('MATCHED', $payload['rows'][0]['match_result']);
        $this->assertSame('—', $payload['rows'][0]['reseller_company_name']);
        $this->assertSame('200.00', $payload['rows'][0]['order_amount']);

        $this->assertSame('UNMATCHED', $payload['rows'][1]['match_result']);
        $this->assertSame($missingWaybill, $payload['rows'][1]['waybill_number']);
        $this->assertSame('—', $payload['rows'][1]['order_number']);
        $this->assertNull($payload['rows'][1]['order_amount']);
        $this->assertNull($payload['rows'][1]['courier_charge']);
        $this->assertSame('—', $payload['rows'][1]['reseller_company_name']);
        $this->assertSame(1, $payload['import']['summary']['matched']);
        $this->assertSame(1, $payload['import']['summary']['unmatched']);
        $this->assertSame(2, $payload['import']['pagination']['total_rows']);
    }

    public function test_order_id_from_invoice_is_never_used_for_matching(): void
    {
        $realTracking = 'RA-REAL-'.Str::upper(Str::random(8));
        $orderNumber = '1214'.random_int(100, 999);

        $this->seedDispatchedOrder(
            tracking: $realTracking,
            orderNumber: (string) $orderNumber,
            customerPayable: '100.00',
            orderCourierFee: '25.00',
            shipmentCourierFee: '25.00',
            resellerCompanyName: 'Match By Waybill Only',
        );

        $csv = "Waybill Number,Order Number,Status\nWRONG-WAYBILL-".Str::random(6).','.$orderNumber.",DELIVERED\n";

        $payload = $this->previewCsv($csv, orderCount: 1);
        $row = $payload['rows'][0];

        $this->assertSame('UNMATCHED', $row['match_result']);
        $this->assertNull($row['order_amount']);
        $this->assertSame('—', $row['order_number']);
    }

    public function test_http_preview_endpoint_returns_enriched_rows_without_mutating_orders(): void
    {
        $tracking = 'RA-HTTP-'.Str::upper(Str::random(8));
        $orderNumber = 'ORD-HTTP-'.Str::upper(Str::random(6));

        $this->seedDispatchedOrder(
            tracking: $tracking,
            orderNumber: $orderNumber,
            customerPayable: '333.00',
            orderCourierFee: '40.00',
            shipmentCourierFee: '40.00',
            resellerCompanyName: 'HTTP Reseller',
        );

        $csv = "Waybill Number,Order Number,Status\n{$tracking},999,DELIVERED\n";

        $cod = number_format(random_int(1, 9999) / 100, 2, '.', '');

        $response = $this->actingAs($this->makeAdmin())
            ->postJson(route('payments.courier.preview'), [
                'courier_service' => $this->royalService?->uuid,
                'order_count' => 1,
                'total_collected_cod' => $cod,
                'delivery_charge' => '0.00',
                'net_income' => $cod,
                'file' => UploadedFile::fake()->createWithContent('royal-http-'.Str::random(6).'.csv', $csv),
            ])
            ->assertOk()
            ->assertJsonPath('data.mutated_orders', false);

        $row = $response->json('data.rows.0');
        $this->assertSame($tracking, $row['waybill_number']);
        $this->assertSame($orderNumber, $row['order_number']);
        $this->assertSame('333.00', $row['order_amount']);
        $this->assertSame('40.00', $row['courier_charge']);
        $this->assertSame('HTTP Reseller', $row['reseller_company_name']);
        $this->assertSame('MATCHED', $row['match_result']);
    }

    /**
     * @return array<string, mixed>
     */
    private function previewCsv(string $csv, int $orderCount): array
    {
        $service = $this->app->make(CourierReceiptImportService::class);

        // Unique entered totals avoid content-hash short-circuit against leftover PREVIEWED
        // imports in the shared local MySQL database.
        $cod = number_format(random_int(1, 9999) / 100, 2, '.', '');
        $charge = '0.00';

        return $service->uploadAndPreview(
            $this->makeAdmin(),
            $this->royalService,
            UploadedFile::fake()->createWithContent('royal-'.Str::random(8).'.csv', $csv),
            $orderCount,
            $cod,
            $charge,
            $cod,
        );
    }

    private function seedRoyalService(): CourierService
    {
        $courier = Courier::query()->firstOrCreate(
            ['code' => 'ROYAL'],
            ['name' => 'Royal Express', 'is_active' => true]
        );
        $courier->forceFill(['name' => 'Royal Express', 'is_active' => true])->save();

        $service = CourierService::query()->firstOrCreate(
            ['courier_id' => $courier->id, 'code' => 'STANDARD'],
            [
                'name' => 'Standard Delivery',
                'external_service_id' => 'royal-standard',
                'is_active' => true,
            ]
        );
        $service->forceFill(['is_active' => true])->save();

        return $service->fresh('courier');
    }

    private function seedDispatchedOrder(
        string $tracking,
        string $orderNumber,
        string $customerPayable,
        string $orderCourierFee,
        string $shipmentCourierFee,
        string $resellerCompanyName,
        bool $blankResellerCompanyName = false,
    ): Order {
        $market = Market::query()->where('code', 'lk')->first()
            ?? Market::query()->orderBy('id')->firstOrFail();

        $supplierPortal = Portal::query()->firstOrCreate(
            ['code' => PortalCode::SUPPLIER->value],
            [
                'uuid' => UuidService::generate(),
                'name' => 'Supplier Portal',
                'subdomain' => 'supplier',
                'description' => 'Supplier Portal',
                'is_active' => true,
            ]
        );
        $resellerPortal = Portal::query()->firstOrCreate(
            ['code' => PortalCode::RESELLER->value],
            [
                'uuid' => UuidService::generate(),
                'name' => 'Reseller Portal',
                'subdomain' => 'reseller',
                'description' => 'Reseller Portal',
                'is_active' => true,
            ]
        );

        $supplierCompany = Company::query()->create([
            'uuid' => UuidService::generate(),
            'portal_id' => $supplierPortal->id,
            'name' => 'Preview Supplier '.Str::lower(Str::random(4)),
            'email' => 'preview-supplier-co-'.Str::uuid().'@feeder.local',
            'phone' => '076'.random_int(100000, 999999),
            'registration_number' => 'PRS-'.Str::random(6),
            'status' => CompanyStatus::ACTIVE->value,
            'operation_market_id' => $market->id,
        ]);

        $resellerCompany = Company::query()->create([
            'uuid' => UuidService::generate(),
            'portal_id' => $resellerPortal->id,
            'name' => $resellerCompanyName,
            'email' => 'preview-reseller-co-'.Str::uuid().'@feeder.local',
            'phone' => '077'.random_int(100000, 999999),
            'registration_number' => 'PRR-'.Str::random(6),
            'status' => CompanyStatus::ACTIVE->value,
        ]);

        $supplier = User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => $supplierCompany->id,
            'email' => 'preview-supplier-'.Str::uuid().'@feeder.local',
            'phone' => '071'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::OWNER->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);
        $supplierCompany->forceFill(['owner_user_id' => $supplier->id])->save();

        $reseller = User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => $resellerCompany->id,
            'email' => 'preview-reseller-'.Str::uuid().'@feeder.local',
            'phone' => '072'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::OWNER->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);
        $resellerCompany->forceFill(['owner_user_id' => $reseller->id])->save();

        $country = Country::query()->where('iso_code', 'LK')->first()
            ?? Country::query()->orderBy('id')->firstOrFail();

        $customer = Customer::query()->create([
            'uuid' => UuidService::generate(),
            'display_name' => 'Preview Customer',
            'primary_country_id' => $country->id,
            'is_banned' => false,
        ]);

        $order = Order::query()->create([
            'uuid' => (string) Str::uuid(),
            'order_number' => $orderNumber,
            'source' => OrderSource::MANUAL,
            'status' => OrderStatus::DISPATCHED,
            'market_id' => $market->id,
            'currency_id' => $market->currency_id,
            'market_code_snapshot' => $market->code,
            'currency_code_snapshot' => 'LKR',
            'reseller_id' => $reseller->id,
            'reseller_company_id' => $resellerCompany->id,
            'supplier_id' => $supplier->id,
            'customer_id' => $customer->id,
            'customer_name_snapshot' => 'Preview Customer',
            'primary_phone_snapshot' => '070'.random_int(1000000, 9999999),
            'primary_phone_country_id' => $country->id,
            'items_subtotal' => 100,
            'discount_amount' => 0,
            'courier_fee_amount' => $orderCourierFee,
            'customer_payable_amount' => $customerPayable,
            'total_weight' => 0.5,
            'created_by' => $reseller->id,
            'updated_by' => $reseller->id,
        ]);

        $city = CourierCity::query()
            ->where('courier_id', $this->royalService->courier_id)
            ->orderBy('id')
            ->first();

        if ($city === null) {
            $city = CourierCity::query()->create([
                'courier_id' => $this->royalService->courier_id,
                'external_id' => 'preview-city-'.$this->royalService->id,
                'name' => 'Preview City',
                'city_name' => 'Colombo',
                'is_active' => true,
            ]);
        }

        Shipment::query()->create([
            'uuid' => (string) Str::uuid(),
            'order_id' => $order->id,
            'supplier_id' => $supplier->id,
            'courier_id' => $this->royalService->courier_id,
            'courier_service_id' => $this->royalService->id,
            'courier_city_id' => $city->id,
            'tracking_number' => $tracking,
            'status' => ShipmentStatus::BOOKED,
            'weight_snapshot' => 0.5,
            'courier_fee_snapshot' => $shipmentCourierFee,
            'currency_id' => $market->currency_id,
        ]);

        if ($blankResellerCompanyName) {
            $resellerCompany->forceFill(['name' => ''])->save();
        }

        return $order->fresh();
    }

    /**
     * @param  list<string>  $permissions
     */
    private function allowPermissions(array $permissions): void
    {
        $this->allowedPermissions = $permissions;

        $permissionService = Mockery::mock(PermissionService::class);
        $permissionService->shouldReceive('hasPermission')
            ->andReturnUsing(fn ($user, string $permission): bool => in_array($permission, $this->allowedPermissions, true));
        $permissionService->shouldReceive('hasAnyPermission')
            ->andReturnUsing(fn ($user, array $permissions): bool => collect($permissions)->intersect($this->allowedPermissions)->isNotEmpty());
        $permissionService->shouldReceive('hasAllPermissions')
            ->andReturnUsing(fn ($user, array $permissions): bool => collect($permissions)->diff($this->allowedPermissions)->isEmpty());

        $this->app->instance(PermissionService::class, $permissionService);
    }

    private function makeAdmin(): User
    {
        return User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => null,
            'email' => 'admin-courier-preview-details-'.Str::uuid().'@feeder.local',
            'phone' => '071'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);
    }
}
