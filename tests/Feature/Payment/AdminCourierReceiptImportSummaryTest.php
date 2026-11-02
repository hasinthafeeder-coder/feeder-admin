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
use Feeder\Core\Models\OrderStatusHistory;
use Feeder\Core\Models\Portal;
use Feeder\Core\Models\Shipment;
use Feeder\Core\Services\Courier\ReceiptImport\CourierReceiptImportService;
use Feeder\Core\Services\UuidService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

class AdminCourierReceiptImportSummaryTest extends TestCase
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

    public function test_summary_page_requires_authentication(): void
    {
        $import = $this->seedConfirmedImport();

        $this->get(route('payments.courier.imports.summary', $import))
            ->assertRedirect();
    }

    public function test_summary_page_requires_orders_view_permission(): void
    {
        $import = $this->seedConfirmedImport();
        $this->allowPermissions([]);

        $this->actingAs($this->makeAdmin())
            ->get(route('payments.courier.imports.summary', $import))
            ->assertForbidden();
    }

    public function test_summary_page_shows_confirmed_import_data_and_outcome_counts(): void
    {
        $service = $this->seedCourierService('ROYAL', 'Royal Express');
        $tracking = 'RA-SUM-'.Str::upper(Str::random(8));
        $order = $this->seedDispatchedOrder($service, $tracking, 'ORD-SUM-'.Str::upper(Str::random(5)));
        $import = $this->previewImport(
            $service,
            "Waybill Number,Order Number,Status\n{$tracking},1,DELIVERED\n",
            orderCount: 1
        );

        $admin = $this->makeAdmin();
        $this->app->make(CourierReceiptImportService::class)->confirm($admin, $import);
        $import = $import->fresh();

        $this->assertSame(CourierReceiptImportStatus::CONFIRMED, $import->status);
        $this->assertSame((int) $admin->id, (int) $import->confirmed_by);
        $this->assertSame(1, (int) ($import->confirmation_summary['delivered_count'] ?? 0));
        $this->assertSame(0, (int) ($import->confirmation_summary['skipped_count'] ?? 0));
        $this->assertSame(0, (int) ($import->confirmation_summary['ineligible_count'] ?? 0));

        $this->actingAs($admin)
            ->get(route('payments.courier.imports.summary', $import))
            ->assertOk()
            ->assertSee('Courier Import Summary')
            ->assertSee((string) $import->uuid)
            ->assertSee('Royal Express')
            ->assertSee($import->original_filename)
            ->assertSee('Preview / Matching Results')
            ->assertSee('Confirmation Outcomes')
            ->assertSee('id="courierImportSummaryDeliveredCount"', false)
            ->assertSee('id="courierImportSummarySkippedCount"', false)
            ->assertSee('id="courierImportSummaryIneligibleCount"', false)
            ->assertSee('Read-only confirmation summary')
            ->assertSee('Download Original Invoice')
            ->assertSee('id="courierImportSummaryDownloadOriginalBtn"', false)
            ->assertDontSee('id="courierPaymentConfirmBtn"', false)
            ->assertDontSee('id="courierPaymentExcelFile"', false)
            ->assertDontSee('id="courierPaymentPreviewBtn"', false);

        $this->assertSame(OrderStatus::DELIVERED, $order->fresh()->status);
    }

    public function test_summary_remittance_rows_are_paginated(): void
    {
        $admin = $this->makeAdmin();
        $import = $this->seedConfirmedImport();
        $firstWaybill = (string) $import->rows()->orderBy('row_number')->value('normalized_tracking_number');

        for ($i = 1; $i <= 26; $i++) {
            CourierReceiptImportRow::query()->create([
                'courier_receipt_import_id' => $import->id,
                'row_number' => 100 + $i,
                'raw_tracking_number' => sprintf('WB-PAGE-%02d', $i),
                'normalized_tracking_number' => sprintf('WB-PAGE-%02d', $i),
                'match_result' => CourierReceiptImportRowMatchResult::UNMATCHED,
                'message' => 'Pagination fixture',
            ]);
        }

        $this->actingAs($admin)
            ->get(route('payments.courier.imports.summary', $import))
            ->assertOk()
            ->assertSee('id="courierImportSummaryRowsTable"', false)
            ->assertSee('id="courierImportSummaryRowsPagination"', false)
            ->assertSee('Showing 1 to 25 of 27 results')
            ->assertSee($firstWaybill)
            ->assertDontSee('WB-PAGE-26');

        $this->actingAs($admin)
            ->get(route('payments.courier.imports.summary', ['import' => $import, 'page' => 2]))
            ->assertOk()
            ->assertSee('Showing 26 to 27 of 27 results')
            ->assertSee('WB-PAGE-26')
            ->assertDontSee($firstWaybill);
    }

    public function test_download_original_requires_authentication(): void
    {
        $import = $this->seedConfirmedImport();

        $this->get(route('payments.courier.imports.original', $import))
            ->assertRedirect();
    }

    public function test_download_original_requires_orders_view_permission(): void
    {
        $import = $this->seedConfirmedImport();
        $this->allowPermissions([]);

        $this->actingAs($this->makeAdmin())
            ->get(route('payments.courier.imports.original', $import))
            ->assertForbidden();
    }

    public function test_download_original_returns_stored_file_with_original_filename_and_content(): void
    {
        $service = $this->seedCourierService('ROYAL', 'Royal Express');
        $tracking = 'RA-DL-'.Str::upper(Str::random(8));
        $this->seedDispatchedOrder($service, $tracking, 'ORD-DL-'.Str::upper(Str::random(5)));

        $csvBody = "Waybill Number,Order Number,Status\n{$tracking},1,DELIVERED\n";
        $originalName = 'invoice-original-'.Str::lower(Str::random(6)).'.csv';
        $cod = number_format(random_int(1, 9999) / 100, 2, '.', '');

        $payload = $this->app->make(CourierReceiptImportService::class)->uploadAndPreview(
            $this->makeAdmin(),
            $service,
            UploadedFile::fake()->createWithContent($originalName, $csvBody),
            1,
            $cod,
            '0.00',
            $cod,
        );

        $import = CourierReceiptImport::query()
            ->where('uuid', $payload['import']['id'])
            ->firstOrFail();

        $this->assertSame($originalName, $import->original_filename);
        $this->assertNotEmpty($import->stored_path);
        $this->assertTrue(Storage::disk('local')->exists($import->stored_path));

        $response = $this->actingAs($this->makeAdmin())
            ->get(route('payments.courier.imports.original', $import));

        $response->assertOk();
        $response->assertDownload($originalName);
        $this->assertSame($csvBody, file_get_contents($response->getFile()->getPathname()));
    }

    public function test_download_original_returns_404_when_stored_file_is_missing(): void
    {
        $import = $this->seedConfirmedImport();
        $this->assertNotEmpty($import->stored_path);

        Storage::disk('local')->delete($import->stored_path);
        $this->assertFalse(Storage::disk('local')->exists($import->stored_path));

        $this->actingAs($this->makeAdmin())
            ->get(route('payments.courier.imports.original', $import))
            ->assertNotFound();
    }

    public function test_download_original_ignores_client_path_query_and_uses_import_stored_path_only(): void
    {
        $service = $this->seedCourierService('ROYAL', 'Royal Express');
        $tracking = 'RA-PATH-'.Str::upper(Str::random(8));
        $this->seedDispatchedOrder($service, $tracking, 'ORD-PATH-'.Str::upper(Str::random(5)));

        $csvBody = "Waybill Number,Order Number,Status\n{$tracking},1,DELIVERED\n";
        $originalName = 'safe-invoice-'.Str::lower(Str::random(6)).'.csv';
        $cod = number_format(random_int(1, 9999) / 100, 2, '.', '');

        $payload = $this->app->make(CourierReceiptImportService::class)->uploadAndPreview(
            $this->makeAdmin(),
            $service,
            UploadedFile::fake()->createWithContent($originalName, $csvBody),
            1,
            $cod,
            '0.00',
            $cod,
        );

        $import = CourierReceiptImport::query()
            ->where('uuid', $payload['import']['id'])
            ->firstOrFail();

        $response = $this->actingAs($this->makeAdmin())
            ->get(route('payments.courier.imports.original', $import).'?path=../../etc/passwd&filename=evil.csv');

        $response->assertOk();
        $response->assertDownload($originalName);
        $this->assertSame($csvBody, file_get_contents($response->getFile()->getPathname()));
    }

    public function test_successful_http_confirmation_returns_summary_redirect_url(): void
    {
        $service = $this->seedCourierService('ROYAL', 'Royal Express');
        $tracking = 'RA-RED-'.Str::upper(Str::random(8));
        $order = $this->seedDispatchedOrder($service, $tracking, 'ORD-RED-'.Str::upper(Str::random(5)));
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
            ->assertJsonPath('data.summary_url', $summaryUrl)
            ->assertJsonPath('redirect_url', $summaryUrl);

        $import = $import->fresh();
        $this->assertNotNull($import->confirmed_at);
        $this->assertNotNull($import->confirmed_by);
        $this->assertSame(1, (int) ($import->confirmation_summary['delivered_count'] ?? -1));
        $this->assertSame(OrderStatus::DELIVERED, $order->fresh()->status);

        $this->actingAs($this->makeAdmin())
            ->get($summaryUrl)
            ->assertOk()
            ->assertSee((string) $import->uuid);
    }

    public function test_failed_confirmation_does_not_redirect_or_persist_outcomes(): void
    {
        $service = $this->seedCourierService('ROYAL', 'Royal Express');
        $missing = 'RA-FAIL-'.Str::upper(Str::random(8));
        $import = $this->previewImport(
            $service,
            "Waybill Number,Order Number,Status\n{$missing},1,DELIVERED\n",
            orderCount: 1
        );

        $response = $this->actingAs($this->makeAdmin())
            ->postJson(route('payments.courier.imports.confirm', $import));

        $response->assertStatus(422);
        $response->assertJsonMissingPath('redirect_url');
        $this->assertArrayNotHasKey('redirect_url', $response->json() ?? []);

        $import = $import->fresh();
        $this->assertSame(CourierReceiptImportStatus::PREVIEWED, $import->status);
        $this->assertNull($import->confirmed_at);
        $this->assertNull($import->confirmed_by);
        $this->assertNull($import->confirmation_summary);
    }

    public function test_repeated_confirmation_is_rejected_and_does_not_reprocess(): void
    {
        $service = $this->seedCourierService('ROYAL', 'Royal Express');
        $tracking = 'RA-ONCE-'.Str::upper(Str::random(8));
        $order = $this->seedDispatchedOrder($service, $tracking, 'ORD-ONCE-'.Str::upper(Str::random(5)));
        $import = $this->previewImport(
            $service,
            "Waybill Number,Order Number,Status\n{$tracking},1,DELIVERED\n",
            orderCount: 1
        );

        $admin = $this->makeAdmin();
        $layer = $this->app->make(CourierReceiptImportService::class);
        $layer->confirm($admin, $import);

        $historyCount = OrderStatusHistory::query()
            ->where('order_id', $order->id)
            ->where('to_status', OrderStatus::DELIVERED->value)
            ->count();
        $summary = $import->fresh()->confirmation_summary;

        try {
            $layer->confirm($admin, $import->fresh());
            $this->fail('Expected ValidationException for second confirmation.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('already been confirmed', $exception->errors()['import'][0]);
        }

        $this->actingAs($admin)
            ->postJson(route('payments.courier.imports.confirm', $import->fresh()))
            ->assertStatus(422)
            ->assertJsonMissingPath('redirect_url');

        $this->assertSame(
            $historyCount,
            OrderStatusHistory::query()
                ->where('order_id', $order->id)
                ->where('to_status', OrderStatus::DELIVERED->value)
                ->count()
        );
        $this->assertSame($summary, $import->fresh()->confirmation_summary);
        $this->assertSame(OrderStatus::DELIVERED, $order->fresh()->status);
    }

    public function test_json_preview_endpoint_remains_available_for_confirmed_import(): void
    {
        $import = $this->seedConfirmedImport();

        $this->actingAs($this->makeAdmin())
            ->getJson(route('payments.courier.imports.show', $import))
            ->assertOk()
            ->assertJsonPath('data.import.id', $import->uuid)
            ->assertJsonPath('data.import.status', CourierReceiptImportStatus::CONFIRMED->value)
            ->assertJsonPath('data.import.confirmation_summary.delivered_count', 1);
    }

    private function seedConfirmedImport(): CourierReceiptImport
    {
        $service = $this->seedCourierService('ROYAL', 'Royal Express');
        $tracking = 'RA-SEED-'.Str::upper(Str::random(8));
        $this->seedDispatchedOrder($service, $tracking, 'ORD-SEED-'.Str::upper(Str::random(5)));
        $import = $this->previewImport(
            $service,
            "Waybill Number,Order Number,Status\n{$tracking},1,DELIVERED\n",
            orderCount: 1
        );

        $this->app->make(CourierReceiptImportService::class)
            ->confirm($this->makeAdmin(), $import);

        return $import->fresh();
    }

    private function previewImport(CourierService $service, string $csv, int $orderCount): CourierReceiptImport
    {
        $cod = number_format(random_int(1, 9999) / 100, 2, '.', '');

        $payload = $this->app->make(CourierReceiptImportService::class)->uploadAndPreview(
            $this->makeAdmin(),
            $service,
            UploadedFile::fake()->createWithContent('summary-'.Str::random(8).'.csv', $csv),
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
            'name' => 'Summary Supplier '.Str::lower(Str::random(4)),
            'email' => 'summary-supplier-co-'.Str::uuid().'@feeder.local',
            'phone' => '076'.random_int(100000, 999999),
            'registration_number' => 'SRS-'.Str::random(6),
            'status' => CompanyStatus::ACTIVE->value,
            'operation_market_id' => $market->id,
        ]);

        $resellerCompany = Company::query()->create([
            'uuid' => UuidService::generate(),
            'portal_id' => $resellerPortal->id,
            'name' => 'Summary Reseller '.Str::lower(Str::random(4)),
            'email' => 'summary-reseller-co-'.Str::uuid().'@feeder.local',
            'phone' => '077'.random_int(100000, 999999),
            'registration_number' => 'SRR-'.Str::random(6),
            'status' => CompanyStatus::ACTIVE->value,
        ]);

        $supplier = User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => $supplierCompany->id,
            'email' => 'summary-supplier-'.Str::uuid().'@feeder.local',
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
            'email' => 'summary-reseller-'.Str::uuid().'@feeder.local',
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
            'display_name' => 'Summary Customer',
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
            'customer_name_snapshot' => 'Summary Customer',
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
                'external_id' => 'summary-city-'.$service->id.'-'.Str::random(4),
                'name' => 'Summary City',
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
            'email' => 'admin-courier-summary-'.Str::uuid().'@feeder.local',
            'phone' => '071'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);
    }
}
