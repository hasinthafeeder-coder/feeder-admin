<?php

namespace Tests\Feature\Settlement;

use App\Models\User;
use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\SupplierPayment;
use Feeder\Core\Models\SupplierSettlementAccountDesignation;
use Feeder\Core\Models\SupplierSettlementBankExport;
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

class AdminSupplierSettlementLockExportTest extends TestCase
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
        $this->allowPermissions([
            'settlements.suppliers.view',
            'dashboard.view',
            'settlements.suppliers.lock',
            'settlements.suppliers.bank_exports.prepare',
        ]);
        $this->stubPayableEligibility();
    }

    public function test_authorized_admin_can_lock_valid_open_batch(): void
    {
        $fixture = $this->seedOpenBatchFixture();
        $admin = $this->makeAdmin();

        $this->actingAs($admin)
            ->from(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->post(route('settlements.suppliers.batches.lock', $fixture['batch']), [
                'confirm_lock' => '1',
            ])
            ->assertRedirect(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->assertSessionHas('success');

        $batch = $fixture['batch']->fresh();
        $this->assertSame(SupplierSettlementBatch::STATUS_LOCKED, $batch->status);
        $this->assertSame($admin->id, (int) $batch->locked_by);
        $this->assertNotNull($batch->locked_at);

        $this->assertSame(
            SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            $fixture['invoice']->fresh()->payment_status
        );
        $this->assertSame(0, SupplierPayment::query()->count());
    }

    public function test_lock_rejects_empty_batch(): void
    {
        $fixture = $this->seedOpenBatchFixture(withInvoice: false);

        $this->actingAs($this->makeAdmin())
            ->from(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->post(route('settlements.suppliers.batches.lock', $fixture['batch']), [
                'confirm_lock' => '1',
            ])
            ->assertRedirect(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->assertSessionHas('error');

        $this->assertSame(
            SupplierSettlementBatch::STATUS_OPEN,
            $fixture['batch']->fresh()->status
        );
    }

    public function test_lock_requires_confirmation(): void
    {
        $fixture = $this->seedOpenBatchFixture();

        $this->actingAs($this->makeAdmin())
            ->from(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->post(route('settlements.suppliers.batches.lock', $fixture['batch']), [])
            ->assertRedirect(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->assertSessionHasErrors('confirm_lock');

        $this->assertSame(
            SupplierSettlementBatch::STATUS_OPEN,
            $fixture['batch']->fresh()->status
        );
    }

    public function test_unauthorized_lock_attempt_is_forbidden(): void
    {
        $fixture = $this->seedOpenBatchFixture();
        $this->allowPermissions(['settlements.suppliers.view', 'dashboard.view']);

        $this->actingAs($this->makeAdmin())
            ->post(route('settlements.suppliers.batches.lock', $fixture['batch']), [
                'confirm_lock' => '1',
            ])
            ->assertForbidden();

        $this->assertSame(
            SupplierSettlementBatch::STATUS_OPEN,
            $fixture['batch']->fresh()->status
        );
    }

    public function test_duplicate_lock_attempts_are_idempotent(): void
    {
        $fixture = $this->seedOpenBatchFixture();
        $admin = $this->makeAdmin();
        $url = route('settlements.suppliers.batches.lock', $fixture['batch']);

        $this->actingAs($admin)
            ->post($url, ['confirm_lock' => '1'])
            ->assertRedirect(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->assertSessionHas('success');

        $firstLockedAt = (string) $fixture['batch']->fresh()->locked_at;

        $this->actingAs($admin)
            ->post($url, ['confirm_lock' => '1'])
            ->assertRedirect(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->assertSessionHas('success');

        $batch = $fixture['batch']->fresh();
        $this->assertSame(SupplierSettlementBatch::STATUS_LOCKED, $batch->status);
        $this->assertSame($firstLockedAt, (string) $batch->locked_at);
        $this->assertSame(1, SupplierSettlementInvoice::query()->where('batch_id', $batch->id)->count());
        $this->assertSame(
            SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            $fixture['invoice']->fresh()->payment_status
        );
    }

    public function test_lock_rejects_voided_batch(): void
    {
        $fixture = $this->seedOpenBatchFixture();
        $fixture['batch']->forceFill([
            'voided_at' => now(),
            'voided_by' => $fixture['admin']->id,
            'void_reason' => 'test void',
        ])->save();

        $this->actingAs($this->makeAdmin())
            ->from(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->post(route('settlements.suppliers.batches.lock', $fixture['batch']), [
                'confirm_lock' => '1',
            ])
            ->assertRedirect(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->assertSessionHas('error');

        $this->assertSame(
            SupplierSettlementBatch::STATUS_OPEN,
            $fixture['batch']->fresh()->status
        );
    }

    public function test_batch_detail_shows_lock_action_only_when_open_and_permitted(): void
    {
        $open = $this->seedOpenBatchFixture();

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches.show', $open['batch']))
            ->assertOk()
            ->assertSee('id="supplierSettlementLockForm"', false)
            ->assertSee('Locking is a financial control')
            ->assertSee('I confirm this payment batch has been reviewed')
            ->assertDontSee('id="supplierSettlementPrepareBankExportForm"', false);

        $this->allowPermissions(['settlements.suppliers.view', 'dashboard.view']);
        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches.show', $open['batch']))
            ->assertOk()
            ->assertDontSee('id="supplierSettlementLockForm"', false);
    }

    public function test_authorized_admin_can_prepare_bank_export_for_locked_batch(): void
    {
        $fixture = $this->seedLockedExportFixture();

        $this->actingAs($this->makeAdmin())
            ->from(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->post(route('settlements.suppliers.batches.bank-exports.prepare', $fixture['batch']))
            ->assertRedirect(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->assertSessionHas('success');

        $export = SupplierSettlementBankExport::query()
            ->where('batch_id', $fixture['batch']->id)
            ->where('status', SupplierSettlementBankExport::STATUS_READY)
            ->whereNull('superseded_at')
            ->first();

        $this->assertNotNull($export);
        $this->assertSame(1, (int) $export->ready_version);
        $this->assertNotNull($export->file_uuid);
        Storage::disk('local')->assertExists(
            'supplier-settlement-bank-exports/'.$fixture['batch']->id.'/'.$export->file_uuid.'.xlsx'
        );

        $this->assertSame(
            SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            $fixture['invoice']->fresh()->payment_status
        );
        $this->assertSame(0, SupplierPayment::query()->count());
        $this->assertSame(
            SupplierSettlementBatch::STATUS_LOCKED,
            $fixture['batch']->fresh()->status
        );
    }

    public function test_prepare_bank_export_rejects_open_batch(): void
    {
        $fixture = $this->seedOpenBatchFixture();
        $this->seedAccountDesignations($fixture);

        $this->actingAs($this->makeAdmin())
            ->from(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->post(route('settlements.suppliers.batches.bank-exports.prepare', $fixture['batch']))
            ->assertRedirect(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->assertSessionHas('error');

        $this->assertSame(0, SupplierSettlementBankExport::query()->count());
    }

    public function test_prepare_bank_export_rejects_voided_batch(): void
    {
        $fixture = $this->seedLockedExportFixture();
        $fixture['batch']->forceFill([
            'voided_at' => now(),
            'voided_by' => $fixture['admin']->id,
            'void_reason' => 'voided for test',
        ])->save();

        $this->actingAs($this->makeAdmin())
            ->from(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->post(route('settlements.suppliers.batches.bank-exports.prepare', $fixture['batch']))
            ->assertRedirect(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->assertSessionHas('error');

        $this->assertSame(0, SupplierSettlementBankExport::query()->count());
    }

    public function test_unauthorized_prepare_bank_export_is_forbidden(): void
    {
        $fixture = $this->seedLockedExportFixture();
        $this->allowPermissions(['settlements.suppliers.view', 'dashboard.view']);

        $this->actingAs($this->makeAdmin())
            ->post(route('settlements.suppliers.batches.bank-exports.prepare', $fixture['batch']))
            ->assertForbidden();

        $this->assertSame(0, SupplierSettlementBankExport::query()->count());
    }

    public function test_prepare_bank_export_succeeds_without_platform_origin_designation(): void
    {
        $fixture = $this->seedLockedExportFixture(withDesignations: false);
        $this->seedBeneficiaryDesignationOnly($fixture);

        $this->actingAs($this->makeAdmin())
            ->from(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->post(route('settlements.suppliers.batches.bank-exports.prepare', $fixture['batch']))
            ->assertRedirect(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->assertSessionHas('success');

        $export = SupplierSettlementBankExport::query()->first();
        $this->assertNotNull($export);
        $this->assertSame(SupplierSettlementBankExport::STATUS_READY, $export->status);
        $this->assertSame(1, $export->exportLines()->count());
        $this->assertNull($export->exportLines()->first()->origin_company_bank_account_id);
        $this->assertSame(
            SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            $fixture['invoice']->fresh()->payment_status
        );
    }

    public function test_prepare_bank_export_is_idempotent_for_active_ready_export(): void
    {
        $fixture = $this->seedLockedExportFixture();
        $url = route('settlements.suppliers.batches.bank-exports.prepare', $fixture['batch']);
        $admin = $this->makeAdmin();

        $this->actingAs($admin)->post($url)->assertSessionHas('success');
        $first = SupplierSettlementBankExport::query()
            ->where('status', SupplierSettlementBankExport::STATUS_READY)
            ->whereNull('superseded_at')
            ->firstOrFail();

        $this->actingAs($admin)->post($url)->assertSessionHas('success');

        $this->assertSame(1, SupplierSettlementBankExport::query()->count());
        $second = SupplierSettlementBankExport::query()->firstOrFail();
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, (int) $second->ready_version);
        $this->assertSame(
            SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            $fixture['invoice']->fresh()->payment_status
        );
    }

    public function test_prepare_after_supersede_allocates_next_ready_version(): void
    {
        $fixture = $this->seedLockedExportFixture();
        $admin = $this->makeAdmin();
        $url = route('settlements.suppliers.batches.bank-exports.prepare', $fixture['batch']);

        $this->actingAs($admin)->post($url)->assertSessionHas('success');
        $first = SupplierSettlementBankExport::query()->firstOrFail();

        $first->forceFill([
            'status' => SupplierSettlementBankExport::STATUS_SUPERSEDED,
            'superseded_at' => now(),
            'superseded_by_user_id' => $admin->id,
            'supersede_reason' => 'corrected beneficiary',
            'previous_file_disposition' => SupplierSettlementBankExport::DISPOSITION_NOT_SUBMITTED,
        ])->save();

        $this->actingAs($admin)->post($url)->assertSessionHas('success');

        $ready = SupplierSettlementBankExport::query()
            ->where('status', SupplierSettlementBankExport::STATUS_READY)
            ->whereNull('superseded_at')
            ->firstOrFail();

        $this->assertSame(2, (int) $ready->ready_version);
        $this->assertNotSame($first->id, $ready->id);
        $this->assertSame(2, SupplierSettlementBankExport::query()->count());
        $this->assertSame(
            SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            $fixture['invoice']->fresh()->payment_status
        );
    }

    public function test_download_after_prepare_does_not_mutate_payment_status(): void
    {
        $fixture = $this->seedLockedExportFixture();
        $admin = $this->makeAdmin();

        $this->actingAs($admin)
            ->post(route('settlements.suppliers.batches.bank-exports.prepare', $fixture['batch']))
            ->assertSessionHas('success');

        $export = SupplierSettlementBankExport::query()->firstOrFail();

        $this->actingAs($admin)
            ->get(route('settlements.suppliers.batches.exports.download', [
                $fixture['batch'],
                $export,
            ]))
            ->assertOk();

        $this->assertSame(
            SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            $fixture['invoice']->fresh()->payment_status
        );
        $this->assertSame(0, SupplierPayment::query()->count());
        $this->assertSame(
            SupplierSettlementBatch::STATUS_LOCKED,
            $fixture['batch']->fresh()->status
        );
    }

    public function test_lock_and_export_do_not_affect_other_market_batches(): void
    {
        $lk = $this->seedOpenBatchFixture();
        $my = $this->seedOpenBatchFixture(
            marketCode: 'MY',
            currencyCode: 'MYR',
            batchNumber: 'SSB-MY-20261012-01',
            invoiceNumber: 'SSI-MY-20261012-0001',
        );
        $this->seedAccountDesignations($lk);
        $this->seedAccountDesignations($my);

        $admin = $this->makeAdmin();

        $this->actingAs($admin)
            ->post(route('settlements.suppliers.batches.lock', $lk['batch']), [
                'confirm_lock' => '1',
            ])
            ->assertSessionHas('success');

        $this->assertSame(SupplierSettlementBatch::STATUS_LOCKED, $lk['batch']->fresh()->status);
        $this->assertSame(SupplierSettlementBatch::STATUS_OPEN, $my['batch']->fresh()->status);

        $this->actingAs($admin)
            ->post(route('settlements.suppliers.batches.bank-exports.prepare', $lk['batch']))
            ->assertSessionHas('success');

        $this->assertSame(1, SupplierSettlementBankExport::query()->where('batch_id', $lk['batch']->id)->count());
        $this->assertSame(0, SupplierSettlementBankExport::query()->where('batch_id', $my['batch']->id)->count());
        $this->assertSame(SupplierSettlementBatch::STATUS_OPEN, $my['batch']->fresh()->status);
        $this->assertSame(
            SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            $my['invoice']->fresh()->payment_status
        );
    }

    public function test_batch_detail_shows_prepare_action_for_locked_batch_with_permission(): void
    {
        $fixture = $this->seedLockedExportFixture();

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->assertOk()
            ->assertSee('id="supplierSettlementPrepareBankExportForm"', false)
            ->assertSee('Prepare bank export')
            ->assertDontSee('id="supplierSettlementLockForm"', false);
    }

    public function test_existing_pdf_print_and_invoice_actions_remain_available_after_lock(): void
    {
        $fixture = $this->seedOpenBatchFixture();
        $admin = $this->makeAdmin();

        $this->actingAs($admin)
            ->post(route('settlements.suppliers.batches.lock', $fixture['batch']), [
                'confirm_lock' => '1',
            ])
            ->assertSessionHas('success');

        $printUrl = route('settlements.suppliers.batches.suppliers.invoices.print', [
            $fixture['batch'],
            $fixture['supplier'],
            $fixture['invoice'],
        ]);
        $pdfUrl = route('settlements.suppliers.batches.suppliers.invoices.pdf', [
            $fixture['batch'],
            $fixture['supplier'],
            $fixture['invoice'],
        ]);

        $this->actingAs($admin)
            ->get(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->assertOk()
            ->assertSee($printUrl, false)
            ->assertSee($pdfUrl, false)
            ->assertSee('Print Invoice')
            ->assertSee('Download PDF');

        $this->actingAs($admin)->get($printUrl)->assertOk()->assertSee($fixture['invoice']->invoice_number);
        $this->actingAs($admin)->get($pdfUrl)->assertOk();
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

    private function makeAdmin(): User
    {
        return User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => null,
            'email' => 'admin-supplier-settlement-lock-'.Str::uuid().'@feeder.local',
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
     *     platform: Company,
     *     batch: SupplierSettlementBatch,
     *     invoice: ?SupplierSettlementInvoice,
     *     currencyId: int,
     *     marketId: int
     * }
     */
    private function seedOpenBatchFixture(
        bool $withInvoice = true,
        string $marketCode = 'LK',
        string $currencyCode = 'LKR',
        string $batchNumber = 'SSB-LK-20261012-01',
        string $invoiceNumber = 'SSI-LK-20261012-0001',
    ): array {
        $admin = $this->makeAdmin();
        $currencyId = (int) DB::table('currencies')->insertGetId(['code' => $currencyCode]);
        $marketId = (int) DB::table('markets')->insertGetId([
            'code' => $marketCode,
            'currency_id' => $currencyId,
        ]);

        $supplier = Company::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Alpha Supplies '.$currencyCode,
        ]);
        $platform = Company::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Platform Origin '.$currencyCode,
        ]);

        $batch = SupplierSettlementBatch::query()->create([
            'uuid' => UuidService::generate(),
            'batch_number' => $batchNumber,
            'market_id' => $marketId,
            'market_code_snapshot' => $marketCode,
            'timezone_snapshot' => 'Asia/Colombo',
            'settlement_date' => '2026-10-12',
            'kind' => SupplierSettlementBatch::KIND_DAILY,
            'sequence' => 1,
            'status' => SupplierSettlementBatch::STATUS_OPEN,
            'generation_source' => SupplierSettlementBatch::GENERATION_SOURCE_MANUAL,
            'generated_by' => $admin->id,
            'generated_at' => now(),
        ]);

        $invoice = null;
        if ($withInvoice) {
            $invoice = SupplierSettlementInvoice::query()->create([
                'uuid' => UuidService::generate(),
                'invoice_number' => $invoiceNumber,
                'batch_id' => $batch->id,
                'supplier_company_id' => $supplier->id,
                'supplier_company_name_snapshot' => $supplier->name,
                'currency_id' => $currencyId,
                'currency_code_snapshot' => $currencyCode,
                'payable_total' => '12450.00',
                'payment_status' => SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
                'instruction_status' => SupplierSettlementInvoice::INSTRUCTION_STATUS_ACTIVE,
                'issued_at' => now(),
            ]);

            SupplierSettlementInvoiceLine::query()->create([
                'uuid' => UuidService::generate(),
                'invoice_id' => $invoice->id,
                'settlement_date' => '2026-10-12',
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
                'product_name_snapshot' => 'Smart Watch Band',
                'variant_name_snapshot' => 'Black',
                'quantity' => 2,
                'unit_cost' => '6225.00',
                'line_payable' => '12450.00',
                'currency_id' => $currencyId,
                'currency_code_snapshot' => $currencyCode,
                'line_payment_status' => SupplierSettlementInvoiceLine::LINE_PAYMENT_STATUS_UNPAID,
            ]);
        }

        return compact('admin', 'supplier', 'platform', 'batch', 'invoice', 'currencyId', 'marketId');
    }

    /**
     * @return array{
     *     admin: User,
     *     supplier: Company,
     *     platform: Company,
     *     batch: SupplierSettlementBatch,
     *     invoice: SupplierSettlementInvoice,
     *     currencyId: int,
     *     marketId: int
     * }
     */
    private function seedLockedExportFixture(bool $withDesignations = true): array
    {
        $fixture = $this->seedOpenBatchFixture();
        $fixture['batch']->forceFill([
            'status' => SupplierSettlementBatch::STATUS_LOCKED,
            'locked_by' => $fixture['admin']->id,
            'locked_at' => now(),
        ])->save();

        if ($withDesignations) {
            $this->seedAccountDesignations($fixture);
        }

        return $fixture;
    }

    /**
     * @param  array{
     *     admin: User,
     *     supplier: Company,
     *     platform: Company,
     *     currencyId: int
     * }  $fixture
     */
    private function seedAccountDesignations(array $fixture): void
    {
        $originAccountId = (int) DB::table('company_bank_accounts')->insertGetId([
            'company_id' => $fixture['platform']->id,
            'uuid' => (string) Str::uuid(),
            'account_name' => 'Platform Origin',
            'bank_name' => 'Commercial Bank',
            'branch_name' => 'Head Office',
            'bank_code' => '7056',
            'branch_code' => '001',
            'account_number' => '000123456789012',
        ]);

        $beneficiaryAccountId = (int) DB::table('company_bank_accounts')->insertGetId([
            'company_id' => $fixture['supplier']->id,
            'uuid' => (string) Str::uuid(),
            'account_name' => 'Supplier Beneficiary',
            'bank_name' => 'Commercial Bank',
            'branch_name' => 'Colombo',
            'bank_code' => '7010',
            'branch_code' => '001',
            'account_number' => '000987654321098',
        ]);

        SupplierSettlementAccountDesignation::query()->create([
            'uuid' => UuidService::generate(),
            'role' => SupplierSettlementAccountDesignation::ROLE_PLATFORM_ORIGIN,
            'company_id' => $fixture['platform']->id,
            'currency_id' => $fixture['currencyId'],
            'company_bank_account_id' => $originAccountId,
            'designated_by' => $fixture['admin']->id,
            'designated_at' => now(),
        ]);

        SupplierSettlementAccountDesignation::query()->create([
            'uuid' => UuidService::generate(),
            'role' => SupplierSettlementAccountDesignation::ROLE_SUPPLIER_BENEFICIARY,
            'company_id' => $fixture['supplier']->id,
            'currency_id' => $fixture['currencyId'],
            'company_bank_account_id' => $beneficiaryAccountId,
            'designated_by' => $fixture['admin']->id,
            'designated_at' => now(),
        ]);
    }

    /**
     * @param  array{
     *     admin: User,
     *     supplier: Company,
     *     currencyId: int
     * }  $fixture
     */
    private function seedBeneficiaryDesignationOnly(array $fixture): void
    {
        $beneficiaryAccountId = (int) DB::table('company_bank_accounts')->insertGetId([
            'company_id' => $fixture['supplier']->id,
            'uuid' => (string) Str::uuid(),
            'account_name' => 'Supplier Beneficiary',
            'bank_name' => 'Commercial Bank',
            'branch_name' => 'Colombo',
            'bank_code' => '7010',
            'branch_code' => '001',
            'account_number' => '000987654321098',
        ]);

        SupplierSettlementAccountDesignation::query()->create([
            'uuid' => UuidService::generate(),
            'role' => SupplierSettlementAccountDesignation::ROLE_SUPPLIER_BENEFICIARY,
            'company_id' => $fixture['supplier']->id,
            'currency_id' => $fixture['currencyId'],
            'company_bank_account_id' => $beneficiaryAccountId,
            'designated_by' => $fixture['admin']->id,
            'designated_at' => now(),
        ]);
    }
}
