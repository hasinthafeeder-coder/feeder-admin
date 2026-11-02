<?php

namespace Tests\Feature\Payment;

use App\Models\User;
use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Enums\CompanyStatus;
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
use Feeder\Core\Models\CourierMarketPricing;
use Feeder\Core\Models\CourierReceiptImport;
use Feeder\Core\Models\CourierService;
use Feeder\Core\Models\Customer;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\Portal;
use Feeder\Core\Models\Shipment;
use Feeder\Core\Services\Courier\ReceiptImport\CourierReceiptImportService;
use Feeder\Core\Services\Order\CourierFeeCalculator;
use Feeder\Core\Services\UuidService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Mockery;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

/**
 * Regression: Feeder courier fees come from CourierMarketPricing.first_kg_fee
 * (Admin-configured market pricing), never from courier invoice delivery charges.
 */
class AdminCourierFeeSourceRuleTest extends TestCase
{
    use UsesMysqlTestDatabase;

    /** @var list<string> */
    private array $allowedPermissions = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpMysqlTestDatabase();
        config(['cache.default' => 'array']);
        $this->allowPermissions(['orders.view', 'orders.bulk-delivery-update']);
    }

    protected function tearDown(): void
    {
        $this->tearDownMysqlTestDatabase();

        parent::tearDown();
    }

    public function test_invoice_delivery_charge_and_entered_charge_do_not_overwrite_configured_first_kg_fee_or_snapshots(): void
    {
        $service = $this->seedCourierService('ROYAL', 'Royal Express');
        $market = Market::query()->where('code', 'lk')->first()
            ?? Market::query()->orderBy('id')->firstOrFail();

        $pricing = CourierMarketPricing::query()->updateOrCreate(
            [
                'courier_id' => $service->courier_id,
                'market_id' => $market->id,
            ],
            [
                'currency_id' => $market->currency_id,
                'first_kg_fee' => 700.00,
                'additional_kg_fee' => 200.00,
                'is_active' => true,
            ]
        );

        $tracking = 'RA-FEE-'.Str::upper(Str::random(8));
        $order = $this->seedDispatchedOrder(
            $service,
            $tracking,
            'ORD-FEE-'.Str::upper(Str::random(5)),
            orderCourierFee: '250.00',
            shipmentCourierFee: '250.00',
        );
        $shipment = Shipment::query()->where('order_id', $order->id)->firstOrFail();

        $beforePricing = (string) $pricing->fresh()->first_kg_fee;
        $beforeOrderFee = (string) $order->courier_fee_amount;
        $beforeShipmentFee = (string) $shipment->courier_fee_snapshot;
        $beforePayable = (string) $order->customer_payable_amount;

        // Entered delivery charge differs from Feeder fee; invoice column is ignored by Royal parser
        // but operator-entered charge is persisted on the import for reconciliation only.
        $enteredCharge = '999.00';
        $enteredCod = '1500.00';
        $csv = "Waybill Number,Order Number,Status,Delivery Charge\n"
            .$tracking.",1,DELIVERED,888.00\n";

        $payload = $this->app->make(CourierReceiptImportService::class)->uploadAndPreview(
            $this->makeAdmin(),
            $service,
            UploadedFile::fake()->createWithContent('fee-source-'.Str::random(6).'.csv', $csv),
            1,
            $enteredCod,
            $enteredCharge,
            number_format((float) $enteredCod - (float) $enteredCharge, 2, '.', ''),
        );

        $import = CourierReceiptImport::query()
            ->where('uuid', $payload['import']['id'])
            ->with('rows')
            ->firstOrFail();

        $this->assertSame($enteredCharge, (string) $import->entered_delivery_charge);
        $this->assertSame('250.00', $payload['rows'][0]['courier_charge']);
        $this->assertNotEquals($enteredCharge, $payload['rows'][0]['courier_charge']);
        $this->assertNotEquals('888.00', $payload['rows'][0]['courier_charge']);

        $this->app->make(CourierReceiptImportService::class)
            ->confirm($this->makeAdmin(), $import);

        $order->refresh();
        $shipment->refresh();
        $pricing->refresh();

        $this->assertSame(OrderStatus::DELIVERED, $order->status);
        $this->assertSame($beforePricing, (string) $pricing->first_kg_fee);
        $this->assertSame($beforeOrderFee, (string) $order->courier_fee_amount);
        $this->assertSame($beforeShipmentFee, (string) $shipment->courier_fee_snapshot);
        $this->assertSame($beforePayable, (string) $order->customer_payable_amount);
        $this->assertSame('700.00', (string) $pricing->first_kg_fee);
    }

    public function test_updating_configured_first_kg_fee_affects_future_resolution_but_not_historical_snapshots(): void
    {
        $service = $this->seedCourierService('ROYAL', 'Royal Express');
        $market = Market::query()->where('code', 'lk')->first()
            ?? Market::query()->orderBy('id')->firstOrFail();

        $pricing = CourierMarketPricing::query()->updateOrCreate(
            [
                'courier_id' => $service->courier_id,
                'market_id' => $market->id,
            ],
            [
                'currency_id' => $market->currency_id,
                'first_kg_fee' => 600.00,
                'additional_kg_fee' => 100.00,
                'is_active' => true,
            ]
        );

        $order = $this->seedDispatchedOrder(
            $service,
            'RA-HIST-'.Str::upper(Str::random(8)),
            'ORD-HIST-'.Str::upper(Str::random(5)),
            orderCourierFee: '600.00',
            shipmentCourierFee: '600.00',
        );
        $shipment = Shipment::query()->where('order_id', $order->id)->firstOrFail();

        $calculator = $this->app->make(CourierFeeCalculator::class);
        $this->assertSame(600.00, $calculator->calculate($pricing->fresh(), 1.0));

        $pricing->forceFill(['first_kg_fee' => 750.00])->save();

        $this->assertSame(750.00, $calculator->calculate($pricing->fresh(), 1.0));

        $order->refresh();
        $shipment->refresh();

        $this->assertSame('600.00', (string) $order->courier_fee_amount);
        $this->assertSame('600.00', (string) $shipment->courier_fee_snapshot);
        $this->assertSame('750.00', (string) $pricing->fresh()->first_kg_fee);
    }

    private function seedCourierService(string $code, string $name): CourierService
    {
        $courier = Courier::query()->firstOrCreate(
            ['code' => $code],
            ['name' => $name, 'is_active' => true]
        );
        $courier->forceFill(['name' => $name, 'is_active' => true])->save();

        $service = CourierService::query()->firstOrCreate(
            ['courier_id' => $courier->id, 'code' => 'STANDARD'],
            [
                'name' => 'Standard Delivery',
                'external_service_id' => strtolower($code).'-standard',
                'is_active' => true,
            ]
        );
        $service->forceFill(['is_active' => true])->save();

        return $service->fresh('courier');
    }

    private function seedDispatchedOrder(
        CourierService $service,
        string $tracking,
        string $orderNumber,
        string $orderCourierFee = '250.00',
        string $shipmentCourierFee = '250.00',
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
            'name' => 'Fee Rule Supplier '.Str::lower(Str::random(4)),
            'email' => 'fee-supplier-co-'.Str::uuid().'@feeder.local',
            'phone' => '076'.random_int(100000, 999999),
            'registration_number' => 'FRS-'.Str::random(6),
            'status' => CompanyStatus::ACTIVE->value,
            'operation_market_id' => $market->id,
        ]);

        $resellerCompany = Company::query()->create([
            'uuid' => UuidService::generate(),
            'portal_id' => $resellerPortal->id,
            'name' => 'Fee Rule Reseller '.Str::lower(Str::random(4)),
            'email' => 'fee-reseller-co-'.Str::uuid().'@feeder.local',
            'phone' => '077'.random_int(100000, 999999),
            'registration_number' => 'FRR-'.Str::random(6),
            'status' => CompanyStatus::ACTIVE->value,
        ]);

        $supplier = User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => $supplierCompany->id,
            'email' => 'fee-supplier-'.Str::uuid().'@feeder.local',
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
            'email' => 'fee-reseller-'.Str::uuid().'@feeder.local',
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
            'display_name' => 'Fee Rule Customer',
            'primary_country_id' => $country->id,
            'is_banned' => false,
        ]);

        $orderFee = round((float) $orderCourierFee, 2);
        $itemsSubtotal = 1000.00;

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
            'customer_name_snapshot' => 'Fee Rule Customer',
            'primary_phone_snapshot' => '070'.random_int(1000000, 9999999),
            'primary_phone_country_id' => $country->id,
            'items_subtotal' => $itemsSubtotal,
            'discount_amount' => 0,
            'courier_fee_amount' => $orderFee,
            'customer_payable_amount' => round($itemsSubtotal + $orderFee, 2),
            'total_weight' => 1.0,
            'created_by' => $reseller->id,
            'updated_by' => $reseller->id,
        ]);

        $city = CourierCity::query()
            ->where('courier_id', $service->courier_id)
            ->orderBy('id')
            ->first();

        if ($city === null) {
            $city = CourierCity::query()->create([
                'courier_id' => $service->courier_id,
                'external_id' => 'fee-city-'.$service->id.'-'.Str::random(4),
                'name' => 'Fee City',
                'city_name' => 'Colombo',
                'is_active' => true,
            ]);
        }

        Shipment::query()->create([
            'uuid' => (string) Str::uuid(),
            'order_id' => $order->id,
            'supplier_id' => $supplier->id,
            'courier_id' => $service->courier_id,
            'courier_service_id' => $service->id,
            'courier_city_id' => $city->id,
            'tracking_number' => $tracking,
            'status' => ShipmentStatus::BOOKED,
            'weight_snapshot' => 1.0,
            'courier_fee_snapshot' => round((float) $shipmentCourierFee, 2),
            'currency_id' => $market->currency_id,
            'pricing_rule_snapshot' => [
                'first_kg_fee' => 600.00,
                'additional_kg_fee' => 100.00,
            ],
        ]);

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
            'email' => 'admin-courier-fee-source-'.Str::uuid().'@feeder.local',
            'phone' => '071'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);
    }
}
