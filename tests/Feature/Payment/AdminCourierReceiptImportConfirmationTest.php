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
use Feeder\Core\Models\CourierService;
use Feeder\Core\Models\Customer;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\OrderStatusHistory;
use Feeder\Core\Models\Portal;
use Feeder\Core\Models\Shipment;
use Feeder\Core\Models\StockConsumption;
use Feeder\Core\Models\StockReservation;
use Feeder\Core\Services\Courier\ReceiptImport\CourierReceiptImportService;
use Feeder\Core\Services\Order\OrderStatusService;
use Feeder\Core\Services\UuidService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Mockery;
use RuntimeException;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

class AdminCourierReceiptImportConfirmationTest extends TestCase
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

    public function test_royal_express_confirm_transitions_dispatched_orders_to_delivered(): void
    {
        $service = $this->seedCourierService('ROYAL', 'Royal Express');
        $tracking = 'RA-CF-'.Str::upper(Str::random(8));
        $order = $this->seedDispatchedOrder($service, $tracking, 'ORD-RA-'.Str::upper(Str::random(5)));

        $csv = "Waybill Number,Order Number,Status\n{$tracking},999,DELIVERED\n";
        $import = $this->previewImport($service, $csv, orderCount: 1);

        $admin = $this->makeAdmin();
        $result = $this->app->make(CourierReceiptImportService::class)->confirm($admin, $import);

        $this->assertSame(CourierReceiptImportStatus::CONFIRMED->value, $result['import']['status']);
        $this->assertSame(1, $result['confirmation']['delivered_count']);
        $this->assertSame(0, $result['confirmation']['ineligible_count']);
        $this->assertTrue($result['mutated_orders']);

        $import->refresh();
        $this->assertSame((int) $admin->id, (int) $import->confirmed_by);
        $this->assertNotNull($import->confirmed_at);
        $this->assertSame(1, (int) ($import->confirmation_summary['delivered_count'] ?? -1));
        $this->assertSame(0, (int) ($import->confirmation_summary['skipped_count'] ?? -1));
        $this->assertSame(0, (int) ($import->confirmation_summary['ineligible_count'] ?? -1));
        $this->assertSame(1, (int) ($result['import']['confirmation_summary']['delivered_count'] ?? -1));

        $order->refresh();
        $this->assertSame(OrderStatus::DELIVERED, $order->status);
        $this->assertNotNull($order->delivered_at);
        $this->assertDatabaseHas('order_status_histories', [
            'order_id' => $order->id,
            'from_status' => OrderStatus::DISPATCHED->value,
            'to_status' => OrderStatus::DELIVERED->value,
        ]);
        $this->assertTrue(
            OrderStatusHistory::query()
                ->where('order_id', $order->id)
                ->where('to_status', OrderStatus::DELIVERED->value)
                ->where('reason', 'like', '%'.$import->uuid.'%')
                ->exists()
        );
    }

    public function test_transexpress_and_fardar_confirm_use_same_safe_workflow(): void
    {
        foreach ([
            [
                'code' => 'TRANSEXPRESS',
                'name' => 'TransExpress',
                'csv' => static function (string $tracking): string {
                    return "Order Date,Waybill ID,Order No,Invoice No,VAT Percentage,Commission Percentage,Collected COD,Delivery Charge,Total Commission,Payable,Weight,Order Status\n"
                        ."2026-10-05 11:31:49,{$tracking},1214011,TRA-1,0,0,1500,250,100,1150,1.2,Delivered\n";
                },
            ],
            [
                'code' => 'FARDAR',
                'name' => 'Fardar Express Domestic',
                'csv' => static function (string $tracking): string {
                    return 'Waybill ID,Order ID,Weight (kg),Client,Order Date,Last Scan Date,Parcel Descp,Delivered By,Delivery Status,Amount,Delivery Fee,COD Commission,Return Fee'."\n"
                        ."{$tracking},939667,1,Client,2026-08-21 16:51:56,2026-08-29 08:39:28,Item,Agent,Delivered,1440,425.00,0,0.00\n";
                },
            ],
        ] as $case) {
            $service = $this->seedCourierService($case['code'], $case['name']);
            $tracking = substr($case['code'], 0, 2).'-CF-'.Str::upper(Str::random(8));
            $order = $this->seedDispatchedOrder($service, $tracking, 'ORD-'.Str::upper(Str::random(6)));
            $import = $this->previewImport($service, ($case['csv'])($tracking), orderCount: 1);

            $result = $this->app->make(CourierReceiptImportService::class)
                ->confirm($this->makeAdmin(), $import);

            $this->assertSame(1, $result['confirmation']['delivered_count'], $case['code']);
            $order->refresh();
            $this->assertSame(OrderStatus::DELIVERED, $order->status, $case['code']);
            $this->assertNotNull($order->delivered_at, $case['code']);
            $this->assertDatabaseHas('order_status_histories', [
                'order_id' => $order->id,
                'from_status' => OrderStatus::DISPATCHED->value,
                'to_status' => OrderStatus::DELIVERED->value,
            ]);
        }
    }

    public function test_confirmed_import_cannot_be_processed_a_second_time(): void
    {
        $service = $this->seedCourierService('ROYAL', 'Royal Express');
        $tracking = 'RA-IDEM-'.Str::upper(Str::random(8));
        $order = $this->seedDispatchedOrder($service, $tracking, 'ORD-IDEM-'.Str::upper(Str::random(5)));
        $import = $this->previewImport(
            $service,
            "Waybill Number,Order Number,Status\n{$tracking},1,DELIVERED\n",
            orderCount: 1
        );

        $serviceLayer = $this->app->make(CourierReceiptImportService::class);
        $admin = $this->makeAdmin();
        $serviceLayer->confirm($admin, $import);

        $historyCount = OrderStatusHistory::query()
            ->where('order_id', $order->id)
            ->where('to_status', OrderStatus::DELIVERED->value)
            ->count();

        try {
            $serviceLayer->confirm($admin, $import->fresh());
            $this->fail('Expected ValidationException for second confirmation.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('already been confirmed', $exception->errors()['import'][0]);
        }

        $this->assertSame(
            $historyCount,
            OrderStatusHistory::query()
                ->where('order_id', $order->id)
                ->where('to_status', OrderStatus::DELIVERED->value)
                ->count()
        );
        $this->assertSame(CourierReceiptImportStatus::CONFIRMED, $import->fresh()->status);
    }

    public function test_blocked_imports_cannot_be_confirmed(): void
    {
        $service = $this->seedCourierService('ROYAL', 'Royal Express');
        $missing = 'RA-MISS-'.Str::upper(Str::random(8));
        $import = $this->previewImport(
            $service,
            "Waybill Number,Order Number,Status\n{$missing},1,DELIVERED\n",
            orderCount: 1
        );

        $blocked = $import->reconciliation_notes['confirmation_blocked_reasons'] ?? [];
        $this->assertNotEmpty($blocked);

        try {
            $this->app->make(CourierReceiptImportService::class)
                ->confirm($this->makeAdmin(), $import);
            $this->fail('Expected ValidationException for blocked import.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('blocked', strtolower($exception->errors()['import'][0]));
        }

        $this->assertSame(CourierReceiptImportStatus::PREVIEWED, $import->fresh()->status);
        $this->assertNull($import->fresh()->confirmed_at);
    }

    public function test_order_becoming_ineligible_after_preview_is_not_delivered(): void
    {
        $service = $this->seedCourierService('ROYAL', 'Royal Express');
        $tracking = 'RA-INEL-'.Str::upper(Str::random(8));
        $order = $this->seedDispatchedOrder($service, $tracking, 'ORD-INEL-'.Str::upper(Str::random(5)));
        $import = $this->previewImport(
            $service,
            "Waybill Number,Order Number,Status\n{$tracking},1,DELIVERED\n",
            orderCount: 1
        );

        $order->forceFill([
            'status' => OrderStatus::RETURNED,
            'returned_at' => now(),
        ])->save();

        $result = $this->app->make(CourierReceiptImportService::class)
            ->confirm($this->makeAdmin(), $import);

        $this->assertSame(0, $result['confirmation']['delivered_count']);
        $this->assertSame(1, $result['confirmation']['ineligible_count']);
        $this->assertFalse($result['mutated_orders']);
        $this->assertSame(OrderStatus::RETURNED, $order->fresh()->status);
        $this->assertSame(CourierReceiptImportStatus::CONFIRMED, $import->fresh()->status);
        $this->assertDatabaseMissing('order_status_histories', [
            'order_id' => $order->id,
            'to_status' => OrderStatus::DELIVERED->value,
        ]);
    }

    public function test_mixed_delivery_and_return_rolls_back_when_return_stock_cannot_be_restored(): void
    {
        $service = $this->seedCourierService('ROYAL', 'Royal Express');
        $deliveredTracking = 'RA-OK-'.Str::upper(Str::random(8));
        $returnedTracking = 'RA-RET-'.Str::upper(Str::random(8));
        $deliveredOrder = $this->seedDispatchedOrder($service, $deliveredTracking, 'ORD-OK-'.Str::upper(Str::random(5)));
        $returnedOrder = $this->seedDispatchedOrder($service, $returnedTracking, 'ORD-RET-'.Str::upper(Str::random(5)));

        $csv = "Waybill Number,Order Number,Status\n"
            ."{$deliveredTracking},1,DELIVERED\n"
            ."{$returnedTracking},2,RETURNED TO MERCHANT\n";
        $import = $this->previewImport($service, $csv, orderCount: 2);

        try {
            $this->app->make(CourierReceiptImportService::class)
                ->confirm($this->makeAdmin(), $import);
            $this->fail('A return without stock consumption must roll the whole import back.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('rolled back', strtolower($exception->errors()['import'][0]));
        }

        $this->assertSame(CourierReceiptImportStatus::PREVIEWED, $import->fresh()->status);
        $this->assertSame(OrderStatus::DISPATCHED, $deliveredOrder->fresh()->status);
        $this->assertNull($deliveredOrder->fresh()->delivered_at);
        $this->assertSame(OrderStatus::DISPATCHED, $returnedOrder->fresh()->status);
        $this->assertNull($returnedOrder->fresh()->returned_at);
    }

    public function test_non_matched_row_kinds_cannot_trigger_transitions(): void
    {
        $service = $this->seedCourierService('ROYAL', 'Royal Express');
        $other = $this->seedCourierService('TRANSEXPRESS', 'TransExpress');

        $duplicate = 'RA-DUP-'.Str::upper(Str::random(8));
        $ambiguous = 'RA-AMB-'.Str::upper(Str::random(8));
        $mismatch = 'RA-MM-'.Str::upper(Str::random(8));
        $invalidPack = 'RA-INV-'.Str::upper(Str::random(8));
        $unmatched = 'RA-UNM-'.Str::upper(Str::random(8));

        $dupOrder = $this->seedDispatchedOrder($service, $duplicate, 'ORD-DUP-'.Str::upper(Str::random(4)));
        $ambOrderA = $this->seedDispatchedOrder($service, $ambiguous, 'ORD-AMB-A-'.Str::upper(Str::random(4)));
        $ambOrderB = $this->seedDispatchedOrder($service, $ambiguous.'-B', 'ORD-AMB-B-'.Str::upper(Str::random(4)));
        // Force ambiguous tracking collision on same service.
        Shipment::query()->where('order_id', $ambOrderB->id)->update(['tracking_number' => $ambiguous]);

        $mismatchOrder = $this->seedDispatchedOrder($other, $mismatch, 'ORD-MM-'.Str::upper(Str::random(4)));
        $invalidOrder = $this->seedDispatchedOrder($service, $invalidPack, 'ORD-INV-'.Str::upper(Str::random(4)));
        $invalidOrder->forceFill(['status' => OrderStatus::CONFIRMED])->save();

        $csv = "Waybill Number,Order Number,Status\n"
            ."{$duplicate},1,DELIVERED\n"
            ."{$duplicate},1,DELIVERED\n"
            ."{$ambiguous},2,DELIVERED\n"
            ."{$mismatch},3,DELIVERED\n"
            ."{$invalidPack},4,DELIVERED\n"
            ."{$unmatched},5,DELIVERED\n";

        $import = $this->previewImport($service, $csv, orderCount: 6);
        $results = $import->rows->pluck('match_result')->map(
            static fn ($r) => $r instanceof CourierReceiptImportRowMatchResult ? $r->value : (string) $r
        )->all();

        $this->assertContains(CourierReceiptImportRowMatchResult::DUPLICATE->value, $results);
        $this->assertContains(CourierReceiptImportRowMatchResult::AMBIGUOUS->value, $results);
        $this->assertContains(CourierReceiptImportRowMatchResult::SERVICE_MISMATCH->value, $results);
        $this->assertContains(CourierReceiptImportRowMatchResult::INVALID->value, $results);
        $this->assertContains(CourierReceiptImportRowMatchResult::UNMATCHED->value, $results);

        try {
            $this->app->make(CourierReceiptImportService::class)
                ->confirm($this->makeAdmin(), $import);
            $this->fail('Expected blocked confirmation.');
        } catch (ValidationException) {
            // expected
        }

        foreach ([$dupOrder, $ambOrderA, $ambOrderB, $mismatchOrder, $invalidOrder] as $order) {
            $fresh = $order->fresh();
            $this->assertNotSame(OrderStatus::DELIVERED, $fresh->status);
            $this->assertNull($fresh->delivered_at);
        }
    }

    public function test_unauthorized_users_cannot_confirm(): void
    {
        $service = $this->seedCourierService('ROYAL', 'Royal Express');
        $tracking = 'RA-AUTH-'.Str::upper(Str::random(8));
        $order = $this->seedDispatchedOrder($service, $tracking, 'ORD-AUTH-'.Str::upper(Str::random(5)));
        $import = $this->previewImport(
            $service,
            "Waybill Number,Order Number,Status\n{$tracking},1,DELIVERED\n",
            orderCount: 1
        );

        $this->allowPermissions(['orders.view']);

        $this->actingAs($this->makeAdmin())
            ->postJson(route('payments.courier.imports.confirm', $import))
            ->assertForbidden();

        $this->assertSame(OrderStatus::DISPATCHED, $order->fresh()->status);
        $this->assertSame(CourierReceiptImportStatus::PREVIEWED, $import->fresh()->status);
    }

    public function test_http_confirm_returns_authoritative_counts_after_commit(): void
    {
        $service = $this->seedCourierService('ROYAL', 'Royal Express');
        $tracking = 'RA-HTTP-'.Str::upper(Str::random(8));
        $order = $this->seedDispatchedOrder($service, $tracking, 'ORD-HTTP-'.Str::upper(Str::random(5)));
        $import = $this->previewImport(
            $service,
            "Waybill Number,Order Number,Status\n{$tracking},1,DELIVERED\n",
            orderCount: 1
        );

        $summaryUrl = route('payments.courier.imports.summary', $import);

        $this->actingAs($this->makeAdmin())
            ->postJson(route('payments.courier.imports.confirm', $import))
            ->assertOk()
            ->assertJsonPath('data.import.status', CourierReceiptImportStatus::CONFIRMED->value)
            ->assertJsonPath('data.confirmation.delivered_count', 1)
            ->assertJsonPath('data.mutated_orders', true)
            ->assertJsonPath('data.summary_url', $summaryUrl)
            ->assertJsonPath('redirect_url', $summaryUrl);

        $this->assertSame(OrderStatus::DELIVERED, $order->fresh()->status);
        $this->assertNotNull($import->fresh()->confirmation_summary);
    }

    public function test_concurrent_confirmation_loser_does_not_duplicate_processing(): void
    {
        $service = $this->seedCourierService('ROYAL', 'Royal Express');
        $tracking = 'RA-RACE-'.Str::upper(Str::random(8));
        $order = $this->seedDispatchedOrder($service, $tracking, 'ORD-RACE-'.Str::upper(Str::random(5)));
        $import = $this->previewImport(
            $service,
            "Waybill Number,Order Number,Status\n{$tracking},1,DELIVERED\n",
            orderCount: 1
        );

        $layer = $this->app->make(CourierReceiptImportService::class);
        $admin = $this->makeAdmin();

        $layer->confirm($admin, $import);

        // Observable outcome of the lock loser after the winner commits.
        try {
            $layer->confirm($admin, $import->fresh());
            $this->fail('Expected second confirmation to be rejected.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('already been confirmed', $exception->errors()['import'][0]);
        }

        $this->assertSame(
            1,
            OrderStatusHistory::query()
                ->where('order_id', $order->id)
                ->where('to_status', OrderStatus::DELIVERED->value)
                ->count()
        );
    }

    public function test_hard_failure_rolls_back_all_order_transitions_and_import_confirmation(): void
    {
        $service = $this->seedCourierService('ROYAL', 'Royal Express');
        $trackingA = 'RA-RB-A-'.Str::upper(Str::random(6));
        $trackingB = 'RA-RB-B-'.Str::upper(Str::random(6));
        $orderA = $this->seedDispatchedOrder($service, $trackingA, 'ORD-RB-A-'.Str::upper(Str::random(4)));
        $orderB = $this->seedDispatchedOrder($service, $trackingB, 'ORD-RB-B-'.Str::upper(Str::random(4)));

        $csv = "Waybill Number,Order Number,Status\n"
            ."{$trackingA},1,DELIVERED\n"
            ."{$trackingB},2,DELIVERED\n";
        $import = $this->previewImport($service, $csv, orderCount: 2);

        $realStatusService = $this->app->make(OrderStatusService::class);
        $calls = 0;
        $mock = Mockery::mock(OrderStatusService::class);
        $mock->shouldReceive('transition')
            ->andReturnUsing(function (...$args) use (&$calls, $realStatusService) {
                $calls++;
                if ($calls >= 2) {
                    throw new RuntimeException('Forced confirmation failure');
                }

                return $realStatusService->transition(...$args);
            });

        $this->app->instance(OrderStatusService::class, $mock);
        $this->app->forgetInstance(CourierReceiptImportService::class);

        try {
            $this->app->make(CourierReceiptImportService::class)
                ->confirm($this->makeAdmin(), $import);
            $this->fail('Expected ValidationException after hard failure.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('rolled back', strtolower($exception->errors()['import'][0]));
        }

        $this->assertSame(OrderStatus::DISPATCHED, $orderA->fresh()->status);
        $this->assertSame(OrderStatus::DISPATCHED, $orderB->fresh()->status);
        $this->assertNull($orderA->fresh()->delivered_at);
        $this->assertNull($orderB->fresh()->delivered_at);
        $failed = $import->fresh();
        $this->assertSame(CourierReceiptImportStatus::PREVIEWED, $failed->status);
        $this->assertNull($failed->confirmed_at);
        $this->assertNull($failed->confirmed_by);
        $this->assertNull($failed->confirmation_summary);
        $this->assertNotNull($failed->failure_reason);
        $this->assertDatabaseMissing('order_status_histories', [
            'order_id' => $orderA->id,
            'to_status' => OrderStatus::DELIVERED->value,
        ]);
        $this->assertDatabaseMissing('order_status_histories', [
            'order_id' => $orderB->id,
            'to_status' => OrderStatus::DELIVERED->value,
        ]);
    }

    public function test_confirmation_does_not_change_financials_stock_or_payment_records(): void
    {
        $service = $this->seedCourierService('ROYAL', 'Royal Express');
        $tracking = 'RA-ISO-'.Str::upper(Str::random(8));
        $order = $this->seedDispatchedOrder($service, $tracking, 'ORD-ISO-'.Str::upper(Str::random(5)));
        $shipment = Shipment::query()->where('order_id', $order->id)->firstOrFail();

        $before = [
            'customer_payable_amount' => (string) $order->customer_payable_amount,
            'courier_fee_amount' => (string) $order->courier_fee_amount,
            'items_subtotal' => (string) $order->items_subtotal,
            'discount_amount' => (string) $order->discount_amount,
            'shipment_courier_fee' => (string) $shipment->courier_fee_snapshot,
            'stock_reservations' => StockReservation::query()->where('order_id', $order->id)->count(),
            'stock_consumptions' => StockConsumption::query()->where('order_id', $order->id)->count(),
            'payment_submissions' => DB::table('order_payment_submissions')->where('order_id', $order->id)->count(),
        ];

        $import = $this->previewImport(
            $service,
            "Waybill Number,Order Number,Status\n{$tracking},1,DELIVERED\n",
            orderCount: 1
        );

        $this->app->make(CourierReceiptImportService::class)
            ->confirm($this->makeAdmin(), $import);

        $order->refresh();
        $shipment->refresh();

        $this->assertSame(OrderStatus::DELIVERED, $order->status);
        $this->assertSame($before['customer_payable_amount'], (string) $order->customer_payable_amount);
        $this->assertSame($before['courier_fee_amount'], (string) $order->courier_fee_amount);
        $this->assertSame($before['items_subtotal'], (string) $order->items_subtotal);
        $this->assertSame($before['discount_amount'], (string) $order->discount_amount);
        $this->assertSame($before['shipment_courier_fee'], (string) $shipment->courier_fee_snapshot);
        $this->assertSame($before['stock_reservations'], StockReservation::query()->where('order_id', $order->id)->count());
        $this->assertSame($before['stock_consumptions'], StockConsumption::query()->where('order_id', $order->id)->count());
        $this->assertSame(
            $before['payment_submissions'],
            DB::table('order_payment_submissions')->where('order_id', $order->id)->count()
        );
    }

    private function previewImport(CourierService $service, string $csv, int $orderCount): CourierReceiptImport
    {
        // Unique entered COD avoids content-hash short-circuit / unique collisions.
        $cod = number_format(random_int(1, 9999) / 100, 2, '.', '');

        $payload = $this->app->make(CourierReceiptImportService::class)->uploadAndPreview(
            $this->makeAdmin(),
            $service,
            UploadedFile::fake()->createWithContent('confirm-'.Str::random(8).'.csv', $csv),
            $orderCount,
            $cod,
            '0.00',
            $cod,
        );

        return CourierReceiptImport::query()
            ->where('uuid', $payload['import']['id'])
            ->with('rows')
            ->firstOrFail();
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

    private function seedDispatchedOrder(CourierService $service, string $tracking, string $orderNumber): Order
    {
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
            'name' => 'Confirm Supplier '.Str::lower(Str::random(4)),
            'email' => 'confirm-supplier-co-'.Str::uuid().'@feeder.local',
            'phone' => '076'.random_int(100000, 999999),
            'registration_number' => 'CRS-'.Str::random(6),
            'status' => CompanyStatus::ACTIVE->value,
            'operation_market_id' => $market->id,
        ]);

        $resellerCompany = Company::query()->create([
            'uuid' => UuidService::generate(),
            'portal_id' => $resellerPortal->id,
            'name' => 'Confirm Reseller '.Str::lower(Str::random(4)),
            'email' => 'confirm-reseller-co-'.Str::uuid().'@feeder.local',
            'phone' => '077'.random_int(100000, 999999),
            'registration_number' => 'CRR-'.Str::random(6),
            'status' => CompanyStatus::ACTIVE->value,
        ]);

        $supplier = User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => $supplierCompany->id,
            'email' => 'confirm-supplier-'.Str::uuid().'@feeder.local',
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
            'email' => 'confirm-reseller-'.Str::uuid().'@feeder.local',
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
            'display_name' => 'Confirm Customer',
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
            'customer_name_snapshot' => 'Confirm Customer',
            'primary_phone_snapshot' => '070'.random_int(1000000, 9999999),
            'primary_phone_country_id' => $country->id,
            'items_subtotal' => 1000,
            'discount_amount' => 0,
            'courier_fee_amount' => 250,
            'customer_payable_amount' => 1250,
            'total_weight' => 0.5,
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
                'external_id' => 'confirm-city-'.$service->id.'-'.Str::random(4),
                'name' => 'Confirm City',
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
            'weight_snapshot' => 0.5,
            'courier_fee_snapshot' => 250,
            'currency_id' => $market->currency_id,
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
            'email' => 'admin-courier-confirm-'.Str::uuid().'@feeder.local',
            'phone' => '071'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);
    }
}
