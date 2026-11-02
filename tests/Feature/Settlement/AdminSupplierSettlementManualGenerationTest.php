<?php

namespace Tests\Feature\Settlement;

use App\Models\User;
use App\Services\Settlement\AdminSupplierDailySettlementGenerationService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Enums\CourierReceiptImportRowMatchResult;
use Feeder\Core\Enums\CourierReceiptImportStatus;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\SupplierPayment;
use Feeder\Core\Models\SupplierSettlementBatch;
use Feeder\Core\Models\SupplierSettlementInvoice;
use Feeder\Core\Models\SupplierSettlementInvoiceLine;
use Feeder\Core\Services\UuidService;
use Feeder\Core\Models\SupplierSettlementReturnedReference;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Mockery;
use Tests\Support\UsesIsolatedSqliteSettlementGenerationDatabase;
use Tests\TestCase;

class AdminSupplierSettlementManualGenerationTest extends TestCase
{
    use UsesIsolatedSqliteSettlementGenerationDatabase;

    /** @var list<string> */
    private array $allowedPermissions = [];

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpIsolatedSqliteSettlementGenerationDatabase();
        config([
            'cache.default' => 'array',
            'feeder.markets.timezones' => [
                'lk' => 'Asia/Colombo',
                'my' => 'Asia/Kuala_Lumpur',
            ],
        ]);
        $this->allowPermissions([
            'settlements.suppliers.view',
            'settlements.suppliers.generate',
            'dashboard.view',
        ]);
    }

    public function test_unauthorized_users_cannot_preview_or_generate(): void
    {
        $fixture = $this->seedPayableFixture();
        $this->allowPermissions(['settlements.suppliers.view', 'dashboard.view']);
        $admin = $this->makeAdmin();

        $this->actingAs($admin)
            ->post(route('settlements.suppliers.batches.preview.run'), $this->generationPayload($fixture))
            ->assertForbidden();

        $this->actingAs($admin)
            ->post(route('settlements.suppliers.batches.generate'), array_merge(
                $this->generationPayload($fixture),
                ['confirm_generate' => '1'],
            ))
            ->assertForbidden();

        $this->actingAs($admin)
            ->post(route('settlements.suppliers.batches.generate-eligible'), [
                'confirm_generate' => '1',
            ])
            ->assertForbidden();

        $this->assertSame(0, SupplierSettlementBatch::query()->count());
        $this->assertSame(0, SupplierSettlementInvoice::query()->count());
    }

    public function test_batches_page_shows_outstanding_summary_without_a_date_picker_or_records(): void
    {
        $this->seedPayableFixture([
            'order_item_unit_cost_snapshot' => '100.00',
            'quantity' => 2,
            'variant_cost' => '9.99',
        ]);

        $response = $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertSee('Eligible orders')
            ->assertSee('Eligible order items')
            ->assertSee('LKR 200.00')
            ->assertSee('MYR 0.00')
            ->assertSee('Generate Eligible Batches')
            ->assertSee('id="supplierSettlementEligibleSummary"', false)
            ->assertDontSee('id="settlementGenerationDate"', false)
            ->assertDontSee('name="settlement_date"', false)
            ->assertDontSee('type="date"', false)
            ->assertDontSee('19.98');

        $this->assertSame(0, SupplierSettlementBatch::query()->count());
        $this->assertSame(0, SupplierSettlementInvoice::query()->count());
        $this->assertSame(0, SupplierSettlementInvoiceLine::query()->count());
        $this->assertStringNotContainsString('supplierSettlementGenerationPreview', (string) $response->getContent());
    }

    public function test_invalid_market_date_and_batch_type_are_rejected(): void
    {
        $fixture = $this->seedPayableFixture();
        $admin = $this->makeAdmin();

        $this->actingAs($admin)
            ->from(route('settlements.suppliers.batches'))
            ->post(route('settlements.suppliers.batches.preview.run'), [
                'market_id' => 999999,
                'settlement_date' => '2026-10-12',
                'batch_type' => 'DAILY',
            ])
            ->assertRedirect(route('settlements.suppliers.batches'))
            ->assertSessionHasErrors('market_id');

        $this->actingAs($admin)
            ->from(route('settlements.suppliers.batches'))
            ->post(route('settlements.suppliers.batches.preview.run'), [
                'market_id' => $fixture['marketId'],
                'settlement_date' => '12-10-2026',
                'batch_type' => 'DAILY',
            ])
            ->assertRedirect(route('settlements.suppliers.batches'))
            ->assertSessionHasErrors('settlement_date');

        $this->actingAs($admin)
            ->from(route('settlements.suppliers.batches'))
            ->post(route('settlements.suppliers.batches.preview.run'), [
                'market_id' => $fixture['marketId'],
                'settlement_date' => '2026-10-12',
                'batch_type' => 'WEEKLY',
            ])
            ->assertRedirect(route('settlements.suppliers.batches'))
            ->assertSessionHasErrors('batch_type');

        $this->assertSame(0, SupplierSettlementBatch::query()->count());
    }

    public function test_empty_eligibility_is_handled_safely_on_preview_and_generate(): void
    {
        $fixture = $this->seedPayableFixture([
            'confirmed_at' => CarbonImmutable::parse('2026-10-10 10:00:00', 'UTC'),
        ]);
        $admin = $this->makeAdmin();

        $this->actingAs($admin)
            ->from(route('settlements.suppliers.batches'))
            ->post(route('settlements.suppliers.batches.generate'), array_merge(
                $this->generationPayload($fixture),
                ['confirm_generate' => '1'],
            ))
            ->assertRedirect(route('settlements.suppliers.batches'))
            ->assertSessionHas('error');

        $this->assertSame(0, SupplierSettlementBatch::query()->count());
        $this->assertSame(0, SupplierSettlementInvoice::query()->count());
    }

    public function test_preview_followed_by_generation_creates_expected_batch_invoices_and_lines(): void
    {
        $fixture = $this->seedPayableFixture([
            'order_item_unit_cost_snapshot' => '125.50',
            'quantity' => 2,
            'variant_cost' => '1.00',
        ]);
        $admin = $this->makeAdmin();

        $this->actingAs($admin)
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertSee('LKR 251.00')
            ->assertDontSee('id="settlementGenerationDate"', false);

        $this->assertSame(0, SupplierSettlementBatch::query()->count());

        $response = $this->actingAs($admin)
            ->post(route('settlements.suppliers.batches.generate'), array_merge(
                $this->generationPayload($fixture),
                ['confirm_generate' => '1'],
            ));

        $batch = SupplierSettlementBatch::query()->firstOrFail();
        $response->assertRedirect(route('settlements.suppliers.batches.show', $batch))
            ->assertSessionHas('success');

        $this->assertSame(SupplierSettlementBatch::KIND_DAILY, $batch->kind);
        $this->assertSame(SupplierSettlementBatch::STATUS_OPEN, $batch->status);
        $this->assertSame(SupplierSettlementBatch::GENERATION_SOURCE_MANUAL, $batch->generation_source);
        $this->assertSame('2026-10-12', $batch->settlement_date?->toDateString());
        $this->assertSame(1, SupplierSettlementInvoice::query()->count());
        $this->assertSame(1, SupplierSettlementInvoiceLine::query()->count());

        $line = SupplierSettlementInvoiceLine::query()->firstOrFail();
        $this->assertSame('125.50', (string) $line->unit_cost);
        $this->assertSame('251.00', (string) $line->line_payable);
        $this->assertSame(2, (int) $line->quantity);
        $this->assertSame(
            SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            $line->invoice->payment_status
        );
        $this->assertSame(0, SupplierPayment::query()->count());
    }

    public function test_repeating_daily_generation_rebuilds_existing_open_batch(): void
    {
        $fixture = $this->seedPayableFixture([
            'order_item_unit_cost_snapshot' => '50.00',
            'quantity' => 1,
        ]);
        $admin = $this->makeAdmin();
        $payload = array_merge($this->generationPayload($fixture), ['confirm_generate' => '1']);

        $this->actingAs($admin)->post(route('settlements.suppliers.batches.generate'), $payload)
            ->assertRedirect();

        $firstBatch = SupplierSettlementBatch::query()->firstOrFail();
        $firstInvoiceId = (int) SupplierSettlementInvoice::query()->value('id');

        $this->actingAs($admin)->post(route('settlements.suppliers.batches.generate'), $payload)
            ->assertRedirect(route('settlements.suppliers.batches.show', $firstBatch))
            ->assertSessionHas('success');

        $this->assertSame(1, SupplierSettlementBatch::query()->count());
        $this->assertSame((int) $firstBatch->id, (int) SupplierSettlementBatch::query()->value('id'));
        $this->assertSame(1, SupplierSettlementInvoice::query()->count());
        $this->assertNotSame($firstInvoiceId, (int) SupplierSettlementInvoice::query()->value('id'));
        $this->assertSame(0, SupplierPayment::query()->count());
    }

    public function test_catch_up_uses_selected_business_date_and_does_not_sweep_other_dates(): void
    {
        $sameDay = $this->seedPayableFixture([
            'order_item_unit_cost_snapshot' => '40.00',
            'quantity' => 1,
            'tracking' => 'TRK-SAME',
            'order_number' => 'ORD-SAME',
        ]);
        $otherDay = $this->seedPayableFixture([
            'order_item_unit_cost_snapshot' => '80.00',
            'quantity' => 1,
            'tracking' => 'TRK-OTHER',
            'order_number' => 'ORD-OTHER',
            'confirmed_at' => CarbonImmutable::parse('2026-10-11 04:30:00', 'UTC'),
            'reuse_market' => $sameDay,
        ]);

        $admin = $this->makeAdmin();
        $payload = [
            'market_id' => $sameDay['marketId'],
            'settlement_date' => '2026-10-12',
            'batch_type' => 'CATCH_UP',
            'confirm_generate' => '1',
        ];

        $this->actingAs($admin)
            ->post(route('settlements.suppliers.batches.generate'), $payload)
            ->assertRedirect();

        $batch = SupplierSettlementBatch::query()->firstOrFail();
        $this->assertSame(SupplierSettlementBatch::KIND_CATCH_UP, $batch->kind);
        $this->assertSame('2026-10-12', $batch->settlement_date?->toDateString());
        $this->assertSame(1, SupplierSettlementInvoiceLine::query()->count());
        $this->assertDatabaseHas('supplier_settlement_invoice_lines', [
            'order_item_id' => $sameDay['orderItemId'],
            'line_payable' => '40.00',
        ]);
        $this->assertDatabaseMissing('supplier_settlement_invoice_lines', [
            'order_item_id' => $otherDay['orderItemId'],
        ]);
    }

    public function test_market_isolation_and_supplier_invoice_separation(): void
    {
        $lk = $this->seedPayableFixture([
            'order_item_unit_cost_snapshot' => '30.00',
            'quantity' => 1,
            'tracking' => 'TRK-LK',
            'order_number' => 'ORD-LK',
            'company_name' => 'LK Supplier',
        ]);
        $my = $this->seedPayableFixture([
            'market_code' => 'my',
            'currency_code' => 'MYR',
            'order_item_unit_cost_snapshot' => '20.00',
            'quantity' => 1,
            'tracking' => 'TRK-MY',
            'order_number' => 'ORD-MY',
            'company_name' => 'MY Supplier',
            'confirmed_at' => CarbonImmutable::parse('2026-10-12 02:30:00', 'UTC'),
        ]);
        $secondLkSupplier = $this->seedPayableFixture([
            'order_item_unit_cost_snapshot' => '15.00',
            'quantity' => 2,
            'tracking' => 'TRK-LK-2',
            'order_number' => 'ORD-LK-2',
            'company_name' => 'Second LK Supplier',
            'reuse_market' => $lk,
        ]);

        $admin = $this->makeAdmin();

        $this->actingAs($admin)->post(route('settlements.suppliers.batches.generate'), [
            'market_id' => $lk['marketId'],
            'settlement_date' => '2026-10-12',
            'batch_type' => 'DAILY',
            'confirm_generate' => '1',
        ])->assertRedirect();

        $lkBatch = SupplierSettlementBatch::query()->where('market_id', $lk['marketId'])->firstOrFail();
        $this->assertSame(2, SupplierSettlementInvoice::query()->where('batch_id', $lkBatch->id)->count());
        $this->assertSame(2, SupplierSettlementInvoiceLine::query()->whereIn(
            'order_item_id',
            [$lk['orderItemId'], $secondLkSupplier['orderItemId']]
        )->count());
        $this->assertDatabaseMissing('supplier_settlement_invoice_lines', [
            'order_item_id' => $my['orderItemId'],
        ]);
        $this->assertSame(0, SupplierSettlementBatch::query()->where('market_id', $my['marketId'])->count());
    }

    public function test_generated_totals_use_unit_cost_snapshot_not_live_variant_cost(): void
    {
        $fixture = $this->seedPayableFixture([
            'order_item_unit_cost_snapshot' => '999.99',
            'quantity' => 2,
            'variant_cost' => '1.00',
        ]);

        $this->actingAs($this->makeAdmin())
            ->post(route('settlements.suppliers.batches.generate'), array_merge(
                $this->generationPayload($fixture),
                ['confirm_generate' => '1'],
            ))
            ->assertRedirect();

        $line = SupplierSettlementInvoiceLine::query()->firstOrFail();
        $this->assertSame('999.99', (string) $line->unit_cost);
        $this->assertSame('1999.98', (string) $line->line_payable);
        $this->assertNotSame('1.00', (string) $line->unit_cost);
        $this->assertNotSame('2.00', (string) $line->line_payable);
    }

    /**
     * Exact investigation case: order item 8885-class numbers where another supplier
     * has the same product/variant display name at LKR 1,534.65. Settlement must pay
     * the order item's historical snapshot (LKR 2,351.65), never the other catalog cost.
     */
    public function test_settlement_uses_own_order_item_snapshot_not_same_named_other_supplier_cost(): void
    {
        $fixture = $this->seedPayableFixture([
            'order_number' => '12621500001',
            'company_name' => 'Supplier 5',
            'product_name' => 'Running Waist Pouch',
            'variant_name' => 'Black',
            'order_item_unit_cost_snapshot' => '2351.65',
            'variant_cost' => '2351.65',
            'quantity' => 1,
        ]);

        $otherCompanyId = (int) DB::table('companies')->insertGetId([
            'uuid' => UuidService::generate(),
            'name' => 'Supplier 9',
        ]);
        $otherUserId = (int) DB::table('users')->insertGetId([
            'uuid' => UuidService::generate(),
            'company_id' => $otherCompanyId,
            'email' => 'supplier-9-'.Str::uuid().'@feeder.local',
            'password' => Hash::make('password'),
            'user_type' => UserType::OWNER->value,
            'status' => UserStatus::ACTIVE->value,
        ]);
        $otherProductId = (int) DB::table('products')->insertGetId([
            'name' => 'Running Waist Pouch',
            'market_id' => $fixture['marketId'],
        ]);
        DB::table('product_variants')->insert([
            'product_id' => $otherProductId,
            'name' => 'Black',
            'cost' => '1534.65',
        ]);

        $this->assertNotSame($fixture['userId'], $otherUserId);

        $this->actingAs($this->makeAdmin())
            ->post(route('settlements.suppliers.batches.generate'), array_merge(
                $this->generationPayload($fixture),
                ['confirm_generate' => '1'],
            ))
            ->assertRedirect();

        $line = SupplierSettlementInvoiceLine::query()->firstOrFail();
        $invoice = SupplierSettlementInvoice::query()->firstOrFail();

        $this->assertSame($fixture['orderItemId'], (int) $line->order_item_id);
        $this->assertSame($fixture['productId'], (int) $line->product_id);
        $this->assertSame($fixture['variantId'], (int) $line->product_variant_id);
        $this->assertSame('Running Waist Pouch', (string) $line->product_name_snapshot);
        $this->assertSame('Black', (string) $line->variant_name_snapshot);
        $this->assertSame(1, (int) $line->quantity);
        $this->assertSame('2351.65', (string) $line->unit_cost);
        $this->assertSame('2351.65', (string) $line->line_payable);
        $this->assertNotSame('1534.65', (string) $line->unit_cost);
        $this->assertSame('2351.65', (string) $invoice->payable_total);
        $this->assertSame(SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID, $invoice->payment_status);
    }

    public function test_settlement_keeps_historical_snapshot_when_own_live_variant_cost_later_changes(): void
    {
        $fixture = $this->seedPayableFixture([
            'order_item_unit_cost_snapshot' => '2351.65',
            'variant_cost' => '2351.65',
            'quantity' => 1,
        ]);

        DB::table('product_variants')->where('id', $fixture['variantId'])->update([
            'cost' => '1534.65',
        ]);

        $this->actingAs($this->makeAdmin())
            ->post(route('settlements.suppliers.batches.generate'), array_merge(
                $this->generationPayload($fixture),
                ['confirm_generate' => '1'],
            ))
            ->assertRedirect();

        $line = SupplierSettlementInvoiceLine::query()->firstOrFail();
        $this->assertSame('2351.65', (string) $line->unit_cost);
        $this->assertSame('2351.65', (string) $line->line_payable);
        $this->assertSame(
            '1534.65',
            (string) DB::table('product_variants')->where('id', $fixture['variantId'])->value('cost'),
        );
    }

    public function test_generation_does_not_mark_supplier_payments_as_paid(): void
    {
        $fixture = $this->seedPayableFixture([
            'order_item_unit_cost_snapshot' => '25.00',
            'quantity' => 1,
        ]);

        $this->actingAs($this->makeAdmin())
            ->post(route('settlements.suppliers.batches.generate'), array_merge(
                $this->generationPayload($fixture),
                ['confirm_generate' => '1'],
            ))
            ->assertRedirect();

        $invoice = SupplierSettlementInvoice::query()->firstOrFail();
        $this->assertSame(SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID, $invoice->payment_status);
        $this->assertNull($invoice->effective_payment_id);
        $this->assertSame(0, SupplierPayment::query()->count());
    }

    public function test_existing_locked_and_closed_batches_remain_protected(): void
    {
        $fixture = $this->seedPayableFixture([
            'order_item_unit_cost_snapshot' => '10.00',
            'quantity' => 1,
        ]);
        $admin = $this->makeAdmin();

        foreach ([
            SupplierSettlementBatch::STATUS_LOCKED,
            SupplierSettlementBatch::STATUS_CLOSED,
        ] as $status) {
            SupplierSettlementBatch::query()->delete();

            SupplierSettlementBatch::query()->create([
                'uuid' => UuidService::generate(),
                'batch_number' => 'SSB-LK-20261012-DAILY-'.$status,
                'market_id' => $fixture['marketId'],
                'market_code_snapshot' => 'LK',
                'timezone_snapshot' => 'Asia/Colombo',
                'settlement_date' => '2026-10-12',
                'kind' => SupplierSettlementBatch::KIND_DAILY,
                'sequence' => 1,
                'status' => $status,
                'generation_source' => SupplierSettlementBatch::GENERATION_SOURCE_MANUAL,
                'generated_by' => $admin->id,
                'generated_at' => now(),
            ]);

            $beforeCount = SupplierSettlementInvoice::query()->count();

            $this->actingAs($admin)
                ->from(route('settlements.suppliers.batches'))
                ->post(route('settlements.suppliers.batches.generate'), array_merge(
                    $this->generationPayload($fixture),
                    ['confirm_generate' => '1'],
                ))
                ->assertRedirect(route('settlements.suppliers.batches'))
                ->assertSessionHas('error');

            $batch = SupplierSettlementBatch::query()->firstOrFail();
            $this->assertSame($status, $batch->status);
            $this->assertSame($beforeCount, SupplierSettlementInvoice::query()->count());
        }
    }

    public function test_batches_page_shows_generation_form_only_with_generate_permission(): void
    {
        $this->seedPayableFixture();

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertSee('id="supplierSettlementManualGenerationCard"', false)
            ->assertSee('Generate Eligible Batches')
            ->assertDontSee('id="settlementGenerationDate"', false)
            ->assertDontSee('name="settlement_date"', false);

        $this->allowPermissions(['settlements.suppliers.view', 'dashboard.view']);

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertDontSee('id="supplierSettlementManualGenerationCard"', false);
    }

    public function test_manual_generation_without_a_date_groups_suppliers_currencies_and_business_dates(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-25 08:00:00', 'UTC'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-25 08:00:00', 'UTC'));

        $lk = $this->seedPayableFixture([
            'order_item_unit_cost_snapshot' => '125.50',
            'quantity' => 2,
            'variant_cost' => '1.00',
            'company_name' => 'Alpha Supplies',
            'tracking' => 'TRK-LK-A',
            'order_number' => 'ORD-LK-A',
        ]);
        $secondSupplier = $this->seedPayableFixture([
            'order_item_unit_cost_snapshot' => '10.00',
            'quantity' => 1,
            'variant_cost' => '99.00',
            'company_name' => 'Second Supplies',
            'tracking' => 'TRK-LK-B',
            'order_number' => 'ORD-LK-B',
            'reuse_market' => $lk,
        ]);
        $older = $this->seedPayableFixture([
            'order_item_unit_cost_snapshot' => '4.00',
            'quantity' => 1,
            'variant_cost' => '80.00',
            'tracking' => 'TRK-LK-OLD',
            'order_number' => 'ORD-LK-OLD',
            'confirmed_at' => CarbonImmutable::parse('2026-10-11 04:30:00', 'UTC'),
            'reuse_market' => $lk,
        ]);
        $invalid = $this->seedPayableFixture([
            'order_item_unit_cost_snapshot' => null,
            'quantity' => 3,
            'variant_cost' => '70.00',
            'tracking' => 'TRK-LK-BAD',
            'order_number' => 'ORD-LK-BAD',
            'reuse_market' => $lk,
        ]);
        $zero = $this->seedPayableFixture([
            'order_item_unit_cost_snapshot' => '0.00',
            'quantity' => 4,
            'variant_cost' => '55.00',
            'tracking' => 'TRK-LK-ZERO',
            'order_number' => 'ORD-LK-ZERO',
            'reuse_market' => $lk,
        ]);
        $returned = $this->seedPayableFixture([
            'order_item_unit_cost_snapshot' => '30.00',
            'quantity' => 1,
            'variant_cost' => '1.00',
            'tracking' => 'TRK-LK-RET',
            'order_number' => 'ORD-LK-RET',
            'reuse_market' => $lk,
        ]);
        SupplierSettlementReturnedReference::query()->create([
            'uuid' => UuidService::generate(),
            'batch_id' => $this->insertPlaceholderBatch($lk),
            'supplier_company_id' => $returned['companyId'],
            'currency_id' => $returned['currencyId'],
            'currency_code_snapshot' => 'LKR',
            'order_id' => $returned['orderId'],
            'order_item_id' => $returned['orderItemId'],
            'order_number_snapshot' => 'ORD-LK-RET',
            'order_status_snapshot' => 'DELIVERED',
            'supplier_user_id' => $returned['userId'],
            'product_id' => $returned['productId'],
            'product_variant_id' => $returned['variantId'],
            'product_name_snapshot' => 'Wireless Earbuds',
            'variant_name_snapshot' => 'Black',
            'quantity' => 1,
            'unit_cost' => '30.00',
            'display_payable' => '30.00',
            'returned_at_business_date' => '2026-10-12',
            'source' => SupplierSettlementReturnedReference::SOURCE_PRE_LOCK,
        ]);
        $my = $this->seedPayableFixture([
            'market_code' => 'my',
            'currency_code' => 'MYR',
            'order_item_unit_cost_snapshot' => '7.50',
            'quantity' => 2,
            'variant_cost' => '1.00',
            'company_name' => 'MY Supplier',
            'tracking' => 'TRK-MY',
            'order_number' => 'ORD-MY',
            'confirmed_at' => CarbonImmutable::parse('2026-10-12 02:30:00', 'UTC'),
        ]);

        $admin = $this->makeAdmin();
        $page = $this->actingAs($admin)
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertSee('LKR 265.00')
            ->assertSee('MYR 15.00')
            ->assertSee('2026-10-11')
            ->assertSee('2026-10-12')
            ->assertDontSee('280.00');

        $this->assertStringContainsString('id="supplierSettlementEligibleOrderCount"', (string) $page->getContent());
        $this->assertSame(0, SupplierSettlementInvoiceLine::query()->count());

        $this->actingAs($admin)
            ->followingRedirects()
            ->post(route('settlements.suppliers.batches.generate-eligible'), [
                'confirm_generate' => '1',
            ])
            ->assertOk()
            ->assertSee('Generated 3 supplier settlement batches and 4 eligible items.')
            ->assertSee('LKR 265.00')
            ->assertSee('MYR 15.00')
            ->assertSee('No eligible supplier payable items are waiting for batch generation.')
            ->assertDontSee('id="settlementGenerationDate"', false);

        $this->assertSame(3, SupplierSettlementBatch::query()
            ->whereNull('voided_at')
            ->where('kind', SupplierSettlementBatch::KIND_DAILY)
            ->where('settlement_date', '>=', '2026-10-11')
            ->count());
        $this->assertSame(2, SupplierSettlementBatch::query()
            ->where('market_id', $lk['marketId'])
            ->where('kind', SupplierSettlementBatch::KIND_DAILY)
            ->where('settlement_date', '>=', '2026-10-11')
            ->count());
        $this->assertSame(1, SupplierSettlementBatch::query()->where('market_id', $my['marketId'])->count());

        $sameDayBatch = SupplierSettlementBatch::query()
            ->where('market_id', $lk['marketId'])
            ->whereDate('settlement_date', '2026-10-12')
            ->where('kind', SupplierSettlementBatch::KIND_DAILY)
            ->firstOrFail();
        $this->assertSame(2, SupplierSettlementInvoice::query()->where('batch_id', $sameDayBatch->id)->count());

        $line = SupplierSettlementInvoiceLine::query()->where('order_item_id', $lk['orderItemId'])->firstOrFail();
        $this->assertSame('125.50', (string) $line->unit_cost);
        $this->assertSame('251.00', (string) $line->line_payable);
        $this->assertNotSame('1.00', (string) $line->unit_cost);

        $this->assertDatabaseHas('supplier_settlement_invoice_lines', [
            'order_item_id' => $secondSupplier['orderItemId'],
            'line_payable' => '10.00',
        ]);
        $this->assertDatabaseHas('supplier_settlement_invoice_lines', [
            'order_item_id' => $older['orderItemId'],
            'line_payable' => '4.00',
        ]);
        $this->assertDatabaseHas('supplier_settlement_invoice_lines', [
            'order_item_id' => $my['orderItemId'],
            'line_payable' => '15.00',
            'currency_code_snapshot' => 'MYR',
        ]);
        $this->assertDatabaseMissing('supplier_settlement_invoice_lines', [
            'order_item_id' => $invalid['orderItemId'],
        ]);
        $this->assertDatabaseMissing('supplier_settlement_invoice_lines', [
            'order_item_id' => $zero['orderItemId'],
        ]);
        $this->assertDatabaseMissing('supplier_settlement_invoice_lines', [
            'order_item_id' => $returned['orderItemId'],
        ]);
        $this->assertSame(0, SupplierPayment::query()->count());
        $this->assertSame(
            SupplierSettlementBatch::GENERATION_SOURCE_MANUAL,
            SupplierSettlementBatch::query()->where('batch_number', $sameDayBatch->batch_number)->value('generation_source'),
        );

        $this->actingAs($admin)
            ->post(route('settlements.suppliers.batches.generate-eligible'), [
                'confirm_generate' => '1',
            ])
            ->assertRedirect(route('settlements.suppliers.batches'))
            ->assertSessionHas('warning');

        $this->assertSame(4, SupplierSettlementInvoiceLine::query()->count());
        $this->assertSame(3, SupplierSettlementBatch::query()
            ->where('kind', SupplierSettlementBatch::KIND_DAILY)
            ->whereNull('voided_at')
            ->where('settlement_date', '>=', '2026-10-11')
            ->count());

        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
    }

    public function test_empty_eligible_generation_creates_nothing_and_concurrent_requests_are_blocked(): void
    {
        $admin = $this->makeAdmin();

        $this->actingAs($admin)
            ->from(route('settlements.suppliers.batches'))
            ->post(route('settlements.suppliers.batches.generate-eligible'), [])
            ->assertRedirect(route('settlements.suppliers.batches'))
            ->assertSessionHasErrors('confirm_generate');

        $this->actingAs($admin)
            ->post(route('settlements.suppliers.batches.generate-eligible'), [
                'confirm_generate' => '1',
            ])
            ->assertRedirect(route('settlements.suppliers.batches'))
            ->assertSessionHas('warning');

        $this->assertSame(0, SupplierSettlementBatch::query()->count());

        $fixture = $this->seedPayableFixture([
            'order_item_unit_cost_snapshot' => '20.00',
            'quantity' => 1,
        ]);
        $service = $this->app->make(AdminSupplierDailySettlementGenerationService::class);
        $lock = Cache::lock($service->lockName(), 60);
        $this->assertTrue($lock->get());
        Cache::put($service->lockName().':owner-meta', [
            'owner' => $lock->owner(),
            'pid' => getmypid(),
            'started_at' => gmdate('c'),
        ], 60);

        try {
            $this->actingAs($admin)
                ->post(route('settlements.suppliers.batches.generate-eligible'), [
                    'confirm_generate' => '1',
                ])
                ->assertRedirect(route('settlements.suppliers.batches'))
                ->assertSessionHas('error');
        } finally {
            $lock->release();
            Cache::forget($service->lockName().':owner-meta');
        }

        $this->assertSame(0, SupplierSettlementInvoiceLine::query()->count());
        $this->assertDatabaseMissing('supplier_settlement_invoice_lines', [
            'order_item_id' => $fixture['orderItemId'],
        ]);
    }

    public function test_last_automatic_generation_uses_only_a_persisted_scheduled_batch(): void
    {
        $fixture = $this->seedPayableFixture([
            'order_item_unit_cost_snapshot' => '12.00',
            'quantity' => 1,
        ]);
        $admin = $this->makeAdmin();

        $this->actingAs($admin)
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertSee('Not recorded');

        $this->actingAs($admin)
            ->post(route('settlements.suppliers.batches.generate-eligible'), [
                'confirm_generate' => '1',
            ])
            ->assertRedirect();

        $this->actingAs($admin)
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertSee('Not recorded');

        $scheduled = SupplierSettlementBatch::query()->create([
            'uuid' => UuidService::generate(),
            'batch_number' => 'SSB-LK-20261001-DAILY-1',
            'market_id' => $fixture['marketId'],
            'market_code_snapshot' => 'LK',
            'timezone_snapshot' => 'Asia/Colombo',
            'settlement_date' => '2026-10-01',
            'kind' => SupplierSettlementBatch::KIND_DAILY,
            'sequence' => 1,
            'status' => SupplierSettlementBatch::STATUS_OPEN,
            'generation_source' => SupplierSettlementBatch::GENERATION_SOURCE_SCHEDULED,
            'generated_by' => $admin->id,
            'generated_at' => CarbonImmutable::parse('2026-10-12 18:00:00', 'UTC'),
        ]);

        $this->actingAs($admin)
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertSee('2026-10-12 23:30')
            ->assertSee('Asia/Colombo')
            ->assertSee($scheduled->batch_number)
            ->assertSee('2026-10-01')
            ->assertSee('2026-10-12');
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @return array{market_id: int, settlement_date: string, batch_type: string}
     */
    private function generationPayload(array $fixture, string $batchType = 'DAILY'): array
    {
        return [
            'market_id' => (int) $fixture['marketId'],
            'settlement_date' => '2026-10-12',
            'batch_type' => $batchType,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, int|string>
     */
    private function seedPayableFixture(array $overrides = []): array
    {
        if (isset($overrides['reuse_market']) && is_array($overrides['reuse_market'])) {
            $currencyId = (int) $overrides['reuse_market']['currencyId'];
            $marketId = (int) $overrides['reuse_market']['marketId'];
        } else {
            $currencyId = (int) DB::table('currencies')->insertGetId([
                'code' => $overrides['currency_code'] ?? 'LKR',
            ]);
            $marketId = (int) DB::table('markets')->insertGetId([
                'code' => $overrides['market_code'] ?? 'lk',
                'currency_id' => $currencyId,
                'market_number' => ($overrides['market_code'] ?? 'lk') === 'my' ? 2 : 1,
                'is_active' => true,
            ]);
        }

        $companyId = (int) DB::table('companies')->insertGetId([
            'uuid' => UuidService::generate(),
            'name' => $overrides['company_name'] ?? 'Alpha Supplies',
        ]);
        $userId = (int) DB::table('users')->insertGetId([
            'uuid' => UuidService::generate(),
            'company_id' => $companyId,
            'email' => 'supplier-'.Str::uuid().'@feeder.local',
            'password' => Hash::make('password'),
            'user_type' => UserType::OWNER->value,
            'status' => UserStatus::ACTIVE->value,
        ]);

        $productName = (string) ($overrides['product_name'] ?? 'Wireless Earbuds');
        $variantName = (string) ($overrides['variant_name'] ?? 'Black');

        $productId = (int) DB::table('products')->insertGetId([
            'name' => $productName,
            'market_id' => $marketId,
        ]);
        $variantId = (int) DB::table('product_variants')->insertGetId([
            'product_id' => $productId,
            'name' => $variantName,
            'cost' => $overrides['variant_cost'] ?? '100.00',
        ]);

        $confirmedAt = array_key_exists('confirmed_at', $overrides)
            ? $overrides['confirmed_at']
            : CarbonImmutable::parse('2026-10-12 04:30:00', 'UTC');
        $tracking = (string) ($overrides['tracking'] ?? 'TRK-'.Str::upper(Str::random(6)));

        $orderId = (int) DB::table('orders')->insertGetId([
            'supplier_id' => $userId,
            'market_id' => $marketId,
            'currency_id' => $currencyId,
            'order_number' => $overrides['order_number'] ?? 'ORD-'.Str::upper(Str::random(5)),
            'status' => OrderStatus::DELIVERED->value,
            'currency_code_snapshot' => $overrides['currency_code'] ?? 'LKR',
            'delivered_at' => CarbonImmutable::parse('2026-10-11 08:00:00', 'UTC'),
            'returned_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $orderItemId = (int) DB::table('order_items')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'order_id' => $orderId,
            'product_id' => $productId,
            'product_variant_id' => $variantId,
            'product_name_snapshot' => $productName,
            'variant_name_snapshot' => $variantName,
            'quantity' => $overrides['quantity'] ?? 1,
            'unit_cost_snapshot' => array_key_exists('order_item_unit_cost_snapshot', $overrides)
                ? $overrides['order_item_unit_cost_snapshot']
                : '50.00',
        ]);

        $courierServiceId = (int) DB::table('courier_services')->insertGetId([]);
        $shipmentId = (int) DB::table('shipments')->insertGetId([
            'order_id' => $orderId,
            'supplier_id' => $userId,
            'courier_service_id' => $courierServiceId,
            'tracking_number' => $tracking,
        ]);
        $importId = (int) DB::table('courier_receipt_imports')->insertGetId([
            'courier_service_id' => $courierServiceId,
            'status' => CourierReceiptImportStatus::CONFIRMED->value,
            'confirmed_at' => $confirmedAt,
        ]);
        $importRowId = (int) DB::table('courier_receipt_import_rows')->insertGetId([
            'courier_receipt_import_id' => $importId,
            'normalized_tracking_number' => $tracking,
            'match_result' => CourierReceiptImportRowMatchResult::MATCHED->value,
            'matched_order_id' => $orderId,
            'matched_shipment_id' => $shipmentId,
            'matched_supplier_id' => $userId,
        ]);

        return [
            'currencyId' => $currencyId,
            'marketId' => $marketId,
            'companyId' => $companyId,
            'userId' => $userId,
            'productId' => $productId,
            'variantId' => $variantId,
            'orderId' => $orderId,
            'orderItemId' => $orderItemId,
            'shipmentId' => $shipmentId,
            'courierServiceId' => $courierServiceId,
            'importId' => $importId,
            'importRowId' => $importRowId,
        ];
    }

    /**
     * @param  array<string, int|string>  $fixture
     */
    private function insertPlaceholderBatch(array $fixture): int
    {
        return (int) DB::table('supplier_settlement_batches')->insertGetId([
            'uuid' => UuidService::generate(),
            'batch_number' => 'SSB-PLACEHOLDER-'.Str::upper(Str::random(6)),
            'market_id' => $fixture['marketId'],
            'market_code_snapshot' => 'LK',
            'timezone_snapshot' => 'Asia/Colombo',
            'settlement_date' => '2026-09-01',
            'kind' => SupplierSettlementBatch::KIND_DAILY,
            'sequence' => 1,
            'status' => SupplierSettlementBatch::STATUS_LOCKED,
            'generation_source' => SupplierSettlementBatch::GENERATION_SOURCE_MANUAL,
            'generated_by' => $this->makeAdmin()->id,
            'generated_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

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
            'email' => 'admin-settlement-generate-'.Str::uuid().'@feeder.local',
            'phone' => '071'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);
    }
}
