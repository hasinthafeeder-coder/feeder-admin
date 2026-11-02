<?php

namespace Tests\Feature\Payment;

use App\Models\User;
use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Enums\CourierReceiptImportStatus;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Courier;
use Feeder\Core\Models\CourierReceiptImport;
use Feeder\Core\Models\CourierService;
use Feeder\Core\Services\UuidService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Mockery;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

class AdminCourierReceiptImportHistoryTest extends TestCase
{
    use UsesMysqlTestDatabase;

    /** @var list<string> */
    private array $allowedPermissions = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpMysqlTestDatabase();
        config(['cache.default' => 'array']);
        $this->allowPermissions(['orders.view']);
    }

    protected function tearDown(): void
    {
        $this->tearDownMysqlTestDatabase();

        parent::tearDown();
    }

    public function test_courier_payment_update_page_shows_import_history_section(): void
    {
        CourierReceiptImport::query()->delete();

        $this->actingAs($this->makeAdmin())
            ->get(route('payments.courier.update'))
            ->assertOk()
            ->assertSee('Courier Invoice Import History')
            ->assertSee('id="courier-import-history"', false)
            ->assertSee('id="courierImportHistoryPanel"', false)
            ->assertSee('id="courierImportHistoryEmpty"', false)
            ->assertSee('No confirmed courier invoices yet.');
    }

    public function test_history_lists_newest_imports_first_with_status_and_summary_links(): void
    {
        $admin = $this->makeAdmin();
        $service = $this->seedCourierService('ROYAL', 'Royal Express');

        $older = $this->seedImportRecord($service, $admin, [
            'uuid' => (string) Str::uuid(),
            'original_filename' => 'older-invoice.csv',
            'status' => CourierReceiptImportStatus::CONFIRMED,
            'file_row_count' => 3,
            'matched_count' => 2,
            'unmatched_count' => 1,
            'duplicate_count' => 0,
            'confirmed_at' => now()->subHour(),
            'confirmed_by' => $admin->id,
            'created_at' => now()->subHour(),
            'updated_at' => now()->subHour(),
        ]);

        $confirmed = $this->seedImportRecord($service, $admin, [
            'uuid' => (string) Str::uuid(),
            'original_filename' => 'confirmed-invoice.csv',
            'status' => CourierReceiptImportStatus::CONFIRMED,
            'file_row_count' => 5,
            'matched_count' => 4,
            'unmatched_count' => 0,
            'duplicate_count' => 1,
            'confirmed_at' => now()->subMinutes(10),
            'confirmed_by' => $admin->id,
            'confirmation_summary' => [
                'delivered_count' => 3,
                'skipped_count' => 1,
                'ineligible_count' => 1,
            ],
            'created_at' => now()->subMinutes(20),
            'updated_at' => now()->subMinutes(10),
        ]);

        $previewed = $this->seedImportRecord($service, $admin, [
            'uuid' => (string) Str::uuid(),
            'original_filename' => 'previewed-invoice.csv',
            'status' => CourierReceiptImportStatus::PREVIEWED,
            'created_at' => now()->subMinutes(4),
            'updated_at' => now()->subMinutes(4),
        ]);

        $failed = $this->seedImportRecord($service, $admin, [
            'uuid' => (string) Str::uuid(),
            'original_filename' => 'failed-invoice<script>.csv',
            'status' => CourierReceiptImportStatus::FAILED,
            'file_row_count' => 1,
            'matched_count' => 0,
            'unmatched_count' => 1,
            'duplicate_count' => 0,
            'failure_reason' => 'Parser error',
            'stored_path' => 'private/courier-receipts/secret-path.csv',
            'created_at' => now()->subMinutes(5),
            'updated_at' => now()->subMinutes(5),
        ]);

        $content = $this->actingAs($admin)
            ->get(route('payments.courier.update'))
            ->assertOk()
            ->assertSee('Courier Invoice Import History')
            ->assertSee('Confirmed courier invoice files only.')
            ->assertSee('id="courierImportHistoryTable"', false)
            ->assertSee('confirmed-invoice.csv')
            ->assertSee('older-invoice.csv')
            ->assertDontSee('previewed-invoice.csv')
            ->assertDontSee('failed-invoice&lt;script&gt;.csv', false)
            ->assertDontSee('failed-invoice<script>.csv', false)
            ->assertDontSee('private/courier-receipts/secret-path.csv')
            ->assertSee('CONFIRMED')
            ->assertSee('View Summary')
            ->assertSee(route('payments.courier.imports.summary', $confirmed), false)
            ->assertSee(route('payments.courier.imports.summary', $older), false)
            ->assertDontSee(route('payments.courier.imports.summary', $previewed), false)
            ->assertDontSee(route('payments.courier.imports.summary', $failed), false)
            ->assertSee('3 / 1 / 1')
            ->assertSee('Not available')
            ->getContent();

        $this->assertStringNotContainsString((string) $failed->uuid, $content);
        $this->assertStringNotContainsString((string) $previewed->uuid, $content);
        $confirmedPos = strpos($content, (string) $confirmed->uuid);
        $olderPos = strpos($content, (string) $older->uuid);

        $this->assertNotFalse($confirmedPos);
        $this->assertNotFalse($olderPos);
        $this->assertLessThan($olderPos, $confirmedPos);

        $shortConfirmed = substr((string) $confirmed->uuid, 0, 8);
        $this->assertStringContainsString($shortConfirmed, $content);
        $this->assertStringContainsString('title="'.$confirmed->uuid.'"', $content);
    }

    public function test_history_is_paginated_newest_first(): void
    {
        CourierReceiptImport::query()->delete();

        $admin = $this->makeAdmin();
        $service = $this->seedCourierService('ROYAL', 'Royal Express');

        $imports = [];
        for ($i = 1; $i <= 16; $i++) {
            $imports[$i] = $this->seedImportRecord($service, $admin, [
                'uuid' => (string) Str::uuid(),
                'original_filename' => sprintf('history-page-%02d.csv', $i),
                'status' => CourierReceiptImportStatus::CONFIRMED,
                'confirmed_at' => now()->subMinutes(20 - $i),
                'confirmed_by' => $admin->id,
                'created_at' => now()->subMinutes(20 - $i),
                'updated_at' => now()->subMinutes(20 - $i),
            ]);
        }

        $pageOne = $this->actingAs($admin)
            ->get(route('payments.courier.update'))
            ->assertOk()
            ->assertSee('history-page-16.csv')
            ->assertSee('history-page-02.csv')
            ->assertDontSee('history-page-01.csv')
            ->assertSee('id="courierImportHistoryPagination"', false);

        $pageOneContent = $pageOne->getContent();
        $this->assertStringContainsString((string) $imports[16]->uuid, $pageOneContent);
        $this->assertStringNotContainsString((string) $imports[1]->uuid, $pageOneContent);

        $this->actingAs($admin)
            ->get(route('payments.courier.update', ['page' => 2]))
            ->assertOk()
            ->assertSee('history-page-01.csv')
            ->assertDontSee('history-page-16.csv')
            ->assertSee((string) $imports[1]->uuid);
    }

    public function test_confirmed_import_with_null_confirmation_summary_renders_not_available(): void
    {
        $admin = $this->makeAdmin();
        $service = $this->seedCourierService('ROYAL', 'Royal Express');

        $import = $this->seedImportRecord($service, $admin, [
            'uuid' => (string) Str::uuid(),
            'original_filename' => 'legacy-confirmed.csv',
            'status' => CourierReceiptImportStatus::CONFIRMED,
            'confirmed_at' => now()->subDay(),
            'confirmed_by' => $admin->id,
            'confirmation_summary' => null,
            'file_row_count' => 2,
            'matched_count' => 2,
        ]);

        $this->actingAs($admin)
            ->get(route('payments.courier.update'))
            ->assertOk()
            ->assertSee('legacy-confirmed.csv')
            ->assertSee('CONFIRMED')
            ->assertSee('Not available')
            ->assertDontSee('Delivered / Skipped / Ineligible')
            ->assertSee(route('payments.courier.imports.summary', $import), false);
    }

    public function test_history_requires_orders_view_permission(): void
    {
        $this->seedImportRecord(
            $this->seedCourierService('ROYAL', 'Royal Express'),
            $this->makeAdmin(),
            [
                'uuid' => (string) Str::uuid(),
                'original_filename' => 'denied-history.csv',
                'status' => CourierReceiptImportStatus::PREVIEWED,
            ]
        );

        $this->allowPermissions([]);

        $this->actingAs($this->makeAdmin())
            ->get(route('payments.courier.update'))
            ->assertForbidden();
    }

    public function test_history_requires_authentication(): void
    {
        $this->get(route('payments.courier.update'))
            ->assertRedirect();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function seedImportRecord(CourierService $service, User $uploader, array $overrides = []): CourierReceiptImport
    {
        $defaults = [
            'uuid' => (string) Str::uuid(),
            'courier_service_id' => $service->id,
            'uploaded_by' => $uploader->id,
            'original_filename' => 'invoice.csv',
            'file_type' => 'csv',
            'stored_path' => null,
            'content_hash' => hash('sha256', Str::random(32)),
            'format_id' => 'ROYAL_EXPRESS_INVOICE_V1',
            'entered_order_count' => 1,
            'entered_total_collected_cod' => '0.00',
            'entered_delivery_charge' => '0.00',
            'entered_net_income' => '0.00',
            'file_row_count' => 1,
            'matched_count' => 0,
            'unmatched_count' => 0,
            'ambiguous_count' => 0,
            'duplicate_count' => 0,
            'previously_processed_count' => 0,
            'service_mismatch_count' => 0,
            'invalid_count' => 0,
            'file_has_cod_amounts' => false,
            'file_has_delivery_charges' => false,
            'order_count_matches' => true,
            'net_income_consistent' => true,
            'totals_reconcile' => true,
            'status' => CourierReceiptImportStatus::PREVIEWED,
            'failure_reason' => null,
            'confirmed_at' => null,
            'confirmed_by' => null,
            'confirmation_summary' => null,
        ];

        return CourierReceiptImport::query()->create(array_merge($defaults, $overrides));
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
            'email' => 'admin-courier-history-'.Str::uuid().'@feeder.local',
            'phone' => '071'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);
    }
}
