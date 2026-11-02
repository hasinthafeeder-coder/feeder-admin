<?php

namespace Tests\Feature\Settlement;

use App\Models\User;
use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\SupplierPayment;
use Feeder\Core\Models\SupplierSettlementBatch;
use Feeder\Core\Models\SupplierSettlementInvoice;
use Feeder\Core\Models\SupplierSettlementInvoiceLine;
use Feeder\Core\Services\Settlement\SupplierSettlementPayableEligibilityEvaluator;
use Feeder\Core\Services\UuidService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use Tests\Support\UsesIsolatedSqliteSettlementUiDatabase;
use Tests\TestCase;

/**
 * Manager-role authorization for Supplier Settlement pages and mutations.
 *
 * Permissions are mocked to mirror RolePermissionSeeder's Admin manager set:
 * settlements.suppliers.view (+ optional lock / bank_exports.prepare / payments.record),
 * without orders.view.
 */
class AdminSupplierSettlementManagerAccessTest extends TestCase
{
    use UsesIsolatedSqliteSettlementUiDatabase;

    /** @var list<string> */
    private array $allowedPermissions = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpIsolatedSqliteSettlementUiDatabase();
        config(['cache.default' => 'array']);
        Storage::fake('local');
        $this->stubPayableEligibility();
        $this->allowManagerSettlementPermissions();
    }

    public function test_manager_with_settlement_view_can_open_index_batch_list_and_batch_details(): void
    {
        $fixture = $this->seedOpenBatchFixture();

        $manager = $this->makeAdminUser();

        $this->actingAs($manager)
            ->get(route('settlements.suppliers'))
            ->assertOk()
            ->assertSee('Payment Batches')
            ->assertSee($fixture['batch']->batch_number);

        $this->actingAs($manager)
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertSee($fixture['batch']->batch_number);

        $this->actingAs($manager)
            ->get(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->assertOk()
            ->assertSee($fixture['batch']->batch_number)
            ->assertSee($fixture['invoice']->invoice_number);
    }

    public function test_manager_sees_lock_and_prepare_actions_only_when_mutation_permissions_and_eligibility_match(): void
    {
        $open = $this->seedOpenBatchFixture();
        $manager = $this->makeAdminUser();

        $this->allowManagerSettlementPermissions([
            'settlements.suppliers.lock',
            'settlements.suppliers.bank_exports.prepare',
        ]);

        $this->actingAs($manager)
            ->get(route('settlements.suppliers.batches.show', $open['batch']))
            ->assertOk()
            ->assertSee('id="supplierSettlementLockForm"', false)
            ->assertDontSee('id="supplierSettlementPrepareBankExportForm"', false);

        $this->allowManagerSettlementPermissions([]);
        $this->actingAs($manager)
            ->get(route('settlements.suppliers.batches.show', $open['batch']))
            ->assertOk()
            ->assertDontSee('id="supplierSettlementLockForm"', false);

        $locked = $this->seedLockedBatchFixture();
        $this->allowManagerSettlementPermissions([
            'settlements.suppliers.lock',
            'settlements.suppliers.bank_exports.prepare',
        ]);

        $this->actingAs($manager)
            ->get(route('settlements.suppliers.batches.show', $locked['batch']))
            ->assertOk()
            ->assertSee('id="supplierSettlementPrepareBankExportForm"', false)
            ->assertDontSee('id="supplierSettlementLockForm"', false);

        $this->allowManagerSettlementPermissions(['settlements.suppliers.lock']);
        $this->actingAs($manager)
            ->get(route('settlements.suppliers.batches.show', $locked['batch']))
            ->assertOk()
            ->assertDontSee('id="supplierSettlementPrepareBankExportForm"', false);
    }

    public function test_manager_with_read_access_but_without_lock_cannot_lock_via_direct_post(): void
    {
        $fixture = $this->seedOpenBatchFixture();
        $this->allowManagerSettlementPermissions([]);

        $this->actingAs($this->makeAdminUser())
            ->post(route('settlements.suppliers.batches.lock', $fixture['batch']), [
                'confirm_lock' => '1',
            ])
            ->assertForbidden();

        $this->assertSame(
            SupplierSettlementBatch::STATUS_OPEN,
            $fixture['batch']->fresh()->status
        );
    }

    public function test_manager_with_read_access_but_without_export_cannot_prepare_bank_export_via_direct_post(): void
    {
        $fixture = $this->seedLockedBatchFixture();
        $this->allowManagerSettlementPermissions(['settlements.suppliers.lock']);

        $this->actingAs($this->makeAdminUser())
            ->post(route('settlements.suppliers.batches.bank-exports.prepare', $fixture['batch']))
            ->assertForbidden();
    }

    public function test_role_lacking_settlement_view_is_denied_access(): void
    {
        $fixture = $this->seedOpenBatchFixture();
        $this->allowPermissions(['dashboard.view', 'orders.view']);

        $this->actingAs($this->makeAdminUser())
            ->get(route('settlements.suppliers.batches'))
            ->assertForbidden();

        $this->actingAs($this->makeAdminUser())
            ->get(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->assertForbidden();
    }

    public function test_super_admin_with_full_settlement_permissions_retains_access(): void
    {
        $fixture = $this->seedOpenBatchFixture();
        $this->allowPermissions([
            'dashboard.view',
            'orders.view',
            'settlements.suppliers.view',
            'settlements.suppliers.lock',
            'settlements.suppliers.bank_exports.prepare',
            'settlements.suppliers.payments.record',
        ]);

        $superAdmin = $this->makeAdminUser();

        $this->actingAs($superAdmin)
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertSee($fixture['batch']->batch_number);

        $this->actingAs($superAdmin)
            ->get(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->assertOk()
            ->assertSee('id="supplierSettlementLockForm"', false);

        $this->actingAs($superAdmin)
            ->from(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->post(route('settlements.suppliers.batches.lock', $fixture['batch']), [
                'confirm_lock' => '1',
            ])
            ->assertRedirect(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->assertSessionHas('success');

        $this->assertSame(
            SupplierSettlementBatch::STATUS_LOCKED,
            $fixture['batch']->fresh()->status
        );
    }

    public function test_manager_with_payment_record_permission_can_record_full_payment_via_post(): void
    {
        $fixture = $this->seedLockedBatchFixture();
        $this->allowManagerSettlementPermissions([
            'settlements.suppliers.lock',
            'settlements.suppliers.bank_exports.prepare',
            'settlements.suppliers.payments.record',
        ]);

        $manager = $this->makeAdminUser();
        $supplierShow = route('settlements.suppliers.batches.suppliers.show', [
            $fixture['batch'],
            $fixture['supplier'],
        ]);
        $paymentUrl = route('settlements.suppliers.batches.suppliers.invoices.payments.record', [
            $fixture['batch'],
            $fixture['supplier'],
            $fixture['invoice'],
        ]);

        $this->actingAs($manager)
            ->get($supplierShow)
            ->assertOk()
            ->assertSee('id="supplierSettlementRecordPaymentForm-'.$fixture['invoice']->uuid.'"', false);

        $this->actingAs($manager)
            ->from($supplierShow)
            ->post($paymentUrl, [
                'amount' => (string) $fixture['invoice']->payable_total,
                'currency_id' => $fixture['currencyId'],
                'idempotency_key' => Str::lower((string) Str::ulid()),
                'bank_transfer_confirmed' => '1',
                'bank_reference' => 'BNK-MGR-1',
            ])
            ->assertRedirect($supplierShow)
            ->assertSessionHas('success');

        $this->assertSame(
            SupplierSettlementInvoice::PAYMENT_STATUS_PAID,
            $fixture['invoice']->fresh()->payment_status
        );
        $this->assertSame(1, SupplierPayment::query()->count());
    }

    public function test_manager_with_read_access_but_without_payment_record_cannot_record_via_direct_post(): void
    {
        $fixture = $this->seedLockedBatchFixture();
        $this->allowManagerSettlementPermissions([
            'settlements.suppliers.lock',
            'settlements.suppliers.bank_exports.prepare',
        ]);

        $this->actingAs($this->makeAdminUser())
            ->post(route('settlements.suppliers.batches.suppliers.invoices.payments.record', [
                $fixture['batch'],
                $fixture['supplier'],
                $fixture['invoice'],
            ]), [
                'amount' => (string) $fixture['invoice']->payable_total,
                'currency_id' => $fixture['currencyId'],
                'idempotency_key' => Str::lower((string) Str::ulid()),
                'bank_transfer_confirmed' => '1',
            ])
            ->assertForbidden();

        $this->assertSame(0, SupplierPayment::query()->count());
        $this->assertSame(
            SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            $fixture['invoice']->fresh()->payment_status
        );
    }

    public function test_manager_supplier_settlement_permissions_do_not_grant_reseller_settlement_or_orders_view_gated_features(): void
    {
        $this->allowManagerSettlementPermissions([
            'settlements.suppliers.lock',
            'settlements.suppliers.bank_exports.prepare',
        ]);

        $this->assertFalse(
            in_array('orders.view', $this->allowedPermissions, true),
            'Manager settlement access must not imply orders.view'
        );
        $this->assertFalse(
            in_array('settlements.resellers.view', $this->allowedPermissions, true),
            'Supplier settlement permissions must not imply reseller settlement access'
        );

        $this->actingAs($this->makeAdminUser())
            ->get(route('settlements.resellers'))
            ->assertForbidden();

        $this->actingAs($this->makeAdminUser())
            ->get(route('payments.courier.update'))
            ->assertForbidden();
    }

    /**
     * @param  list<string>  $extraPermissions
     */
    private function allowManagerSettlementPermissions(array $extraPermissions = [
        'settlements.suppliers.lock',
        'settlements.suppliers.bank_exports.prepare',
    ]): void
    {
        $this->allowPermissions(array_values(array_unique(array_merge(
            ['settlements.suppliers.view', 'dashboard.view'],
            $extraPermissions
        ))));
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

    private function stubPayableEligibility(): void
    {
        $eligibility = Mockery::mock(SupplierSettlementPayableEligibilityEvaluator::class);
        $eligibility->shouldReceive('assertLineStillPayable')->andReturnNull();
        $eligibility->shouldReceive('hasInvoiceLine')->andReturn(false);
        $eligibility->shouldReceive('collectPayableCandidates')->andReturn([
            'candidates' => [],
            'exceptions' => [],
        ]);

        $this->app->instance(SupplierSettlementPayableEligibilityEvaluator::class, $eligibility);
    }

    private function makeAdminUser(): User
    {
        return User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => null,
            'email' => 'admin-manager-settlement-'.Str::uuid().'@feeder.local',
            'phone' => '071'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);
    }

    /**
     * @return array{
     *     admin: User,
     *     supplier: Company,
     *     batch: SupplierSettlementBatch,
     *     invoice: SupplierSettlementInvoice,
     *     currencyId: int,
     *     marketId: int
     * }
     */
    private function seedOpenBatchFixture(): array
    {
        $admin = $this->makeAdminUser();
        $suffix = strtoupper(substr(str_replace('-', '', (string) Str::uuid()), 0, 6));
        $currencyId = (int) DB::table('currencies')->insertGetId(['code' => 'LKR']);
        $marketId = (int) DB::table('markets')->insertGetId([
            'code' => 'LK',
            'currency_id' => $currencyId,
        ]);

        $supplier = Company::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Manager Access Supplies '.$suffix,
        ]);

        $batch = SupplierSettlementBatch::query()->create([
            'uuid' => UuidService::generate(),
            'batch_number' => 'SSB-LK-'.$suffix.'-01',
            'market_id' => $marketId,
            'market_code_snapshot' => 'LK',
            'timezone_snapshot' => 'Asia/Colombo',
            'settlement_date' => '2026-10-13',
            'kind' => SupplierSettlementBatch::KIND_DAILY,
            'sequence' => 1,
            'status' => SupplierSettlementBatch::STATUS_OPEN,
            'generation_source' => SupplierSettlementBatch::GENERATION_SOURCE_MANUAL,
            'generated_by' => $admin->id,
            'generated_at' => now(),
        ]);

        $invoice = SupplierSettlementInvoice::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_number' => 'SSI-LK-'.$suffix.'-0001',
            'batch_id' => $batch->id,
            'supplier_company_id' => $supplier->id,
            'supplier_company_name_snapshot' => $supplier->name,
            'currency_id' => $currencyId,
            'currency_code_snapshot' => 'LKR',
            'payable_total' => '5000.00',
            'payment_status' => SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            'instruction_status' => SupplierSettlementInvoice::INSTRUCTION_STATUS_ACTIVE,
            'issued_at' => now(),
        ]);

        SupplierSettlementInvoiceLine::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_id' => $invoice->id,
            'settlement_date' => '2026-10-13',
            'order_id' => 1001,
            'order_item_id' => 2001,
            'order_number_snapshot' => 'ORD-100100',
            'order_status_snapshot' => 'DELIVERED',
            'supplier_user_id' => $admin->id,
            'shipment_id' => 1,
            'tracking_number_snapshot' => 'TRK-1',
            'courier_service_id' => 1,
            'courier_receipt_import_id' => 1,
            'courier_receipt_import_row_id' => 1,
            'product_id' => 1,
            'product_variant_id' => 1,
            'product_name_snapshot' => 'Widget',
            'variant_name_snapshot' => 'Std',
            'quantity' => 1,
            'unit_cost' => '5000.00',
            'line_payable' => '5000.00',
            'currency_id' => $currencyId,
            'currency_code_snapshot' => 'LKR',
            'line_payment_status' => SupplierSettlementInvoiceLine::LINE_PAYMENT_STATUS_UNPAID,
        ]);

        return compact('admin', 'supplier', 'batch', 'invoice', 'currencyId', 'marketId');
    }

    /**
     * @return array{
     *     admin: User,
     *     supplier: Company,
     *     batch: SupplierSettlementBatch,
     *     invoice: SupplierSettlementInvoice,
     *     currencyId: int,
     *     marketId: int
     * }
     */
    private function seedLockedBatchFixture(): array
    {
        $fixture = $this->seedOpenBatchFixture();
        $fixture['batch']->forceFill([
            'status' => SupplierSettlementBatch::STATUS_LOCKED,
            'locked_by' => $fixture['admin']->id,
            'locked_at' => now(),
        ])->save();

        return $fixture;
    }
}
