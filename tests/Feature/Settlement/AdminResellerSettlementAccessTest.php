<?php

namespace Tests\Feature\Settlement;

use App\Models\User;
use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Contracts\PermissionServiceInterface;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Currency;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\ResellerPayment;
use Feeder\Core\Models\ResellerSettlementBatch;
use Feeder\Core\Models\ResellerSettlementInvoice;
use Feeder\Core\Services\UuidService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Mockery;
use Tests\Support\UsesIsolatedSqliteResellerSettlementDatabase;
use Tests\TestCase;

/**
 * Authorization for Reseller Settlement Payment Batches.
 *
 * Access uses settlements.resellers.view — independent from orders.view and
 * settlements.suppliers.*.
 */
class AdminResellerSettlementAccessTest extends TestCase
{
    use UsesIsolatedSqliteResellerSettlementDatabase;

    /** @var list<string> */
    private array $allowedPermissions = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpIsolatedSqliteResellerSettlementDatabase();
        config(['cache.default' => 'array']);
    }

    public function test_manager_with_reseller_settlement_view_can_open_page_without_orders_view(): void
    {
        $this->allowPermissions(['settlements.resellers.view', 'dashboard.view']);

        $this->assertFalse(in_array('orders.view', $this->allowedPermissions, true));

        $this->actingAs($this->makeAdminUser())
            ->get(route('settlements.resellers.batches'))
            ->assertOk()
            ->assertSee('Payment Batches');
    }

    public function test_manager_with_only_supplier_settlement_permissions_cannot_access_reseller_settlement(): void
    {
        $this->allowPermissions([
            'dashboard.view',
            'settlements.suppliers.view',
            'settlements.suppliers.generate',
            'settlements.suppliers.lock',
            'settlements.suppliers.bank_exports.prepare',
            'settlements.suppliers.payments.record',
        ]);

        $this->actingAs($this->makeAdminUser())
            ->get(route('settlements.resellers.batches'))
            ->assertForbidden();
    }

    public function test_manager_with_only_orders_view_cannot_access_reseller_settlement(): void
    {
        $this->allowPermissions(['dashboard.view', 'orders.view']);

        $this->actingAs($this->makeAdminUser())
            ->get(route('settlements.resellers.batches'))
            ->assertForbidden();
    }

    public function test_unauthorized_direct_url_access_is_rejected(): void
    {
        $this->allowPermissions(['dashboard.view']);

        $this->actingAs($this->makeAdminUser())
            ->get(route('settlements.resellers.batches'))
            ->assertForbidden();
    }

    public function test_generate_requires_generate_permission(): void
    {
        $this->allowPermissions(['settlements.resellers.view', 'dashboard.view']);

        $this->actingAs($this->makeAdminUser())
            ->post(route('settlements.resellers.batches.preview.run'), [
                'market_id' => 1,
                'settlement_date' => '2026-10-15',
                'batch_type' => 'DAILY',
            ])
            ->assertForbidden();
    }

    public function test_generate_post_requires_generate_permission_and_creates_nothing(): void
    {
        $this->allowPermissions(['settlements.resellers.view', 'dashboard.view']);

        $this->actingAs($this->makeAdminUser())
            ->post(route('settlements.resellers.batches.generate'), [
                'market_id' => 1,
                'settlement_date' => '2026-10-15',
                'batch_type' => 'DAILY',
                'confirm_generate' => '1',
            ])
            ->assertForbidden();

        $this->assertSame(0, ResellerSettlementBatch::query()->count());
    }

    public function test_payments_view_without_record_permission_cannot_record_payment(): void
    {
        $this->allowPermissions([
            'settlements.resellers.view',
            'settlements.resellers.payments.view',
            'dashboard.view',
        ]);

        [$admin, $batch, $invoice] = $this->makeLockedInvoiceFixture();

        $this->actingAs($admin)
            ->post(route('settlements.resellers.batches.invoices.payments.record', [$batch, $invoice]), [
                'amount' => '50.00',
                'currency_id' => $invoice->currency_id,
                'idempotency_key' => 'view-cannot-pay',
                'transfer_confirmed' => '1',
                'payment_reference' => 'SHOULD-NOT-POST',
            ])
            ->assertForbidden();

        $this->assertSame(0, ResellerPayment::query()->count());
        $invoice->refresh();
        $this->assertSame('0.00', number_format((float) $invoice->amount_paid, 2, '.', ''));
        $this->assertNull($invoice->effective_payment_id);
    }

    public function test_lock_requires_lock_permission(): void
    {
        $this->allowPermissions(['settlements.resellers.view', 'dashboard.view']);

        [$admin, $batch] = $this->makeOpenBatchFixture();

        $this->actingAs($admin)
            ->post(route('settlements.resellers.batches.lock', $batch), [
                'confirm_lock' => '1',
            ])
            ->assertForbidden();
    }

    public function test_record_payment_requires_payments_record_permission(): void
    {
        $this->allowPermissions(['settlements.resellers.view', 'dashboard.view']);

        [$admin, $batch, $invoice] = $this->makeLockedInvoiceFixture();

        $this->actingAs($admin)
            ->post(route('settlements.resellers.batches.invoices.payments.record', [$batch, $invoice]), [
                'amount' => '50.00',
                'currency_id' => $invoice->currency_id,
                'idempotency_key' => 'access-deny-pay',
                'transfer_confirmed' => '1',
            ])
            ->assertForbidden();
    }

    public function test_view_only_can_open_batch_invoice_and_pdf(): void
    {
        $this->allowPermissions(['settlements.resellers.view', 'dashboard.view']);

        [$admin, $batch, $invoice] = $this->makeLockedInvoiceFixture();

        $this->actingAs($admin)
            ->get(route('settlements.resellers.batches.show', $batch))
            ->assertOk()
            ->assertSee($batch->batch_number);

        $this->actingAs($admin)
            ->get(route('settlements.resellers.batches.invoices.show', [$batch, $invoice]))
            ->assertOk()
            ->assertSee($invoice->invoice_number);

        $this->actingAs($admin)
            ->get(route('settlements.resellers.batches.invoices.pdf', [$batch, $invoice]))
            ->assertOk();
    }

    /**
     * @return array{0: User, 1: ResellerSettlementBatch}
     */
    private function makeOpenBatchFixture(): array
    {
        $currency = Currency::query()->create(['code' => 'LKR']);
        $market = Market::query()->create([
            'code' => 'lk',
            'currency_id' => $currency->id,
            'is_active' => true,
        ]);
        $admin = $this->makeAdminUser();

        $batch = ResellerSettlementBatch::query()->create([
            'uuid' => UuidService::generate(),
            'batch_number' => 'RSB-LK-20261015-DAILY-OPEN',
            'market_id' => $market->id,
            'market_code_snapshot' => 'LK',
            'timezone_snapshot' => 'Asia/Colombo',
            'settlement_date' => '2026-10-15',
            'kind' => ResellerSettlementBatch::KIND_DAILY,
            'sequence' => 1,
            'status' => ResellerSettlementBatch::STATUS_OPEN,
            'generation_source' => ResellerSettlementBatch::GENERATION_SOURCE_MANUAL,
            'generated_by' => $admin->id,
            'generated_at' => now(),
        ]);

        return [$admin, $batch];
    }

    /**
     * @return array{0: User, 1: ResellerSettlementBatch, 2: ResellerSettlementInvoice}
     */
    private function makeLockedInvoiceFixture(): array
    {
        $currency = Currency::query()->create(['code' => 'LKR']);
        $market = Market::query()->create([
            'code' => 'lk',
            'currency_id' => $currency->id,
            'is_active' => true,
        ]);
        $admin = $this->makeAdminUser();

        $batch = ResellerSettlementBatch::query()->create([
            'uuid' => UuidService::generate(),
            'batch_number' => 'RSB-LK-20261015-DAILY-ACCESS',
            'market_id' => $market->id,
            'market_code_snapshot' => 'LK',
            'timezone_snapshot' => 'Asia/Colombo',
            'settlement_date' => '2026-10-15',
            'kind' => ResellerSettlementBatch::KIND_DAILY,
            'sequence' => 1,
            'status' => ResellerSettlementBatch::STATUS_LOCKED,
            'generation_source' => ResellerSettlementBatch::GENERATION_SOURCE_MANUAL,
            'generated_by' => $admin->id,
            'generated_at' => now(),
            'locked_by' => $admin->id,
            'locked_at' => now(),
        ]);

        $invoice = ResellerSettlementInvoice::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_number' => 'RSI-ACCESS-1',
            'batch_id' => $batch->id,
            'reseller_id' => $admin->id,
            'reseller_company_id' => null,
            'reseller_name_snapshot' => 'Access Reseller',
            'currency_id' => $currency->id,
            'currency_code_snapshot' => 'LKR',
            'gross_earnings_total' => '50.00',
            'debt_deduction_total' => '0.00',
            'adjustment_total' => '0.00',
            'transfer_fee_amount' => '0.00',
            'transfer_fee_currency_code_snapshot' => null,
            'transfer_fee_status' => ResellerSettlementInvoice::TRANSFER_FEE_STATUS_NOT_CONFIGURED,
            'net_payable' => '50.00',
            'amount_paid' => '0.00',
            'outstanding_balance' => '50.00',
            'payment_status' => ResellerSettlementInvoice::PAYMENT_STATUS_UNPAID,
            'instruction_status' => ResellerSettlementInvoice::INSTRUCTION_STATUS_ACTIVE,
            'issued_at' => now(),
        ]);

        return [$admin, $batch, $invoice];
    }

    /**
     * @param  list<string>  $permissions
     */
    private function allowPermissions(array $permissions): void
    {
        $this->allowedPermissions = $permissions;

        $mock = Mockery::mock(PermissionService::class);
        $mock->shouldReceive('hasPermission')
            ->andReturnUsing(fn ($user, string $permission): bool => in_array($permission, $this->allowedPermissions, true));
        $this->app->instance(PermissionService::class, $mock);
        $this->app->instance(PermissionServiceInterface::class, $mock);
    }

    private function makeAdminUser(): User
    {
        return User::query()->create([
            'uuid' => UuidService::generate(),
            'email' => 'access-'.Str::lower(Str::random(8)).'@example.test',
            'password' => Hash::make('password'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
        ]);
    }
}
