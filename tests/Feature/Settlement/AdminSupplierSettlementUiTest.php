<?php

namespace Tests\Feature\Settlement;

use App\Models\User;
use App\Services\Settlement\AdminSupplierSettlementReadService;
use Feeder\Core\Authorization\Menu\AdminMenu;
use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\SupplierPayment;
use Feeder\Core\Models\SupplierSettlementBankExport;
use Feeder\Core\Models\SupplierSettlementBatch;
use Feeder\Core\Models\SupplierSettlementInvoice;
use Feeder\Core\Models\SupplierSettlementInvoiceLine;
use Feeder\Core\Models\SupplierSettlementReturnedReference;
use Feeder\Core\Services\UuidService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use Tests\Support\UsesIsolatedSqliteSettlementUiDatabase;
use Tests\TestCase;

class AdminSupplierSettlementUiTest extends TestCase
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
        $this->allowPermissions(['settlements.suppliers.view', 'dashboard.view']);
    }

    public function test_supplier_settlement_menu_has_exactly_two_submenus(): void
    {
        $titles = [];
        foreach (AdminMenu::build()->getSections() as $section) {
            foreach ($section->getItems() as $item) {
                if ($item->getTitle() !== 'Supplier Settlement') {
                    continue;
                }
                foreach ($item->getChildren() as $child) {
                    $titles[] = $child->getTitle();
                }
            }
        }

        $this->assertSame(['Payment Batches', 'Supplier Payments'], $titles);
        $this->assertNotContains('Settlement Batches', $titles);
        $this->assertNotContains('Supplier Bank Accounts', $titles);
        $this->assertNotContains('Bank Exports', $titles);
    }

    public function test_payment_batches_page_renders_honest_empty_state_without_preview_data(): void
    {
        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertSee('Payment Batches')
            ->assertSee('id="adminSupplierSettlementBatchesPage"', false)
            ->assertSee('id="supplierSettlementBatchesEmptyState"', false)
            ->assertSee('No settlement batches found')
            ->assertDontSee('UI Preview — Payment Batches')
            ->assertDontSee('SSB-LK-20261012-01')
            ->assertDontSee('UI preview')
            ->assertSee('Payment batch visibility and generation')
            ->assertSee('Supplier Payments')
            ->assertDontSee('aria-label="Supplier Settlement sections"', false)
            ->assertDontSee('Supplier Bank Accounts')
            ->assertDontSee('Bank Exports')
            ->assertDontSee('Settlement Batches')
            ->assertDontSee('Generate Settlement Invoice')
            ->assertDontSee('id="supplierSettlementManualGenerationCard"', false)
            ->assertDontSee('id="settlementGenerationDate"', false)
            ->assertDontSee('name="settlement_date"', false)
            ->assertSee('id="supplierSettlementEligibleSummary"', false)
            ->assertSee('Not recorded')
            ->assertDontSee('Coming soon')
            ->assertDontSee('>Settle</', false);
    }

    public function test_payment_batches_page_renders_real_batch_rows(): void
    {
        $fixture = $this->seedBatchFixture();

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertSee($fixture['batch']->batch_number)
            ->assertSee('2026-10-12')
            ->assertSee('LK / LKR')
            ->assertSee('LKR 12,450.00')
            ->assertSee('Settled')
            ->assertSee('Unsettled')
            ->assertSee('View')
            ->assertSee('Print')
            ->assertDontSee('UI Preview — Payment Batches')
            ->assertDontSee('No settlement batches found')
            ->assertDontSee('>Settle</', false);
    }

    public function test_payment_batches_list_shows_single_currency_payable_total_with_code(): void
    {
        $fixture = $this->seedBatchFixture();

        $response = $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertSee($fixture['batch']->batch_number)
            ->assertSee('LKR 12,450.00');

        $html = $response->getContent();
        $rowHtml = $this->extractBatchesTableRowHtml($html, $fixture['batch']->batch_number);
        $this->assertStringContainsString('LKR 12,450.00', $rowHtml);
        $this->assertStringContainsString('View', $rowHtml);
        $this->assertStringContainsString('Print', $rowHtml);
        $this->assertStringNotContainsString('>Settle</', $rowHtml);
    }

    public function test_payment_batches_list_shows_multi_currency_totals_separately_never_combined(): void
    {
        $fixture = $this->seedBatchFixture();
        $myrCurrencyId = (int) DB::table('currencies')->insertGetId(['code' => 'MYR']);

        $myrSupplier = Company::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'MYR Supplies',
        ]);

        SupplierSettlementInvoice::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_number' => 'SSI-LK-20261012-0099',
            'batch_id' => $fixture['batch']->id,
            'supplier_company_id' => $myrSupplier->id,
            'supplier_company_name_snapshot' => 'MYR Supplies',
            'currency_id' => $myrCurrencyId,
            'currency_code_snapshot' => 'MYR',
            'payable_total' => '820.00',
            'payment_status' => SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            'instruction_status' => SupplierSettlementInvoice::INSTRUCTION_STATUS_ACTIVE,
            'issued_at' => now(),
        ]);

        // Same-currency second invoice must roll into the LKR total only.
        $secondLkrSupplier = Company::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Gamma Goods',
        ]);
        SupplierSettlementInvoice::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_number' => 'SSI-LK-20261012-0098',
            'batch_id' => $fixture['batch']->id,
            'supplier_company_id' => $secondLkrSupplier->id,
            'supplier_company_name_snapshot' => 'Gamma Goods',
            'currency_id' => $fixture['currencyId'],
            'currency_code_snapshot' => 'LKR',
            'payable_total' => '50.00',
            'payment_status' => SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            'instruction_status' => SupplierSettlementInvoice::INSTRUCTION_STATUS_ACTIVE,
            'issued_at' => now(),
        ]);

        $response = $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertSee('LKR 12,500.00')
            ->assertSee('MYR 820.00')
            ->assertSee('LKR, MYR');

        $html = $response->getContent();
        $rowHtml = $this->extractBatchesTableRowHtml($html, $fixture['batch']->batch_number);
        $this->assertStringContainsString('LKR 12,500.00', $rowHtml);
        $this->assertStringContainsString('MYR 820.00', $rowHtml);
        $this->assertStringContainsString(' · ', $rowHtml);
        // Combined numeric sum of 12500 + 820 must never appear as one payable total.
        $this->assertStringNotContainsString('13,320.00', $rowHtml);
        $this->assertStringNotContainsString('13320.00', $rowHtml);
        $this->assertStringNotContainsString('>13220<', $rowHtml);

        $totals = app(AdminSupplierSettlementReadService::class)
            ->paginateBatches()
            ->getCollection()
            ->firstWhere('id', $fixture['batch']->id)
            ?->payable_totals_by_currency;

        $this->assertSame([
            ['currency' => 'LKR', 'amount' => 12500.0],
            ['currency' => 'MYR', 'amount' => 820.0],
        ], $totals);
    }

    public function test_payment_batches_list_payable_totals_include_only_invoices_from_that_batch(): void
    {
        $fixture = $this->seedBatchFixture();
        $other = $this->seedSecondBatchAndSupplier($fixture);

        $response = $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertSee($fixture['batch']->batch_number)
            ->assertSee($other['batch']->batch_number)
            ->assertSee('LKR 12,450.00')
            ->assertSee('LKR 5,750.00');

        $html = $response->getContent();
        $primaryRow = $this->extractBatchesTableRowHtml($html, $fixture['batch']->batch_number);
        $otherRow = $this->extractBatchesTableRowHtml($html, $other['batch']->batch_number);

        $this->assertStringContainsString('LKR 12,450.00', $primaryRow);
        $this->assertStringNotContainsString('LKR 5,750.00', $primaryRow);
        $this->assertStringContainsString('LKR 5,750.00', $otherRow);
        $this->assertStringNotContainsString('LKR 12,450.00', $otherRow);
        // Cross-batch combined sum must not appear.
        $this->assertStringNotContainsString('18,200.00', $primaryRow);
        $this->assertStringNotContainsString('18,200.00', $otherRow);
    }

    public function test_payment_batches_list_empty_batch_does_not_fabricate_payable_total(): void
    {
        $fixture = $this->seedBatchFixture();
        $emptyBatch = SupplierSettlementBatch::query()->create([
            'uuid' => UuidService::generate(),
            'batch_number' => 'SSB-LK-20261014-01',
            'market_id' => $fixture['marketId'],
            'market_code_snapshot' => 'LK',
            'timezone_snapshot' => 'Asia/Colombo',
            'settlement_date' => '2026-10-14',
            'kind' => SupplierSettlementBatch::KIND_DAILY,
            'sequence' => 1,
            'status' => SupplierSettlementBatch::STATUS_OPEN,
            'generation_source' => SupplierSettlementBatch::GENERATION_SOURCE_MANUAL,
            'generated_by' => $fixture['admin']->id,
            'generated_at' => now(),
        ]);

        $response = $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertSee($emptyBatch->batch_number)
            ->assertSee('View')
            ->assertSee('Print')
            ->assertDontSee('>Settle</', false);

        $html = $response->getContent();
        $rowHtml = $this->extractBatchesTableRowHtml($html, $emptyBatch->batch_number);
        $this->assertStringContainsString('—', $rowHtml);
        $this->assertStringNotContainsString('0.00', $rowHtml);
        $this->assertStringNotContainsString('LKR 0.00', $rowHtml);
        $this->assertStringNotContainsString('>Settle</', $rowHtml);

        $totals = app(AdminSupplierSettlementReadService::class)
            ->paginateBatches()
            ->getCollection()
            ->firstWhere('id', $emptyBatch->id)
            ?->payable_totals_by_currency;

        $this->assertSame([], $totals);
    }

    public function test_settled_column_uses_payment_ledger_not_lock_or_closed_status(): void
    {
        $fixture = $this->seedBatchFixture();
        $fixture['batch']->forceFill([
            'status' => SupplierSettlementBatch::STATUS_CLOSED,
            'closed_at' => now(),
            'closed_by' => $fixture['admin']->id,
        ])->save();

        $openBatch = SupplierSettlementBatch::query()->create([
            'uuid' => UuidService::generate(),
            'batch_number' => 'SSB-LK-20261013-01',
            'market_id' => $fixture['marketId'],
            'market_code_snapshot' => 'LK',
            'timezone_snapshot' => 'Asia/Colombo',
            'settlement_date' => '2026-10-13',
            'kind' => SupplierSettlementBatch::KIND_DAILY,
            'sequence' => 1,
            'status' => SupplierSettlementBatch::STATUS_OPEN,
            'generation_source' => SupplierSettlementBatch::GENERATION_SOURCE_MANUAL,
            'generated_by' => $fixture['admin']->id,
            'generated_at' => now(),
        ]);
        $openSupplier = Company::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Open Batch Supplier',
        ]);
        SupplierSettlementInvoice::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_number' => 'SSI-LK-20261013-0001',
            'batch_id' => $openBatch->id,
            'supplier_company_id' => $openSupplier->id,
            'supplier_company_name_snapshot' => 'Open Batch Supplier',
            'currency_id' => $fixture['currencyId'],
            'currency_code_snapshot' => 'LKR',
            'payable_total' => '100.00',
            'payment_status' => SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            'instruction_status' => SupplierSettlementInvoice::INSTRUCTION_STATUS_ACTIVE,
            'issued_at' => now(),
        ]);

        $response = $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertSee('CLOSED')
            ->assertSee('Lock required')
            ->assertDontSee('>Settle</', false)
            ->assertDontSee('Settlement completed')
            ->assertDontSee('Successfully settled');

        $html = $response->getContent();
        $closedRow = $this->extractBatchesTableRowHtml($html, $fixture['batch']->batch_number);
        $openRow = $this->extractBatchesTableRowHtml($html, $openBatch->batch_number);
        $this->assertStringContainsString('Lock required', $closedRow);
        $this->assertStringContainsString('Lock required', $openRow);
        $this->assertStringNotContainsString('>Settle</', $openRow);
        // LOCKED/CLOSED/READY must not be treated as Settled without payment ledger PAID rows.
        $this->assertStringNotContainsString('status-badge is-settled', $html);
    }

    public function test_settled_column_shows_lock_required_for_unsupported_batch_status(): void
    {
        $fixture = $this->seedBatchFixture();
        $fixture['batch']->forceFill([
            'status' => 'UNKNOWN_STATUS',
            'voided_at' => null,
        ])->save();

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertSee('Lock required')
            ->assertDontSee('Successfully settled')
            ->assertDontSee('status-badge is-settled', false);
    }

    public function test_view_opens_supplier_wise_batch_page(): void
    {
        $fixture = $this->seedBatchFixture();

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertSee(route('settlements.suppliers.batches.show', $fixture['batch']), false);

        $drillDownUrl = route('settlements.suppliers.batches.suppliers.show', [
            $fixture['batch'],
            $fixture['supplier'],
        ]);

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->assertOk()
            ->assertSee('id="adminSupplierSettlementBatchDetailPage"', false)
            ->assertSee('id="supplierSettlementBatchSuppliersTable"', false)
            ->assertSee('Supplier-wise Breakdown')
            ->assertSee('Supplier-wise settlement invoices included in this payment batch.')
            ->assertSee('Alpha Supplies')
            ->assertSee('SSI-LK-20261012-0001')
            ->assertSee('12,450.00')
            ->assertSee('LKR')
            ->assertSee('UNPAID')
            ->assertSee('Payable Orders')
            ->assertSee('Payable Lines')
            ->assertSee('Persisted settlement invoices only')
            ->assertSee($drillDownUrl, false)
            ->assertSee('>View<', false)
            ->assertSee('Print Invoice')
            ->assertSee('Download PDF')
            ->assertSee(route('settlements.suppliers.batches.suppliers.invoices.print', [
                $fixture['batch'],
                $fixture['supplier'],
                $fixture['invoice'],
            ]), false)
            ->assertSee(route('settlements.suppliers.batches.suppliers.invoices.pdf', [
                $fixture['batch'],
                $fixture['supplier'],
                $fixture['invoice'],
            ]), false)
            ->assertDontSee('id="supplierSettlementBatchOrdersTable"', false)
            ->assertDontSee('Supplier Payment Breakdown');
    }

    public function test_batch_detail_supplier_summaries_exclude_other_batches_and_returned_refs(): void
    {
        $fixture = $this->seedBatchFixture();
        $other = $this->seedSecondBatchAndSupplier($fixture);

        SupplierSettlementInvoiceLine::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_id' => $fixture['invoice']->id,
            'settlement_date' => '2026-10-12',
            'order_id' => 1002,
            'order_item_id' => 2002,
            'order_number_snapshot' => 'ORD-100101',
            'order_status_snapshot' => 'DELIVERED',
            'supplier_user_id' => $fixture['admin']->id,
            'shipment_id' => 3,
            'tracking_number_snapshot' => 'TRK-3',
            'courier_service_id' => 1,
            'courier_receipt_import_id' => 1,
            'courier_receipt_import_row_id' => 3,
            'product_id' => 1,
            'product_variant_id' => 2,
            'product_name_snapshot' => 'Charging Cable',
            'variant_name_snapshot' => '1m',
            'quantity' => 1,
            'unit_cost' => '450.00',
            'line_payable' => '450.00',
            'currency_id' => $fixture['currencyId'],
            'currency_code_snapshot' => 'LKR',
            'line_payment_status' => SupplierSettlementInvoiceLine::LINE_PAYMENT_STATUS_UNPAID,
        ]);

        // Payable total stays the persisted invoice amount (not recomputed from lines).
        $fixture['invoice']->forceFill(['payable_total' => '12900.00'])->save();

        SupplierSettlementReturnedReference::query()->create([
            'uuid' => UuidService::generate(),
            'batch_id' => $fixture['batch']->id,
            'supplier_company_id' => $fixture['supplier']->id,
            'currency_id' => $fixture['currencyId'],
            'currency_code_snapshot' => 'LKR',
            'order_id' => 9001,
            'order_item_id' => 9002,
            'order_number_snapshot' => 'ORD-100901',
            'order_status_snapshot' => 'RETURNED',
            'supplier_user_id' => $fixture['admin']->id,
            'product_id' => 9,
            'product_variant_id' => 9,
            'product_name_snapshot' => 'Returned Band',
            'variant_name_snapshot' => 'Grey',
            'quantity' => 1,
            'unit_cost' => '100.00',
            'display_payable' => '0.00',
            'returned_at_business_date' => '2026-10-12',
            'source' => SupplierSettlementReturnedReference::SOURCE_PRE_LOCK,
        ]);

        $response = $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->assertOk()
            ->assertSee('Alpha Supplies')
            ->assertSee('SSI-LK-20261012-0001')
            ->assertSee('12,900.00')
            ->assertDontSee('Beta Traders')
            ->assertDontSee($other['batch']->batch_number)
            ->assertDontSee('SSI-LK-20261011-0001')
            ->assertSee('Print Invoice')
            ->assertSee('Download PDF');

        $html = $response->getContent();
        $suppliersTableStart = strpos($html, 'id="supplierSettlementBatchSuppliersTable"');
        $this->assertNotFalse($suppliersTableStart);

        $suppliersTableHtml = substr($html, $suppliersTableStart, 12000);
        $this->assertStringContainsString('Alpha Supplies', $suppliersTableHtml);
        $this->assertStringContainsString('SSI-LK-20261012-0001', $suppliersTableHtml);
        $this->assertStringContainsString('12,900.00', $suppliersTableHtml);
        $this->assertStringContainsString(
            route('settlements.suppliers.batches.suppliers.invoices.print', [
                $fixture['batch'],
                $fixture['supplier'],
                $fixture['invoice'],
            ]),
            $suppliersTableHtml
        );
        $this->assertStringContainsString(
            route('settlements.suppliers.batches.suppliers.invoices.pdf', [
                $fixture['batch'],
                $fixture['supplier'],
                $fixture['invoice'],
            ]),
            $suppliersTableHtml
        );
        // Distinct payable orders = 2 (order_id 1001 and 1002); payable lines = 2.
        $this->assertMatchesRegularExpression('/>2<\/td>\s*<td class="text-body">2<\/td>/', $suppliersTableHtml);
        $this->assertStringNotContainsString('ORD-100901', $suppliersTableHtml);
        $this->assertStringNotContainsString('Returned Band', $suppliersTableHtml);
        $this->assertStringNotContainsString('Beta Traders', $suppliersTableHtml);
        $this->assertSame(1, substr_count($suppliersTableHtml, 'SSI-LK-20261012-0001'));

        $response
            ->assertDontSee('Returned References')
            ->assertDontSee('Eligibility / Exclusion Reasons')
            ->assertDontSee('id="supplierSettlementBatchReturnedTable"', false)
            ->assertDontSee('RETURNED — display only')
            ->assertDontSee('ORD-100901');

        $paged = app(AdminSupplierSettlementReadService::class)
            ->paginateBatchSupplierInvoices($fixture['batch']);
        $this->assertSame(1, $paged->total());
        $row = $paged->getCollection()->first();
        $this->assertNotNull($row);
        $this->assertSame((int) $fixture['invoice']->id, (int) $row->id);
        $this->assertSame(12900.0, (float) $row->payable_total);
        $this->assertSame(2, (int) $row->payable_lines_count);
        $this->assertSame(2, (int) $row->payable_order_count);
    }

    public function test_batch_detail_keeps_multi_currency_supplier_invoices_separate(): void
    {
        $fixture = $this->seedBatchFixture();
        $myrCurrencyId = (int) DB::table('currencies')->insertGetId(['code' => 'MYR']);

        $myrInvoice = SupplierSettlementInvoice::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_number' => 'SSI-LK-20261012-0099',
            'batch_id' => $fixture['batch']->id,
            'supplier_company_id' => $fixture['supplier']->id,
            'supplier_company_name_snapshot' => 'Alpha Supplies',
            'currency_id' => $myrCurrencyId,
            'currency_code_snapshot' => 'MYR',
            'payable_total' => '820.00',
            'payment_status' => SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            'instruction_status' => SupplierSettlementInvoice::INSTRUCTION_STATUS_ACTIVE,
            'issued_at' => now(),
        ]);

        SupplierSettlementInvoiceLine::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_id' => $myrInvoice->id,
            'settlement_date' => '2026-10-12',
            'order_id' => 1101,
            'order_item_id' => 2101,
            'order_number_snapshot' => 'ORD-110110',
            'order_status_snapshot' => 'DELIVERED',
            'supplier_user_id' => $fixture['admin']->id,
            'shipment_id' => 11,
            'tracking_number_snapshot' => 'TRK-11',
            'courier_service_id' => 1,
            'courier_receipt_import_id' => 1,
            'courier_receipt_import_row_id' => 11,
            'product_id' => 11,
            'product_variant_id' => 11,
            'product_name_snapshot' => 'MYR Widget',
            'variant_name_snapshot' => 'Std',
            'quantity' => 1,
            'unit_cost' => '820.00',
            'line_payable' => '820.00',
            'currency_id' => $myrCurrencyId,
            'currency_code_snapshot' => 'MYR',
            'line_payment_status' => SupplierSettlementInvoiceLine::LINE_PAYMENT_STATUS_UNPAID,
        ]);

        $response = $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->assertOk()
            ->assertSee('SSI-LK-20261012-0001')
            ->assertSee('SSI-LK-20261012-0099')
            ->assertSee('12,450.00')
            ->assertSee('820.00');

        $html = $response->getContent();
        $suppliersTableStart = strpos($html, 'id="supplierSettlementBatchSuppliersTable"');
        $this->assertNotFalse($suppliersTableStart);
        $suppliersTableHtml = substr($html, $suppliersTableStart, 12000);

        $this->assertSame(1, substr_count($suppliersTableHtml, 'SSI-LK-20261012-0001'));
        $this->assertSame(1, substr_count($suppliersTableHtml, 'SSI-LK-20261012-0099'));
        $this->assertStringContainsString('LKR', $suppliersTableHtml);
        $this->assertStringContainsString('MYR', $suppliersTableHtml);
        // Combined LKR+MYR amount must never appear as one payable total.
        $this->assertStringNotContainsString('13,270.00', $suppliersTableHtml);
        $response
            ->assertDontSee('Returned References')
            ->assertDontSee('Eligibility / Exclusion Reasons')
            ->assertDontSee('id="supplierSettlementBatchReturnedTable"', false);

        $paged = app(AdminSupplierSettlementReadService::class)
            ->paginateBatchSupplierInvoices($fixture['batch']);
        $this->assertSame(2, $paged->total());
        $currencies = $paged->getCollection()->pluck('currency_code_snapshot')->sort()->values()->all();
        $this->assertSame(['LKR', 'MYR'], $currencies);
        $this->assertSame(
            [820.0, 12450.0],
            $paged->getCollection()->pluck('payable_total')->map(fn ($v) => (float) $v)->sort()->values()->all()
        );
    }

    public function test_legacy_batch_preview_route_redirects_to_batches_list_without_fabricated_data(): void
    {
        $this->assertSame(0, SupplierSettlementBatch::query()->count());
        $this->assertSame(0, SupplierSettlementInvoiceLine::query()->count());

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches.preview'))
            ->assertRedirect(route('settlements.suppliers.batches'));

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertSee('No settlement batches found')
            ->assertDontSee('UI Preview — Batch')
            ->assertDontSee('Alpha Supplies')
            ->assertDontSee('Beta Traders')
            ->assertDontSee('SSI-LK-20261012-0001')
            ->assertDontSee('12,900.00');

        $this->assertSame(0, SupplierSettlementBatch::query()->count());
        $this->assertSame(0, SupplierSettlementInvoiceLine::query()->count());
    }

    public function test_batch_detail_links_supplier_drill_down_for_batch_members_only(): void
    {
        $fixture = $this->seedBatchFixture();
        $other = $this->seedSecondBatchAndSupplier($fixture);

        $expectedDrillDown = route('settlements.suppliers.batches.suppliers.show', [
            $fixture['batch'],
            $fixture['supplier'],
        ]);
        $expectedPrintUrl = route('settlements.suppliers.batches.suppliers.invoices.print', [
            $fixture['batch'],
            $fixture['supplier'],
            $fixture['invoice'],
        ]);
        $expectedPdfUrl = route('settlements.suppliers.batches.suppliers.invoices.pdf', [
            $fixture['batch'],
            $fixture['supplier'],
            $fixture['invoice'],
        ]);
        $foreignSupplierOnCurrentBatch = route('settlements.suppliers.batches.suppliers.show', [
            $fixture['batch'],
            $other['supplier'],
        ]);
        $currentSupplierOnForeignBatch = route('settlements.suppliers.batches.suppliers.show', [
            $other['batch'],
            $fixture['supplier'],
        ]);
        $foreignBatchDrillDown = route('settlements.suppliers.batches.suppliers.show', [
            $other['batch'],
            $other['supplier'],
        ]);
        $foreignInvoicePrintUrl = route('settlements.suppliers.batches.suppliers.invoices.print', [
            $other['batch'],
            $other['supplier'],
            $other['invoice'],
        ]);
        $foreignInvoicePdfUrl = route('settlements.suppliers.batches.suppliers.invoices.pdf', [
            $other['batch'],
            $other['supplier'],
            $other['invoice'],
        ]);

        $response = $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->assertOk()
            ->assertSee('id="adminSupplierSettlementBatchDetailPage"', false)
            ->assertSee('id="supplierSettlementBatchSuppliersTable"', false)
            ->assertSee('Alpha Supplies')
            ->assertSee('SSI-LK-20261012-0001')
            ->assertSee('12,450.00')
            ->assertSee($expectedDrillDown, false)
            ->assertSee($expectedPrintUrl, false)
            ->assertSee($expectedPdfUrl, false)
            ->assertDontSee('Beta Traders')
            ->assertDontSee($foreignSupplierOnCurrentBatch, false)
            ->assertDontSee($currentSupplierOnForeignBatch, false)
            ->assertDontSee($foreignBatchDrillDown, false)
            ->assertDontSee($foreignInvoicePrintUrl, false)
            ->assertDontSee($foreignInvoicePdfUrl, false);

        $html = $response->getContent();
        $suppliersTableStart = strpos($html, 'id="supplierSettlementBatchSuppliersTable"');
        $this->assertNotFalse($suppliersTableStart);

        $suppliersTableHtml = substr($html, $suppliersTableStart, 12000);
        $this->assertStringContainsString('href="'.e($expectedDrillDown).'"', $suppliersTableHtml);
        $this->assertSame(1, substr_count($suppliersTableHtml, 'href="'.e($expectedDrillDown).'"'));
        $this->assertStringContainsString('href="'.e($expectedPrintUrl).'"', $suppliersTableHtml);
        $this->assertSame(1, substr_count($suppliersTableHtml, 'href="'.e($expectedPrintUrl).'"'));
        $this->assertStringContainsString('href="'.e($expectedPdfUrl).'"', $suppliersTableHtml);
        $this->assertSame(1, substr_count($suppliersTableHtml, 'href="'.e($expectedPdfUrl).'"'));
        $this->assertStringContainsString('>View<', $suppliersTableHtml);
        $this->assertStringContainsString('Print Invoice', $suppliersTableHtml);
        $this->assertStringContainsString('Download PDF', $suppliersTableHtml);
        $this->assertStringContainsString('Alpha Supplies', $suppliersTableHtml);
        $this->assertStringContainsString('SSI-LK-20261012-0001', $suppliersTableHtml);
        $this->assertStringNotContainsString($other['supplier']->uuid, $suppliersTableHtml);
        $this->assertStringNotContainsString($other['batch']->uuid, $suppliersTableHtml);
        $this->assertStringNotContainsString($other['invoice']->uuid, $suppliersTableHtml);

        // Membership validation still rejects invalid batch/supplier combinations.
        $this->actingAs($this->makeAdmin())
            ->get($foreignSupplierOnCurrentBatch)
            ->assertNotFound();

        $this->actingAs($this->makeAdmin())
            ->get($currentSupplierOnForeignBatch)
            ->assertNotFound();

        $this->actingAs($this->makeAdmin())
            ->get($expectedDrillDown)
            ->assertOk()
            ->assertSee('Alpha Supplies')
            ->assertSee('ORD-100100');
    }

    public function test_supplier_detail_is_scoped_to_batch_and_supplier(): void
    {
        $fixture = $this->seedBatchFixture();
        $other = $this->seedSecondBatchAndSupplier($fixture);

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

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches.suppliers.show', [
                $fixture['batch'],
                $fixture['supplier'],
            ]))
            ->assertOk()
            ->assertSee('id="adminSupplierSettlementBatchSupplierPage"', false)
            ->assertSee('Alpha Supplies')
            ->assertSee('ORD-100100')
            ->assertSee('Smart Watch Band')
            ->assertSee('12,450.00')
            ->assertSee('Print Invoice')
            ->assertSee('Download PDF')
            ->assertSee($printUrl, false)
            ->assertSee($pdfUrl, false)
            ->assertDontSee($other['batch']->batch_number)
            ->assertDontSee('Beta Traders')
            ->assertDontSee('ORD-200200')
            ->assertDontSee('Returned / Exclusion References')
            ->assertDontSee('Returned References')
            ->assertDontSee('Eligibility / Exclusion Reasons');

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches.suppliers.show', [
                $fixture['batch'],
                $other['supplier'],
            ]))
            ->assertNotFound();

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches.suppliers.show', [
                $other['batch'],
                $fixture['supplier'],
            ]))
            ->assertNotFound();
    }

    public function test_print_view_does_not_mutate_batch_data(): void
    {
        $fixture = $this->seedBatchFixture();
        $batch = $fixture['batch']->fresh();
        $before = [
            'status' => $batch->status,
            'locked_at' => optional($batch->locked_at)?->toJSON(),
            'closed_at' => optional($batch->closed_at)?->toJSON(),
            'voided_at' => optional($batch->voided_at)?->toJSON(),
            'updated_at' => optional($batch->updated_at)?->toJSON(),
            'generated_at' => optional($batch->generated_at)?->toJSON(),
        ];
        $invoice = $fixture['invoice']->fresh();
        $invoiceBefore = [
            'payable_total' => (string) $invoice->payable_total,
            'payment_status' => $invoice->payment_status,
            'instruction_status' => $invoice->instruction_status,
            'updated_at' => optional($invoice->updated_at)?->toJSON(),
        ];

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches.print', $batch))
            ->assertOk()
            ->assertSee('id="adminSupplierSettlementBatchPrintPage"', false)
            ->assertSee($batch->batch_number)
            ->assertSee('does not generate payments');

        $batchAfter = $batch->fresh();
        $this->assertSame($before, [
            'status' => $batchAfter->status,
            'locked_at' => optional($batchAfter->locked_at)?->toJSON(),
            'closed_at' => optional($batchAfter->closed_at)?->toJSON(),
            'voided_at' => optional($batchAfter->voided_at)?->toJSON(),
            'updated_at' => optional($batchAfter->updated_at)?->toJSON(),
            'generated_at' => optional($batchAfter->generated_at)?->toJSON(),
        ]);

        $invoiceAfter = $fixture['invoice']->fresh();
        $this->assertSame($invoiceBefore, [
            'payable_total' => (string) $invoiceAfter->payable_total,
            'payment_status' => $invoiceAfter->payment_status,
            'instruction_status' => $invoiceAfter->instruction_status,
            'updated_at' => optional($invoiceAfter->updated_at)?->toJSON(),
        ]);
    }

    public function test_supplier_invoice_print_returns_correct_invoice_lines_and_payable_total(): void
    {
        $fixture = $this->seedBatchFixture();
        $other = $this->seedSecondBatchAndSupplier($fixture);
        $paymentCountBefore = SupplierPayment::query()->count();

        $printUrl = route('settlements.suppliers.batches.suppliers.invoices.print', [
            $fixture['batch'],
            $fixture['supplier'],
            $fixture['invoice'],
        ]);

        $response = $this->actingAs($this->makeAdmin())
            ->get($printUrl)
            ->assertOk()
            ->assertSee('id="adminSupplierSettlementInvoicePrintPage"', false)
            ->assertSee('SSI-LK-20261012-0001')
            ->assertSee('Alpha Supplies')
            ->assertSee($fixture['batch']->batch_number)
            ->assertSee('2026-10-12')
            ->assertSee('LKR')
            ->assertSee('ORD-100100')
            ->assertSee('Smart Watch Band')
            ->assertSee('12,450.00')
            ->assertSee('UNPAID')
            ->assertSee('window.print()', false)
            ->assertDontSee('ORD-200200')
            ->assertDontSee('Beta Traders')
            ->assertDontSee($other['invoice']->invoice_number);

        $this->assertStringContainsString('Invoice total (persisted payable_total)', $response->getContent());

        $batchAfter = $fixture['batch']->fresh();
        $invoiceAfter = $fixture['invoice']->fresh();
        $this->assertSame(SupplierSettlementBatch::STATUS_LOCKED, $batchAfter->status);
        $this->assertSame('12450.00', (string) $invoiceAfter->payable_total);
        $this->assertSame(SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID, $invoiceAfter->payment_status);
        $this->assertSame($paymentCountBefore, SupplierPayment::query()->count());
    }

    public function test_supplier_invoice_print_keeps_multi_currency_invoices_separate(): void
    {
        $fixture = $this->seedBatchFixture();
        $myrCurrencyId = (int) DB::table('currencies')->insertGetId(['code' => 'MYR']);

        $myrInvoice = SupplierSettlementInvoice::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_number' => 'SSI-LK-20261012-0099',
            'batch_id' => $fixture['batch']->id,
            'supplier_company_id' => $fixture['supplier']->id,
            'supplier_company_name_snapshot' => 'Alpha Supplies',
            'currency_id' => $myrCurrencyId,
            'currency_code_snapshot' => 'MYR',
            'payable_total' => '820.00',
            'payment_status' => SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            'instruction_status' => SupplierSettlementInvoice::INSTRUCTION_STATUS_ACTIVE,
            'issued_at' => now(),
        ]);

        SupplierSettlementInvoiceLine::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_id' => $myrInvoice->id,
            'settlement_date' => '2026-10-12',
            'order_id' => 1101,
            'order_item_id' => 2101,
            'order_number_snapshot' => 'ORD-110110',
            'order_status_snapshot' => 'DELIVERED',
            'supplier_user_id' => $fixture['admin']->id,
            'shipment_id' => 11,
            'tracking_number_snapshot' => 'TRK-11',
            'courier_service_id' => 1,
            'courier_receipt_import_id' => 1,
            'courier_receipt_import_row_id' => 11,
            'product_id' => 11,
            'product_variant_id' => 11,
            'product_name_snapshot' => 'MYR Widget',
            'variant_name_snapshot' => 'Std',
            'quantity' => 1,
            'unit_cost' => '820.00',
            'line_payable' => '820.00',
            'currency_id' => $myrCurrencyId,
            'currency_code_snapshot' => 'MYR',
            'line_payment_status' => SupplierSettlementInvoiceLine::LINE_PAYMENT_STATUS_UNPAID,
        ]);

        $lkrPrintUrl = route('settlements.suppliers.batches.suppliers.invoices.print', [
            $fixture['batch'],
            $fixture['supplier'],
            $fixture['invoice'],
        ]);
        $myrPrintUrl = route('settlements.suppliers.batches.suppliers.invoices.print', [
            $fixture['batch'],
            $fixture['supplier'],
            $myrInvoice,
        ]);

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->assertOk()
            ->assertSee($lkrPrintUrl, false)
            ->assertSee($myrPrintUrl, false);

        $this->actingAs($this->makeAdmin())
            ->get($lkrPrintUrl)
            ->assertOk()
            ->assertSee('SSI-LK-20261012-0001')
            ->assertSee('LKR')
            ->assertSee('ORD-100100')
            ->assertSee('12,450.00')
            ->assertDontSee('SSI-LK-20261012-0099')
            ->assertDontSee('ORD-110110')
            ->assertDontSee('MYR Widget');

        $this->actingAs($this->makeAdmin())
            ->get($myrPrintUrl)
            ->assertOk()
            ->assertSee('SSI-LK-20261012-0099')
            ->assertSee('MYR')
            ->assertSee('ORD-110110')
            ->assertSee('820.00')
            ->assertDontSee('SSI-LK-20261012-0001')
            ->assertDontSee('ORD-100100')
            ->assertDontSee('Smart Watch Band');
    }

    public function test_supplier_invoice_print_rejects_foreign_batch_or_supplier_context(): void
    {
        $fixture = $this->seedBatchFixture();
        $other = $this->seedSecondBatchAndSupplier($fixture);

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches.suppliers.invoices.print', [
                $other['batch'],
                $fixture['supplier'],
                $fixture['invoice'],
            ]))
            ->assertNotFound();

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches.suppliers.invoices.print', [
                $fixture['batch'],
                $other['supplier'],
                $fixture['invoice'],
            ]))
            ->assertNotFound();

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches.suppliers.invoices.print', [
                $fixture['batch'],
                $fixture['supplier'],
                $other['invoice'],
            ]))
            ->assertNotFound();

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches.suppliers.invoices.print', [
                $other['batch'],
                $other['supplier'],
                $other['invoice'],
            ]))
            ->assertOk()
            ->assertSee('SSI-LK-20261011-0001')
            ->assertSee('Beta Traders')
            ->assertDontSee('SSI-LK-20261012-0001');
    }

    public function test_supplier_invoice_pdf_returns_genuine_pdf_attachment_for_persisted_invoice(): void
    {
        $fixture = $this->seedBatchFixture();
        $other = $this->seedSecondBatchAndSupplier($fixture);
        $paymentCountBefore = SupplierPayment::query()->count();

        $invoiceBefore = [
            'payable_total' => (string) $fixture['invoice']->payable_total,
            'payment_status' => $fixture['invoice']->payment_status,
            'instruction_status' => $fixture['invoice']->instruction_status,
            'updated_at' => optional($fixture['invoice']->updated_at)?->toJSON(),
        ];
        $batchBefore = [
            'status' => $fixture['batch']->status,
            'locked_at' => optional($fixture['batch']->locked_at)?->toJSON(),
            'closed_at' => optional($fixture['batch']->closed_at)?->toJSON(),
            'voided_at' => optional($fixture['batch']->voided_at)?->toJSON(),
            'updated_at' => optional($fixture['batch']->updated_at)?->toJSON(),
        ];

        $pdfUrl = route('settlements.suppliers.batches.suppliers.invoices.pdf', [
            $fixture['batch'],
            $fixture['supplier'],
            $fixture['invoice'],
        ]);

        $response = $this->actingAs($this->makeAdmin())
            ->get($pdfUrl)
            ->assertOk();

        $contentType = (string) $response->headers->get('content-type');
        $this->assertStringContainsString('application/pdf', $contentType);

        $disposition = (string) $response->headers->get('content-disposition');
        $this->assertStringContainsString('attachment', $disposition);
        $this->assertStringContainsString('SSI-LK-20261012-0001.pdf', $disposition);

        $pdfBinary = $response->getContent();
        $this->assertIsString($pdfBinary);
        $this->assertStringStartsWith('%PDF-', $pdfBinary);
        $this->assertPdfContainsText($pdfBinary, 'SSI-LK-20261012-0001');
        $this->assertPdfContainsText($pdfBinary, 'Alpha Supplies');
        $this->assertPdfContainsText($pdfBinary, $fixture['batch']->batch_number);
        $this->assertPdfContainsText($pdfBinary, 'ORD-100100');
        $this->assertPdfContainsText($pdfBinary, 'Smart Watch Band');
        $this->assertPdfContainsText($pdfBinary, '12,450.00');
        $this->assertPdfDoesNotContainText($pdfBinary, 'ORD-200200');
        $this->assertPdfDoesNotContainText($pdfBinary, 'Beta Traders');
        $this->assertPdfDoesNotContainText($pdfBinary, $other['invoice']->invoice_number);

        $batchAfter = $fixture['batch']->fresh();
        $invoiceAfter = $fixture['invoice']->fresh();
        $this->assertSame($batchBefore, [
            'status' => $batchAfter->status,
            'locked_at' => optional($batchAfter->locked_at)?->toJSON(),
            'closed_at' => optional($batchAfter->closed_at)?->toJSON(),
            'voided_at' => optional($batchAfter->voided_at)?->toJSON(),
            'updated_at' => optional($batchAfter->updated_at)?->toJSON(),
        ]);
        $this->assertSame($invoiceBefore, [
            'payable_total' => (string) $invoiceAfter->payable_total,
            'payment_status' => $invoiceAfter->payment_status,
            'instruction_status' => $invoiceAfter->instruction_status,
            'updated_at' => optional($invoiceAfter->updated_at)?->toJSON(),
        ]);
        $this->assertSame($paymentCountBefore, SupplierPayment::query()->count());
    }

    public function test_supplier_invoice_pdf_keeps_multi_currency_invoices_separate(): void
    {
        $fixture = $this->seedBatchFixture();
        $myrCurrencyId = (int) DB::table('currencies')->insertGetId(['code' => 'MYR']);

        $myrInvoice = SupplierSettlementInvoice::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_number' => 'SSI-LK-20261012-0099',
            'batch_id' => $fixture['batch']->id,
            'supplier_company_id' => $fixture['supplier']->id,
            'supplier_company_name_snapshot' => 'Alpha Supplies',
            'currency_id' => $myrCurrencyId,
            'currency_code_snapshot' => 'MYR',
            'payable_total' => '820.00',
            'payment_status' => SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            'instruction_status' => SupplierSettlementInvoice::INSTRUCTION_STATUS_ACTIVE,
            'issued_at' => now(),
        ]);

        SupplierSettlementInvoiceLine::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_id' => $myrInvoice->id,
            'settlement_date' => '2026-10-12',
            'order_id' => 1101,
            'order_item_id' => 2101,
            'order_number_snapshot' => 'ORD-110110',
            'order_status_snapshot' => 'DELIVERED',
            'supplier_user_id' => $fixture['admin']->id,
            'shipment_id' => 11,
            'tracking_number_snapshot' => 'TRK-11',
            'courier_service_id' => 1,
            'courier_receipt_import_id' => 1,
            'courier_receipt_import_row_id' => 11,
            'product_id' => 11,
            'product_variant_id' => 11,
            'product_name_snapshot' => 'MYR Widget',
            'variant_name_snapshot' => 'Std',
            'quantity' => 1,
            'unit_cost' => '820.00',
            'line_payable' => '820.00',
            'currency_id' => $myrCurrencyId,
            'currency_code_snapshot' => 'MYR',
            'line_payment_status' => SupplierSettlementInvoiceLine::LINE_PAYMENT_STATUS_UNPAID,
        ]);

        $lkrPdfUrl = route('settlements.suppliers.batches.suppliers.invoices.pdf', [
            $fixture['batch'],
            $fixture['supplier'],
            $fixture['invoice'],
        ]);
        $myrPdfUrl = route('settlements.suppliers.batches.suppliers.invoices.pdf', [
            $fixture['batch'],
            $fixture['supplier'],
            $myrInvoice,
        ]);

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->assertOk()
            ->assertSee($lkrPdfUrl, false)
            ->assertSee($myrPdfUrl, false);

        $lkrPdf = $this->actingAs($this->makeAdmin())
            ->get($lkrPdfUrl)
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf')
            ->getContent();

        $this->assertStringStartsWith('%PDF-', $lkrPdf);
        $this->assertPdfContainsText($lkrPdf, 'SSI-LK-20261012-0001');
        $this->assertPdfContainsText($lkrPdf, 'ORD-100100');
        $this->assertPdfContainsText($lkrPdf, '12,450.00');
        $this->assertPdfDoesNotContainText($lkrPdf, 'SSI-LK-20261012-0099');
        $this->assertPdfDoesNotContainText($lkrPdf, 'ORD-110110');
        $this->assertPdfDoesNotContainText($lkrPdf, 'MYR Widget');

        $myrPdf = $this->actingAs($this->makeAdmin())
            ->get($myrPdfUrl)
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf')
            ->getContent();

        $this->assertStringStartsWith('%PDF-', $myrPdf);
        $this->assertPdfContainsText($myrPdf, 'SSI-LK-20261012-0099');
        $this->assertPdfContainsText($myrPdf, 'ORD-110110');
        $this->assertPdfContainsText($myrPdf, '820.00');
        $this->assertPdfDoesNotContainText($myrPdf, 'SSI-LK-20261012-0001');
        $this->assertPdfDoesNotContainText($myrPdf, 'ORD-100100');
        $this->assertPdfDoesNotContainText($myrPdf, 'Smart Watch Band');
    }

    public function test_supplier_invoice_pdf_rejects_foreign_batch_or_supplier_context(): void
    {
        $fixture = $this->seedBatchFixture();
        $other = $this->seedSecondBatchAndSupplier($fixture);

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches.suppliers.invoices.pdf', [
                $other['batch'],
                $fixture['supplier'],
                $fixture['invoice'],
            ]))
            ->assertNotFound();

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches.suppliers.invoices.pdf', [
                $fixture['batch'],
                $other['supplier'],
                $fixture['invoice'],
            ]))
            ->assertNotFound();

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches.suppliers.invoices.pdf', [
                $fixture['batch'],
                $fixture['supplier'],
                $other['invoice'],
            ]))
            ->assertNotFound();

        $ownedPdf = $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches.suppliers.invoices.pdf', [
                $other['batch'],
                $other['supplier'],
                $other['invoice'],
            ]))
            ->assertOk()
            ->getContent();

        $this->assertStringStartsWith('%PDF-', $ownedPdf);
        $this->assertPdfContainsText($ownedPdf, 'SSI-LK-20261011-0001');
        $this->assertPdfContainsText($ownedPdf, 'Beta Traders');
        $this->assertPdfDoesNotContainText($ownedPdf, 'SSI-LK-20261012-0001');
    }

    public function test_export_download_rejects_export_from_another_batch(): void
    {
        $fixture = $this->seedBatchFixture();
        $other = $this->seedSecondBatchAndSupplier($fixture);
        $export = $this->seedReadyExport($other['batch'], $fixture['currencyId'], withFile: true);

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches.exports.download', [
                $fixture['batch'],
                $export,
            ]))
            ->assertNotFound();
    }

    public function test_user_without_settlement_view_cannot_access_settlement_deep_links(): void
    {
        $ledger = $this->seedPaymentLedgerFixture();
        $export = $this->seedReadyExport($ledger['batch'], $ledger['currencyId'], withFile: true);
        $supplier = Company::query()->findOrFail($ledger['paidInvoice']->supplier_company_id);

        $this->allowPermissions(['dashboard.view', 'orders.view']);
        $admin = $this->makeAdmin();

        $routes = [
            route('settlements.suppliers.batches'),
            route('settlements.suppliers.batches.show', $ledger['batch']),
            route('settlements.suppliers.batches.print', $ledger['batch']),
            route('settlements.suppliers.batches.preview'),
            route('settlements.suppliers.batches.suppliers.show', [$ledger['batch'], $supplier]),
            route('settlements.suppliers.batches.suppliers.invoices.print', [
                $ledger['batch'],
                $supplier,
                $ledger['paidInvoice'],
            ]),
            route('settlements.suppliers.batches.suppliers.invoices.pdf', [
                $ledger['batch'],
                $supplier,
                $ledger['paidInvoice'],
            ]),
            route('settlements.suppliers.batches.exports.download', [$ledger['batch'], $export]),
            route('settlements.suppliers.bank-accounts'),
            route('settlements.suppliers.bank-exports'),
            route('settlements.suppliers.bank-exports.show', $export),
            route('settlements.suppliers.payments'),
            route('settlements.suppliers.payments.show', $ledger['payment']),
        ];

        foreach ($routes as $url) {
            $this->actingAs($admin)->get($url)->assertForbidden();
        }
    }

    public function test_super_admin_with_settlement_view_retains_global_settlement_access_across_markets(): void
    {
        $lk = $this->seedBatchFixture();
        $my = $this->seedSecondMarketBatchFixture($lk);

        $admin = $this->makeAdmin();
        $this->assertSame(UserType::SUPER_ADMIN->value, $admin->user_type);

        $this->actingAs($admin)
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertSee($lk['batch']->batch_number)
            ->assertSee($my['batch']->batch_number);

        $this->actingAs($admin)
            ->get(route('settlements.suppliers.batches.show', $lk['batch']))
            ->assertOk()
            ->assertSee($lk['batch']->batch_number);

        $this->actingAs($admin)
            ->get(route('settlements.suppliers.batches.show', $my['batch']))
            ->assertOk()
            ->assertSee($my['batch']->batch_number);

        $list = app(AdminSupplierSettlementReadService::class)
            ->paginateBatches()
            ->getCollection()
            ->pluck('batch_number')
            ->all();

        $this->assertContains($lk['batch']->batch_number, $list);
        $this->assertContains($my['batch']->batch_number, $list);
    }

    public function test_authorized_admin_can_access_payment_and_bank_export_details(): void
    {
        $fixture = $this->seedPaymentLedgerFixture();
        $export = $this->seedReadyExport($fixture['batch'], $fixture['currencyId'], withFile: true);

        $payment = $fixture['payment']->loadMissing('supplierCompany');

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.payments.show', $payment))
            ->assertOk()
            ->assertSee($payment->payment_number)
            ->assertSee('id="supplierSettlementPaymentOrderBreakdown"', false)
            ->assertSee('ORD-100100')
            ->assertSee('Smart Watch Band')
            ->assertSee('12,450.00')
            ->assertSee(route('settlements.suppliers.batches.show', $fixture['batch']), false)
            ->assertSee(route('settlements.suppliers.batches.suppliers.show', [
                $fixture['batch'],
                $payment->supplierCompany,
            ]), false);

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.bank-exports.show', $export))
            ->assertOk()
            ->assertSee($fixture['batch']->batch_number);

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.bank-accounts'))
            ->assertOk();
    }

    public function test_cannot_download_export_for_inaccessible_batch_ownership_mismatch(): void
    {
        $fixture = $this->seedBatchFixture();
        $other = $this->seedSecondBatchAndSupplier($fixture);
        $foreignExport = $this->seedReadyExport($other['batch'], $fixture['currencyId'], withFile: true);

        // Direct URL with matching batch UUID path but foreign export UUID must not download.
        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches.exports.download', [
                $fixture['batch'],
                $foreignExport,
            ]))
            ->assertNotFound();

        Storage::disk('local')->assertExists(
            'supplier-settlement-bank-exports/'.$other['batch']->id.'/'.$foreignExport->file_uuid.'.xlsx'
        );
    }

    public function test_export_download_handles_missing_workbook_safely(): void
    {
        $fixture = $this->seedBatchFixture();
        $export = $this->seedReadyExport($fixture['batch'], $fixture['currencyId'], withFile: false);

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches.exports.download', [
                $fixture['batch'],
                $export,
            ]))
            ->assertRedirect(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->assertSessionHas('error', 'The bank workbook file is missing or invalid. No download was started.');
    }

    public function test_export_download_serves_ready_workbook_for_matching_batch(): void
    {
        $fixture = $this->seedBatchFixture();
        $export = $this->seedReadyExport($fixture['batch'], $fixture['currencyId'], withFile: true);

        $response = $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches.exports.download', [
                $fixture['batch'],
                $export,
            ]));

        $response->assertOk();
        $this->assertStringContainsString(
            'attachment',
            (string) $response->headers->get('content-disposition')
        );
    }

    public function test_bank_export_list_and_detail_link_eligible_ready_downloads(): void
    {
        $fixture = $this->seedBatchFixture();
        $export = $this->seedReadyExport($fixture['batch'], $fixture['currencyId'], withFile: true);
        $downloadUrl = route('settlements.suppliers.batches.exports.download', [
            $fixture['batch'],
            $export,
        ]);

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.bank-exports'))
            ->assertOk()
            ->assertSee('id="adminSupplierSettlementBankExportsPage"', false)
            ->assertSee($fixture['batch']->batch_number)
            ->assertSee('LKR')
            ->assertSee('Download')
            ->assertSee($downloadUrl, false)
            ->assertDontSee('Download pending wiring')
            ->assertDontSee('supplier-settlement-bank-exports/')
            ->assertSee('An export is not a confirmed transfer');

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.bank-exports.show', $export))
            ->assertOk()
            ->assertSee('id="adminSupplierSettlementBankExportDetailPage"', false)
            ->assertSee($fixture['batch']->batch_number)
            ->assertSee('LKR')
            ->assertSee($downloadUrl, false)
            ->assertSee('READY means a bank-instruction workbook is available')
            ->assertSee('does not confirm payment')
            ->assertDontSee('Download pending wiring')
            ->assertDontSee('supplier-settlement-bank-exports/');
    }

    public function test_failed_and_superseded_exports_do_not_offer_download(): void
    {
        $fixture = $this->seedBatchFixture();
        $failed = $this->seedReadyExport(
            $fixture['batch'],
            $fixture['currencyId'],
            withFile: true,
            status: SupplierSettlementBankExport::STATUS_FAILED,
            attemptNumber: 1,
        );
        $superseded = $this->seedReadyExport(
            $fixture['batch'],
            $fixture['currencyId'],
            withFile: true,
            status: SupplierSettlementBankExport::STATUS_SUPERSEDED,
            supersededAt: now(),
            attemptNumber: 2,
        );
        $readyButSupersededTimestamp = $this->seedReadyExport(
            $fixture['batch'],
            $fixture['currencyId'],
            withFile: true,
            status: SupplierSettlementBankExport::STATUS_READY,
            supersededAt: now(),
            attemptNumber: 3,
        );

        $failedUrl = route('settlements.suppliers.batches.exports.download', [$fixture['batch'], $failed]);
        $supersededUrl = route('settlements.suppliers.batches.exports.download', [$fixture['batch'], $superseded]);
        $staleReadyUrl = route('settlements.suppliers.batches.exports.download', [
            $fixture['batch'],
            $readyButSupersededTimestamp,
        ]);

        $list = $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.bank-exports'))
            ->assertOk()
            ->assertSee('Not downloadable')
            ->assertDontSee($failedUrl, false)
            ->assertDontSee($supersededUrl, false)
            ->assertDontSee($staleReadyUrl, false);

        $this->assertStringNotContainsString('Download pending wiring', $list->getContent());

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.bank-exports.show', $failed))
            ->assertOk()
            ->assertSee('Download unavailable')
            ->assertSee('This export attempt failed')
            ->assertSee('not a payment record')
            ->assertDontSee($failedUrl, false);

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.bank-exports.show', $superseded))
            ->assertOk()
            ->assertSee('Download unavailable')
            ->assertSee('superseded')
            ->assertDontSee($supersededUrl, false);

        $this->actingAs($this->makeAdmin())
            ->get($failedUrl)
            ->assertRedirect(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->assertSessionHas('error', 'No READY bank workbook is available for this payment batch export.');

        $this->actingAs($this->makeAdmin())
            ->get($staleReadyUrl)
            ->assertRedirect(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->assertSessionHas('error', 'No READY bank workbook is available for this payment batch export.');
    }

    public function test_payment_batches_list_exposes_all_eligible_ready_exports_per_batch(): void
    {
        $fixture = $this->seedBatchFixture();
        $myrCurrencyId = (int) DB::table('currencies')->insertGetId(['code' => 'MYR']);

        $lkrExport = $this->seedReadyExport(
            $fixture['batch'],
            $fixture['currencyId'],
            withFile: true,
            currencyCode: 'LKR',
            attemptNumber: 1,
        );
        $myrExport = $this->seedReadyExport(
            $fixture['batch'],
            $myrCurrencyId,
            withFile: true,
            currencyCode: 'MYR',
            attemptNumber: 1,
        );
        $failedExport = $this->seedReadyExport(
            $fixture['batch'],
            $fixture['currencyId'],
            withFile: true,
            currencyCode: 'LKR',
            status: SupplierSettlementBankExport::STATUS_FAILED,
            attemptNumber: 2,
        );

        $lkrDownload = route('settlements.suppliers.batches.exports.download', [
            $fixture['batch'],
            $lkrExport,
        ]);
        $myrDownload = route('settlements.suppliers.batches.exports.download', [
            $fixture['batch'],
            $myrExport,
        ]);
        $failedDownload = route('settlements.suppliers.batches.exports.download', [
            $fixture['batch'],
            $failedExport,
        ]);

        $response = $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches'))
            ->assertOk()
            ->assertSee($fixture['batch']->batch_number)
            ->assertSee('LKR 12,450.00')
            ->assertSee($lkrDownload, false)
            ->assertSee($myrDownload, false)
            ->assertDontSee($failedDownload, false)
            ->assertSee('Download READY LKR bank workbook', false)
            ->assertSee('Download READY MYR bank workbook', false)
            ->assertSee('never prepares a new export')
            ->assertDontSee('Successfully settled');

        $html = $response->getContent();
        $rowHtml = $this->extractBatchesTableRowHtml($html, $fixture['batch']->batch_number);
        $this->assertStringContainsString($lkrDownload, $rowHtml);
        $this->assertStringContainsString($myrDownload, $rowHtml);
        $this->assertStringContainsString('>LKR</span>', $rowHtml);
        $this->assertStringContainsString('>MYR</span>', $rowHtml);
        $this->assertStringContainsString($fixture['batch']->uuid, $lkrDownload);
        $this->assertStringContainsString($lkrExport->uuid, $lkrDownload);
        $this->assertStringContainsString($myrExport->uuid, $myrDownload);
        $this->assertStringNotContainsString($failedExport->uuid, $rowHtml);

        // Currency-safe totals and existing actions remain.
        $this->assertStringContainsString('LKR 12,450.00', $rowHtml);
        $this->assertStringContainsString('View', $rowHtml);
        $this->assertStringContainsString('Print', $rowHtml);
        $this->assertStringContainsString(
            route('settlements.suppliers.batches.show', $fixture['batch']),
            $rowHtml
        );
    }

    public function test_supplier_payments_pages_still_work(): void
    {
        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.payments'))
            ->assertOk()
            ->assertSee('id="adminSupplierSettlementPaymentsPage"', false)
            ->assertSee('Supplier-wise Payments')
            ->assertSee('id="supplierSettlementSupplierBreakdown"', false)
            ->assertSee('id="supplierSettlementPaymentFilters"', false)
            ->assertSee('Payment Date From')
            ->assertSee('Payment Date To')
            ->assertSee('All Suppliers')
            ->assertSee('Clear Filters')
            ->assertSee('Unverified reversals are not available from this UI')
            ->assertSee('No supplier payment records have been confirmed yet.')
            ->assertDontSee('Payment Summary')
            ->assertDontSee('id="supplierSettlementPaymentSummary"', false)
            ->assertDontSee('id="supplierSettlementPaymentBatchesTable"', false)
            ->assertDontSee('UI Preview — Payment Summary')
            ->assertDontSee('UI Preview — Supplier-wise Payments')
            ->assertDontSee('UI Preview — Payment Ledger')
            ->assertDontSee('UI preview')
            ->assertDontSee('Distinct supplier companies')
            ->assertDontSee('Not tracked')
            ->assertDontSee('Supplier Bank Accounts')
            ->assertDontSee('Confirm payment')
            ->assertDontSee('Reverse payment');
    }

    public function test_supplier_payments_list_only_recorded_payments_not_unpaid_batches(): void
    {
        $ledger = $this->seedPaymentLedgerFixture();
        $unpaidOnly = $this->seedSecondBatchAndSupplier([
            'admin' => $ledger['admin'],
            'currencyId' => $ledger['currencyId'],
            'marketId' => $ledger['marketId'],
        ]);

        $response = $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.payments'))
            ->assertOk()
            ->assertSee('id="supplierSettlementSupplierBreakdownTable"', false)
            ->assertSee('Supplier Company')
            ->assertSee('Alpha Supplies')
            ->assertSee('12,450.00')
            ->assertDontSee('Payment Summary');

        $html = $response->getContent();
        $breakdownStart = strpos($html, 'id="supplierSettlementSupplierBreakdownTable"');
        $this->assertNotFalse($breakdownStart);
        $breakdownHtml = substr($html, $breakdownStart, 12000);

        $this->assertStringContainsString('Supplier Company', $breakdownHtml);
        $this->assertStringContainsString('Alpha Supplies', $breakdownHtml);
        $this->assertStringContainsString('12,450.00', $breakdownHtml);
        // Unpaid generated batch invoices must not appear as supplier-wise payment rows.
        $this->assertStringNotContainsString($unpaidOnly['invoice']->invoice_number, $breakdownHtml);
        $this->assertStringNotContainsString($unpaidOnly['batch']->batch_number, $breakdownHtml);
        $this->assertStringNotContainsString('ORD-200200', $breakdownHtml);
    }

    public function test_supplier_payments_filter_by_supplier_and_clear_restores_list(): void
    {
        $ledger = $this->seedPaymentLedgerFixture();
        $alphaId = (int) $ledger['paidInvoice']->supplier_company_id;
        $betaId = (int) $ledger['reversedInvoice']->supplier_company_id;

        $filtered = $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.payments', ['supplier_company_id' => $alphaId]))
            ->assertOk()
            ->assertSee('id="supplierSettlementPaymentFilterForm"', false)
            ->assertSee('Supplier Company')
            ->assertSee('Alpha Supplies')
            ->assertDontSee('Payment Summary')
            ->assertDontSee('id="supplierSettlementPaymentSummary"', false);

        $filteredHtml = $filtered->getContent();
        $breakdownStart = strpos($filteredHtml, 'id="supplierSettlementSupplierBreakdownTable"');
        $this->assertNotFalse($breakdownStart);
        $breakdownHtml = substr($filteredHtml, $breakdownStart, 6000);
        $this->assertStringContainsString('Supplier Company', $breakdownHtml);
        $this->assertStringContainsString('Alpha Supplies', $breakdownHtml);
        $this->assertStringContainsString('12,450.00', $breakdownHtml);
        $this->assertStringNotContainsString('Beta Traders', $breakdownHtml);
        $this->assertStringNotContainsString('5,750.00', $breakdownHtml);

        $this->assertStringContainsString(
            'value="'.$alphaId.'"',
            $filteredHtml
        );
        $this->assertMatchesRegularExpression(
            '/id="supplierPaymentSupplierFilter"[\s\S]*?<option[^>]*value="'.$alphaId.'"[^>]*selected/i',
            $filteredHtml
        );

        $readService = app(AdminSupplierSettlementReadService::class);

        $alphaBreakdown = $readService->paginateSupplierPaymentBreakdown(20, null, $alphaId);
        $this->assertSame(1, $alphaBreakdown->total());
        $alphaBreakdownRow = $alphaBreakdown->getCollection()->first();
        $this->assertSame('Alpha Supplies', $alphaBreakdownRow['supplier_name']);
        $this->assertSame('Alpha Supplies', $alphaBreakdownRow['supplier_company_name']);
        $this->assertSame('LKR', $alphaBreakdownRow['currency']);
        $this->assertSame(1, $alphaBreakdownRow['payment_count']);
        $this->assertSame(12450.0, $alphaBreakdownRow['total_paid']);

        $betaBreakdown = $readService->paginateSupplierPaymentBreakdown(20, null, $betaId);
        $this->assertSame(1, $betaBreakdown->total());
        $this->assertSame(1, $betaBreakdown->getCollection()->first()['payment_count']);
        $this->assertSame(5750.0, $betaBreakdown->getCollection()->first()['total_paid']);

        $cleared = $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.payments'))
            ->assertOk()
            ->assertSee('Alpha Supplies')
            ->assertSee('Beta Traders')
            ->assertSee('12,450.00')
            ->assertSee('5,750.00');

        $this->assertStringContainsString(
            'id="supplierSettlementPaymentFilterClear"',
            $cleared->getContent()
        );
        $this->assertStringContainsString('Clear Filters', $cleared->getContent());

        $clearedBreakdown = $readService->paginateSupplierPaymentBreakdown();
        $this->assertSame(2, $clearedBreakdown->total());
        $this->assertSame(
            ['Alpha Supplies', 'Beta Traders'],
            $clearedBreakdown->getCollection()->pluck('supplier_company_name')->sort()->values()->all()
        );
    }

    public function test_supplier_payment_detail_shows_paid_amount_and_invoice_order_lines(): void
    {
        $ledger = $this->seedPaymentLedgerFixture();
        $payment = $ledger['payment'];

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.payments.show', $payment))
            ->assertOk()
            ->assertSee('id="adminSupplierSettlementPaymentDetailPage"', false)
            ->assertSee('id="supplierSettlementPaymentOrdersTable"', false)
            ->assertSee('id="supplierSettlementPaymentDetailSupplierCompanyHeading"', false)
            ->assertSee('id="supplierSettlementPaymentDetailSupplierCompany"', false)
            ->assertSee($payment->payment_number)
            ->assertSee('Supplier Company: Alpha Supplies')
            ->assertSee('Alpha Supplies')
            ->assertSee('ORD-100100')
            ->assertSee('Smart Watch Band')
            ->assertSee('Black')
            ->assertSee('12,450.00')
            ->assertSee('BNK-REF-77821')
            ->assertSee('LK / LKR')
            ->assertSee('Total paid for supplier batch')
            ->assertSee('Payments are stored at invoice level');
    }

    public function test_supplier_payments_report_company_names_use_live_name_with_snapshot_fallback(): void
    {
        $ledger = $this->seedPaymentLedgerFixture();
        $readService = app(AdminSupplierSettlementReadService::class);
        $payment = $ledger['payment']->load(['supplierCompany', 'invoice']);

        $this->assertSame('Alpha Supplies', $readService->displayPaymentSupplierCompanyName($payment));

        // Prefer live companies.name over a stale invoice snapshot.
        $ledger['paidInvoice']->forceFill([
            'supplier_company_name_snapshot' => 'Stale Snapshot Name',
        ])->save();
        $payment->unsetRelation('invoice');
        $payment->load(['supplierCompany', 'invoice']);
        $this->assertSame('Alpha Supplies', $readService->displayPaymentSupplierCompanyName($payment));

        // Missing live company relation falls back to invoice snapshot.
        $payment->setRelation('supplierCompany', null);
        $this->assertSame('Stale Snapshot Name', $readService->displayPaymentSupplierCompanyName($payment));

        $payment->setRelation('invoice', null);
        $this->assertSame('—', $readService->displayPaymentSupplierCompanyName($payment));

        $breakdown = $readService->paginateSupplierPaymentBreakdown();
        $alphaRow = $breakdown->getCollection()->firstWhere('supplier_company_id', $ledger['paidInvoice']->supplier_company_id);
        $this->assertNotNull($alphaRow);
        $this->assertSame('Alpha Supplies', $alphaRow['supplier_company_name']);
        $this->assertSame($alphaRow['supplier_company_name'], $alphaRow['supplier_name']);

        // Aggregated supplier-wise row also falls back to invoice snapshot when live name is blank.
        Company::query()->whereKey($ledger['paidInvoice']->supplier_company_id)->update(['name' => '']);
        $snapshotBreakdown = $readService->paginateSupplierPaymentBreakdown();
        $snapshotRow = $snapshotBreakdown->getCollection()->firstWhere(
            'supplier_company_id',
            $ledger['paidInvoice']->supplier_company_id
        );
        $this->assertNotNull($snapshotRow);
        $this->assertSame('Stale Snapshot Name', $snapshotRow['supplier_company_name']);
    }

    public function test_bank_accounts_and_exports_pages_render_empty_states_without_preview_data(): void
    {
        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.bank-accounts'))
            ->assertOk()
            ->assertSee('id="adminSupplierSettlementBankAccountsPage"', false)
            ->assertSee('No settlement account designations found')
            ->assertSee('No company bank accounts found')
            ->assertSee('company_bank_accounts')
            ->assertDontSee('UI Preview — Designations')
            ->assertDontSee('Sample Bank')
            ->assertDontSee('UI preview');

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.bank-exports'))
            ->assertOk()
            ->assertSee('id="adminSupplierSettlementBankExportsPage"', false)
            ->assertSee('No bank exports found')
            ->assertDontSee('UI Preview — Bank Exports')
            ->assertDontSee('supplier-settlement-lk-20261012-v1.xlsx')
            ->assertDontSee('UI preview');
    }

    public function test_payment_summary_is_absent_and_supplier_wise_is_default(): void
    {
        $fixture = $this->seedPaymentLedgerFixture();

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.payments'))
            ->assertOk()
            ->assertSee('id="supplierSettlementSupplierBreakdown"', false)
            ->assertSee('Supplier-wise Payments')
            ->assertSee('Alpha Supplies')
            ->assertSee('Beta Traders')
            ->assertSee('LKR')
            ->assertSee('12,450.00')
            ->assertSee('5,750.00')
            ->assertDontSee('Payment Summary')
            ->assertDontSee('id="supplierSettlementPaymentSummary"', false)
            ->assertDontSee('Distinct supplier companies')
            ->assertDontSee('All confirmed supplier payment ledger records (not batch-scoped)')
            ->assertDontSee('UI Preview — Payment Ledger');

        // Service-level ledger summary remains available for outstanding checks elsewhere.
        $summary = app(AdminSupplierSettlementReadService::class)
            ->buildPaymentLedgerSummary();

        $this->assertSame(3, $summary['payment_record_count']);
        $this->assertSame(2, $summary['distinct_supplier_count']);
        $this->assertNull($summary['selected_supplier_company_name']);
        $this->assertSame('Not tracked', $summary['deductions']);
        $this->assertSame('Not tracked', $summary['adjustments']);
        $this->assertCount(1, $summary['by_currency']);
        $this->assertSame('LKR', $summary['by_currency'][0]['currency']);
        $this->assertSame(18200.0, $summary['by_currency'][0]['total_payment_amount']);
        $this->assertSame(12450.0, $summary['by_currency'][0]['net_paid_amount']);
        // Paid Alpha (12450) excluded; reversed Beta restored to UNPAID (5750).
        $this->assertSame(5750.0, $summary['by_currency'][0]['outstanding_amount']);
        $this->assertSame(2, $summary['by_currency'][0]['distinct_supplier_count']);
    }

    public function test_payment_summary_is_reversal_aware_and_ignores_ready_exports(): void
    {
        $fixture = $this->seedPaymentLedgerFixture();
        $this->seedReadyExport($fixture['batch'], $fixture['currencyId'], withFile: true);

        $summary = app(AdminSupplierSettlementReadService::class)
            ->buildPaymentLedgerSummary();

        // PAYMENT 12450 + PAYMENT 5750 = 18200; REVERSAL 5750 subtracted for net.
        $this->assertSame(18200.0, $summary['by_currency'][0]['total_payment_amount']);
        $this->assertSame(12450.0, $summary['by_currency'][0]['net_paid_amount']);
        $this->assertSame(5750.0, $summary['by_currency'][0]['outstanding_amount']);
        $this->assertSame(3, $summary['payment_record_count']);
    }

    public function test_payment_summary_outstanding_follows_invoice_liability_lifecycle(): void
    {
        $fixture = $this->seedPaymentLedgerFixture();
        $admin = $fixture['admin'];
        $currencyId = $fixture['currencyId'];
        $marketId = $fixture['marketId'];
        $readService = app(AdminSupplierSettlementReadService::class);

        // 1) Unpaid eligible invoice contributes by currency; paid does not; reversed restores.
        $baseline = $readService->buildPaymentLedgerSummary();
        $this->assertSame(5750.0, $baseline['by_currency'][0]['outstanding_amount']);
        $this->assertSame(
            SupplierSettlementInvoice::PAYMENT_STATUS_PAID,
            $fixture['paidInvoice']->payment_status
        );
        $this->assertSame(
            SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            $fixture['reversedInvoice']->payment_status
        );
        $this->assertNull($fixture['reversedInvoice']->effective_payment_id);

        $unpaidOnlySupplier = Company::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Gamma Goods',
        ]);
        SupplierSettlementInvoice::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_number' => 'SSI-LK-20261012-0003',
            'batch_id' => $fixture['batch']->id,
            'supplier_company_id' => $unpaidOnlySupplier->id,
            'supplier_company_name_snapshot' => 'Gamma Goods',
            'currency_id' => $currencyId,
            'currency_code_snapshot' => 'LKR',
            'payable_total' => '300.00',
            'payment_status' => SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            'instruction_status' => SupplierSettlementInvoice::INSTRUCTION_STATUS_ACTIVE,
            'issued_at' => now(),
        ]);

        $withUnpaid = $readService->buildPaymentLedgerSummary();
        $this->assertSame(6050.0, $withUnpaid['by_currency'][0]['outstanding_amount']);

        // 2) READY and superseded exports do not change outstanding.
        $this->seedReadyExport($fixture['batch'], $currencyId, withFile: true, attemptNumber: 1);
        $this->seedReadyExport(
            $fixture['batch'],
            $currencyId,
            withFile: true,
            status: SupplierSettlementBankExport::STATUS_SUPERSEDED,
            supersededAt: now(),
            attemptNumber: 2,
        );
        $afterExports = $readService->buildPaymentLedgerSummary();
        $this->assertSame(6050.0, $afterExports['by_currency'][0]['outstanding_amount']);
        $this->assertSame(18200.0, $afterExports['by_currency'][0]['total_payment_amount']);
        $this->assertSame(12450.0, $afterExports['by_currency'][0]['net_paid_amount']);

        // 3) CLOSED batch does not remove outstanding liabilities.
        $fixture['batch']->forceFill([
            'status' => SupplierSettlementBatch::STATUS_CLOSED,
            'closed_at' => now(),
            'closed_by' => $admin->id,
        ])->save();
        $afterClosed = $readService->buildPaymentLedgerSummary();
        $this->assertSame(6050.0, $afterClosed['by_currency'][0]['outstanding_amount']);

        // 4) Voided invoices (instruction_status / voided_at) are excluded.
        $voidedByStatus = SupplierSettlementInvoice::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_number' => 'SSI-LK-20261012-0004',
            'batch_id' => $fixture['batch']->id,
            'supplier_company_id' => $unpaidOnlySupplier->id,
            'supplier_company_name_snapshot' => 'Gamma Goods',
            'currency_id' => $currencyId,
            'currency_code_snapshot' => 'LKR',
            'payable_total' => '900.00',
            'payment_status' => SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            'instruction_status' => SupplierSettlementInvoice::INSTRUCTION_STATUS_VOIDED,
            'issued_at' => now(),
            'voided_by' => $admin->id,
            'voided_at' => now(),
            'void_reason' => 'Invoice liability cancelled',
        ]);
        $voidedByTimestampOnly = SupplierSettlementInvoice::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_number' => 'SSI-LK-20261012-0005',
            'batch_id' => $fixture['batch']->id,
            'supplier_company_id' => $unpaidOnlySupplier->id,
            'supplier_company_name_snapshot' => 'Gamma Goods',
            'currency_id' => $currencyId,
            'currency_code_snapshot' => 'LKR',
            'payable_total' => '400.00',
            'payment_status' => SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            'instruction_status' => SupplierSettlementInvoice::INSTRUCTION_STATUS_ACTIVE,
            'issued_at' => now(),
            'voided_at' => now(),
            'voided_by' => $admin->id,
            'void_reason' => 'Void timestamp set',
        ]);

        $afterVoids = $readService->buildPaymentLedgerSummary();
        $this->assertSame(6050.0, $afterVoids['by_currency'][0]['outstanding_amount']);
        $this->assertNotNull($voidedByStatus->voided_at);
        $this->assertNotNull($voidedByTimestampOnly->voided_at);

        // 5) Currency grouping remains separate; returned references never contribute.
        $myrCurrencyId = (int) DB::table('currencies')->insertGetId(['code' => 'MYR']);
        $myrSupplier = Company::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'MYR Supplies',
        ]);
        $myrBatch = SupplierSettlementBatch::query()->create([
            'uuid' => UuidService::generate(),
            'batch_number' => 'SSB-MY-20261012-02',
            'market_id' => $marketId,
            'market_code_snapshot' => 'LK',
            'timezone_snapshot' => 'Asia/Colombo',
            'settlement_date' => '2026-10-12',
            'kind' => SupplierSettlementBatch::KIND_DAILY,
            'sequence' => 2,
            'status' => SupplierSettlementBatch::STATUS_LOCKED,
            'generation_source' => SupplierSettlementBatch::GENERATION_SOURCE_MANUAL,
            'generated_by' => $admin->id,
            'generated_at' => now(),
        ]);
        SupplierSettlementInvoice::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_number' => 'SSI-MY-20261012-0009',
            'batch_id' => $myrBatch->id,
            'supplier_company_id' => $myrSupplier->id,
            'supplier_company_name_snapshot' => 'MYR Supplies',
            'currency_id' => $myrCurrencyId,
            'currency_code_snapshot' => 'MYR',
            'payable_total' => '820.00',
            'payment_status' => SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            'instruction_status' => SupplierSettlementInvoice::INSTRUCTION_STATUS_ACTIVE,
            'issued_at' => now(),
        ]);
        SupplierSettlementReturnedReference::query()->create([
            'uuid' => UuidService::generate(),
            'batch_id' => $fixture['batch']->id,
            'supplier_company_id' => $unpaidOnlySupplier->id,
            'currency_id' => $currencyId,
            'currency_code_snapshot' => 'LKR',
            'order_id' => 9901,
            'order_item_id' => 9902,
            'order_number_snapshot' => 'ORD-RET-1',
            'order_status_snapshot' => 'RETURNED',
            'supplier_user_id' => $admin->id,
            'product_id' => 9,
            'product_variant_id' => 9,
            'product_name_snapshot' => 'Returned Item',
            'variant_name_snapshot' => 'N/A',
            'quantity' => 1,
            'unit_cost' => '999.00',
            'display_payable' => '999.00',
            'returned_at_business_date' => '2026-10-12',
            'source' => SupplierSettlementReturnedReference::SOURCE_PRE_LOCK,
        ]);

        $multiCurrency = $readService->buildPaymentLedgerSummary();
        $this->assertSame(
            [
                ['currency' => 'LKR', 'outstanding' => 6050.0],
                ['currency' => 'MYR', 'outstanding' => 820.0],
            ],
            collect($multiCurrency['by_currency'])
                ->map(static fn (array $row): array => [
                    'currency' => $row['currency'],
                    'outstanding' => $row['outstanding_amount'],
                ])
                ->values()
                ->all()
        );
        $this->assertSame(18200.0, $multiCurrency['by_currency'][0]['total_payment_amount']);
        $this->assertSame(12450.0, $multiCurrency['by_currency'][0]['net_paid_amount']);
        $this->assertSame(2, $multiCurrency['distinct_supplier_count']);
        $this->assertSame(3, $multiCurrency['payment_record_count']);

        // Supplier Payments page no longer surfaces outstanding summary figures.
        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.payments'))
            ->assertOk()
            ->assertDontSee('Payment Summary')
            ->assertDontSee('id="supplierSettlementPaymentSummary"', false)
            ->assertDontSee('6,050.00')
            ->assertDontSee('6,870.00');

        // Supplier-wise ledger groups remain intact; unpaid-only invoices stay out of the breakdown.
        $breakdown = $readService->paginateSupplierPaymentBreakdown();
        $this->assertSame(2, $breakdown->total());
        $this->assertSame(1, $breakdown->getCollection()->where('supplier_name', 'Alpha Supplies')->count());
        $this->assertSame(1, $breakdown->getCollection()->where('supplier_name', 'Beta Traders')->count());
        $this->assertSame(0, $breakdown->getCollection()->where('supplier_name', 'Gamma Goods')->count());
        $this->assertSame(0, $breakdown->getCollection()->where('supplier_name', 'MYR Supplies')->count());

        $export = $this->seedReadyExport($fixture['batch'], $currencyId, withFile: true, attemptNumber: 3);
        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.bank-exports.show', $export))
            ->assertOk()
            ->assertSee($fixture['batch']->batch_number);
    }

    public function test_supplier_breakdown_avoids_duplicate_counts_and_shows_empty_state(): void
    {
        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.payments'))
            ->assertOk()
            ->assertSee('id="supplierSettlementSupplierBreakdownEmpty"', false)
            ->assertSee('No supplier payment records have been confirmed yet.');

        $fixture = $this->seedPaymentLedgerFixture();

        // Extra invoice line must not create duplicate supplier rows.
        SupplierSettlementInvoiceLine::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_id' => $fixture['paidInvoice']->id,
            'settlement_date' => '2026-10-12',
            'order_id' => 1002,
            'order_item_id' => 2002,
            'order_number_snapshot' => 'ORD-100101',
            'order_status_snapshot' => 'DELIVERED',
            'supplier_user_id' => $fixture['admin']->id,
            'shipment_id' => 3,
            'tracking_number_snapshot' => 'TRK-3',
            'courier_service_id' => 1,
            'courier_receipt_import_id' => 1,
            'courier_receipt_import_row_id' => 3,
            'product_id' => 1,
            'product_variant_id' => 1,
            'product_name_snapshot' => 'Extra Line',
            'variant_name_snapshot' => 'Blue',
            'quantity' => 1,
            'unit_cost' => '100.00',
            'line_payable' => '100.00',
            'currency_id' => $fixture['currencyId'],
            'currency_code_snapshot' => 'LKR',
            'line_payment_status' => SupplierSettlementInvoiceLine::LINE_PAYMENT_STATUS_UNPAID,
        ]);

        $breakdown = app(AdminSupplierSettlementReadService::class)
            ->paginateSupplierPaymentBreakdown();

        $this->assertSame(2, $breakdown->total());
        $this->assertSame(1, $breakdown->getCollection()->where('supplier_company_name', 'Alpha Supplies')->count());
        $this->assertSame(1, $breakdown->getCollection()->where('supplier_company_name', 'Beta Traders')->count());
        $this->assertSame(1, $breakdown->getCollection()->where('supplier_name', 'Alpha Supplies')->count());
        $this->assertSame(1, $breakdown->getCollection()->where('supplier_name', 'Beta Traders')->count());
        $this->assertSame(1, $breakdown->getCollection()->firstWhere('supplier_company_name', 'Alpha Supplies')['payment_count']);
        $this->assertSame(12450.0, $breakdown->getCollection()->firstWhere('supplier_company_name', 'Alpha Supplies')['total_paid']);
        $this->assertSame(1, $breakdown->getCollection()->firstWhere('supplier_company_name', 'Beta Traders')['payment_count']);
        $this->assertSame(5750.0, $breakdown->getCollection()->firstWhere('supplier_company_name', 'Beta Traders')['total_paid']);

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.payments'))
            ->assertOk()
            ->assertSee('Supplier Company')
            ->assertSee('Number of recorded payments')
            ->assertSee('Total Paid')
            ->assertSee('Alpha Supplies')
            ->assertSee('Beta Traders')
            ->assertSee('12,450.00')
            ->assertSee('5,750.00')
            ->assertSee('id="supplierSettlementSupplierBreakdownPagination"', false);
    }

    public function test_supplier_breakdown_aggregates_payments_and_keeps_currencies_separate(): void
    {
        $fixture = $this->seedPaymentLedgerFixture();
        $readService = app(AdminSupplierSettlementReadService::class);
        $admin = $fixture['admin'];
        $lkrCurrencyId = $fixture['currencyId'];
        $myrCurrencyId = (int) DB::table('currencies')->insertGetId(['code' => 'MYR']);

        $multiPaySupplier = Company::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Delta Multi',
        ]);

        foreach ([['amount' => '100.00', 'currency' => 'LKR', 'currencyId' => $lkrCurrencyId], ['amount' => '250.00', 'currency' => 'LKR', 'currencyId' => $lkrCurrencyId]] as $index => $paymentSpec) {
            $invoice = SupplierSettlementInvoice::query()->create([
                'uuid' => UuidService::generate(),
                'invoice_number' => 'SSI-LK-20261012-DELTA-'.$index,
                'batch_id' => $fixture['batch']->id,
                'supplier_company_id' => $multiPaySupplier->id,
                'supplier_company_name_snapshot' => 'Delta Multi',
                'currency_id' => $paymentSpec['currencyId'],
                'currency_code_snapshot' => $paymentSpec['currency'],
                'payable_total' => $paymentSpec['amount'],
                'payment_status' => SupplierSettlementInvoice::PAYMENT_STATUS_PAID,
                'instruction_status' => SupplierSettlementInvoice::INSTRUCTION_STATUS_PAID,
                'issued_at' => now(),
            ]);
            $payment = SupplierPayment::query()->create([
                'uuid' => UuidService::generate(),
                'payment_number' => 'SP-LK-20261012-DELTA-'.$index,
                'entry_type' => SupplierPayment::ENTRY_TYPE_PAYMENT,
                'invoice_id' => $invoice->id,
                'supplier_company_id' => $multiPaySupplier->id,
                'currency_id' => $paymentSpec['currencyId'],
                'currency_code_snapshot' => $paymentSpec['currency'],
                'amount' => $paymentSpec['amount'],
                'bank_reference' => 'BNK-DELTA-'.$index,
                'confirmed_by' => $admin->id,
                'confirmed_at' => now()->subMinutes($index + 1),
                'idempotency_key' => 'pay-delta-'.$index,
            ]);
            $invoice->forceFill(['effective_payment_id' => $payment->id])->save();
        }

        $myrInvoice = SupplierSettlementInvoice::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_number' => 'SSI-MY-20261012-DELTA-1',
            'batch_id' => $fixture['batch']->id,
            'supplier_company_id' => $multiPaySupplier->id,
            'supplier_company_name_snapshot' => 'Delta Multi',
            'currency_id' => $myrCurrencyId,
            'currency_code_snapshot' => 'MYR',
            'payable_total' => '88.00',
            'payment_status' => SupplierSettlementInvoice::PAYMENT_STATUS_PAID,
            'instruction_status' => SupplierSettlementInvoice::INSTRUCTION_STATUS_PAID,
            'issued_at' => now(),
        ]);
        $myrPayment = SupplierPayment::query()->create([
            'uuid' => UuidService::generate(),
            'payment_number' => 'SP-MY-20261012-DELTA-1',
            'entry_type' => SupplierPayment::ENTRY_TYPE_PAYMENT,
            'invoice_id' => $myrInvoice->id,
            'supplier_company_id' => $multiPaySupplier->id,
            'currency_id' => $myrCurrencyId,
            'currency_code_snapshot' => 'MYR',
            'amount' => '88.00',
            'bank_reference' => 'BNK-DELTA-MYR',
            'confirmed_by' => $admin->id,
            'confirmed_at' => now(),
            'idempotency_key' => 'pay-delta-myr-1',
        ]);
        $myrInvoice->forceFill(['effective_payment_id' => $myrPayment->id])->save();

        // Unpaid invoice must not create a supplier-wise row or inflate totals.
        SupplierSettlementInvoice::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_number' => 'SSI-LK-20261012-DELTA-UNPAID',
            'batch_id' => $fixture['batch']->id,
            'supplier_company_id' => $multiPaySupplier->id,
            'supplier_company_name_snapshot' => 'Delta Multi',
            'currency_id' => $lkrCurrencyId,
            'currency_code_snapshot' => 'LKR',
            'payable_total' => '9999.00',
            'payment_status' => SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            'instruction_status' => SupplierSettlementInvoice::INSTRUCTION_STATUS_ACTIVE,
            'issued_at' => now(),
        ]);

        $breakdown = $readService->paginateSupplierPaymentBreakdown();
        $deltaRows = $breakdown->getCollection()
            ->where('supplier_company_id', $multiPaySupplier->id)
            ->values();

        $this->assertSame(2, $deltaRows->count());
        $lkrRow = $deltaRows->firstWhere('currency', 'LKR');
        $myrRow = $deltaRows->firstWhere('currency', 'MYR');
        $this->assertNotNull($lkrRow);
        $this->assertNotNull($myrRow);
        $this->assertSame(2, $lkrRow['payment_count']);
        $this->assertSame(350.0, $lkrRow['total_paid']);
        $this->assertSame(1, $myrRow['payment_count']);
        $this->assertSame(88.0, $myrRow['total_paid']);
        $this->assertNotSame(438.0, $lkrRow['total_paid']);
        $this->assertNotEmpty($lkrRow['primary_payment_uuid']);
        $this->assertNotEmpty($myrRow['primary_payment_uuid']);

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.payments'))
            ->assertOk()
            ->assertSee('Delta Multi')
            ->assertSee('350.00')
            ->assertSee('88.00')
            ->assertDontSee('10,437.00');
    }

    public function test_supplier_breakdown_paginates_with_stable_order_and_full_ledger_summary(): void
    {
        $fixture = $this->seedPaymentLedgerFixture();
        $readService = app(AdminSupplierSettlementReadService::class);

        // Same supplier + currency across three payments — one aggregated supplier-wise row.
        $sharedSupplier = Company::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Zeta Shared',
        ]);
        foreach (['SSI-LK-20261012-0100-B', 'SSI-LK-20261012-0100', 'SSI-LK-20261012-0100-A'] as $index => $invoiceNumber) {
            $invoice = SupplierSettlementInvoice::query()->create([
                'uuid' => UuidService::generate(),
                'invoice_number' => $invoiceNumber,
                'batch_id' => $fixture['batch']->id,
                'supplier_company_id' => $sharedSupplier->id,
                'supplier_company_name_snapshot' => 'Zeta Shared',
                'currency_id' => $fixture['currencyId'],
                'currency_code_snapshot' => 'LKR',
                'payable_total' => '100.00',
                'payment_status' => SupplierSettlementInvoice::PAYMENT_STATUS_PAID,
                'instruction_status' => SupplierSettlementInvoice::INSTRUCTION_STATUS_PAID,
                'issued_at' => now(),
            ]);
            $payment = SupplierPayment::query()->create([
                'uuid' => UuidService::generate(),
                'payment_number' => 'SP-LK-20261012-9'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT),
                'entry_type' => SupplierPayment::ENTRY_TYPE_PAYMENT,
                'invoice_id' => $invoice->id,
                'supplier_company_id' => $sharedSupplier->id,
                'currency_id' => $fixture['currencyId'],
                'currency_code_snapshot' => 'LKR',
                'amount' => '100.00',
                'bank_reference' => 'BNK-TIE-'.$index,
                'confirmed_by' => $fixture['admin']->id,
                'confirmed_at' => now()->subMinutes(10 - $index),
                'idempotency_key' => 'pay-tie-'.$index,
            ]);
            $invoice->forceFill(['effective_payment_id' => $payment->id])->save();
        }

        $offPageSupplier = Company::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Omega Offpage',
        ]);
        $offPageInvoice = SupplierSettlementInvoice::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_number' => 'SSI-LK-20261012-0999',
            'batch_id' => $fixture['batch']->id,
            'supplier_company_id' => $offPageSupplier->id,
            'supplier_company_name_snapshot' => 'Omega Offpage',
            'currency_id' => $fixture['currencyId'],
            'currency_code_snapshot' => 'LKR',
            'payable_total' => '250.00',
            'payment_status' => SupplierSettlementInvoice::PAYMENT_STATUS_PAID,
            'instruction_status' => SupplierSettlementInvoice::INSTRUCTION_STATUS_PAID,
            'issued_at' => now(),
        ]);
        $offPagePayment = SupplierPayment::query()->create([
            'uuid' => UuidService::generate(),
            'payment_number' => 'SP-LK-20261012-0999',
            'entry_type' => SupplierPayment::ENTRY_TYPE_PAYMENT,
            'invoice_id' => $offPageInvoice->id,
            'supplier_company_id' => $offPageSupplier->id,
            'currency_id' => $fixture['currencyId'],
            'currency_code_snapshot' => 'LKR',
            'amount' => '250.00',
            'bank_reference' => 'BNK-OFF-1',
            'confirmed_by' => $fixture['admin']->id,
            'confirmed_at' => now(),
            'idempotency_key' => 'pay-offpage-1',
        ]);
        $offPageInvoice->forceFill(['effective_payment_id' => $offPagePayment->id])->save();

        $page1 = $readService->paginateSupplierPaymentBreakdown(2, 1);
        $page2 = $readService->paginateSupplierPaymentBreakdown(2, 2);

        $this->assertSame(2, $page1->perPage());
        $this->assertSame(2, $page1->count());
        $this->assertSame(4, $page1->total());

        $page1Names = $page1->getCollection()->pluck('supplier_company_name')->all();
        $page2Names = $page2->getCollection()->pluck('supplier_company_name')->all();
        $allNames = array_merge($page1Names, $page2Names);

        // Stable sort: supplier company name, currency, supplier_company_id.
        $this->assertSame(
            ['Alpha Supplies', 'Beta Traders', 'Omega Offpage', 'Zeta Shared'],
            $allNames
        );

        $zetaRow = $page2->getCollection()->firstWhere('supplier_company_name', 'Zeta Shared');
        $this->assertNotNull($zetaRow);
        $this->assertSame(3, $zetaRow['payment_count']);
        $this->assertSame(300.0, $zetaRow['total_paid']);
        $this->assertSame('LKR', $zetaRow['currency']);

        $summaryFromPage1Context = $readService->buildPaymentLedgerSummary();
        $summaryFromPage2Context = $readService->buildPaymentLedgerSummary();
        $this->assertSame($summaryFromPage1Context, $summaryFromPage2Context);
        $this->assertSame(7, $summaryFromPage1Context['payment_record_count']); // 3 original + 3 ties + 1 off-page
        $this->assertSame(4, $summaryFromPage1Context['distinct_supplier_count']);
        $this->assertSame(18750.0, $summaryFromPage1Context['by_currency'][0]['total_payment_amount']);
        $this->assertSame(13000.0, $summaryFromPage1Context['by_currency'][0]['net_paid_amount']); // 18750 - 5750 reversal
        // Outstanding still only the reversed Beta invoice (5750); paid rows excluded.
        $this->assertSame(5750.0, $summaryFromPage1Context['by_currency'][0]['outstanding_amount']);
        $this->assertSame('Not tracked', $summaryFromPage1Context['deductions']);
        $this->assertSame('Not tracked', $summaryFromPage1Context['adjustments']);

        // Off-page supplier totals remain in the full ledger summary.
        $this->assertSame(['Alpha Supplies', 'Beta Traders'], $page1Names);
        $this->assertNotContains('Omega Offpage', $page1Names);
        $this->assertContains('Omega Offpage', $page2Names);

        // Paginator uses a dedicated page name so it does not collide with Payment Ledger `page`.
        $this->assertStringContainsString('breakdown_page=', $page1->url(2));

        // Seed past the default page size (20) so HTTP pagination links render.
        for ($i = 1; $i <= 17; $i++) {
            $supplier = Company::query()->create([
                'uuid' => UuidService::generate(),
                'name' => 'Pager Supplier '.str_pad((string) $i, 2, '0', STR_PAD_LEFT),
            ]);
            $invoice = SupplierSettlementInvoice::query()->create([
                'uuid' => UuidService::generate(),
                'invoice_number' => 'SSI-LK-20261012-2'.str_pad((string) $i, 3, '0', STR_PAD_LEFT),
                'batch_id' => $fixture['batch']->id,
                'supplier_company_id' => $supplier->id,
                'supplier_company_name_snapshot' => $supplier->name,
                'currency_id' => $fixture['currencyId'],
                'currency_code_snapshot' => 'LKR',
                'payable_total' => '10.00',
                'payment_status' => SupplierSettlementInvoice::PAYMENT_STATUS_PAID,
                'instruction_status' => SupplierSettlementInvoice::INSTRUCTION_STATUS_PAID,
                'issued_at' => now(),
            ]);
            $payment = SupplierPayment::query()->create([
                'uuid' => UuidService::generate(),
                'payment_number' => 'SP-LK-20261012-8'.str_pad((string) $i, 3, '0', STR_PAD_LEFT),
                'entry_type' => SupplierPayment::ENTRY_TYPE_PAYMENT,
                'invoice_id' => $invoice->id,
                'supplier_company_id' => $supplier->id,
                'currency_id' => $fixture['currencyId'],
                'currency_code_snapshot' => 'LKR',
                'amount' => '10.00',
                'bank_reference' => 'BNK-PAGE-'.$i,
                'confirmed_by' => $fixture['admin']->id,
                'confirmed_at' => now()->subSeconds($i),
                'idempotency_key' => 'pay-page-'.$i,
            ]);
            $invoice->forceFill(['effective_payment_id' => $payment->id])->save();
        }

        $defaultPaged = $readService->paginateSupplierPaymentBreakdown();
        $this->assertSame(20, $defaultPaged->perPage());
        $this->assertSame(20, $defaultPaged->count());
        $this->assertGreaterThan(20, $defaultPaged->total());

        $summaryAfterExtraRows = $readService->buildPaymentLedgerSummary();
        $this->assertGreaterThan(0, $summaryAfterExtraRows['payment_record_count']);

        $httpPage1 = $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.payments', ['breakdown_page' => 1]))
            ->assertOk()
            ->assertDontSee('Payment Summary')
            ->assertDontSee('id="supplierSettlementPaymentSummary"', false)
            ->assertSee('Supplier-wise Payments')
            ->assertSee('Alpha Supplies')
            ->assertSee('Number of recorded payments')
            ->assertSee('Total Paid')
            ->assertSee('id="supplierSettlementSupplierBreakdownPagination"', false);

        $this->assertStringContainsString('breakdown_page=', $httpPage1->getContent());

        $httpPage2 = $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.payments', [
                'breakdown_page' => 2,
                'supplier_company_id' => '',
            ]))
            ->assertOk()
            ->assertSee('Supplier-wise Payments')
            ->assertDontSee('Payment Summary');

        $page2Html = $httpPage2->getContent();
        $breakdownTableStart = strpos($page2Html, 'id="supplierSettlementSupplierBreakdownTable"');
        $this->assertNotFalse($breakdownTableStart);
        $breakdownSlice = substr($page2Html, $breakdownTableStart, 8000);
        $this->assertStringNotContainsString('Alpha Supplies', $breakdownSlice);

        $export = $this->seedReadyExport($fixture['batch'], $fixture['currencyId'], withFile: true, attemptNumber: 4);
        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.bank-exports.show', $export))
            ->assertOk()
            ->assertSee($fixture['batch']->batch_number);

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches.show', $fixture['batch']))
            ->assertOk()
            ->assertSee($fixture['batch']->batch_number);
    }

    public function test_supplier_payments_date_filters_and_combined_filters(): void
    {
        $ledger = $this->seedPaymentLedgerFixture();
        $readService = app(AdminSupplierSettlementReadService::class);
        $alphaId = (int) $ledger['paidInvoice']->supplier_company_id;
        $betaId = (int) $ledger['reversedInvoice']->supplier_company_id;

        $timezone = (string) config('app.timezone', 'UTC');
        $beforeBeta = now($timezone)->subDays(2)->toDateString();
        $afterAlpha = now($timezone)->addDay()->toDateString();

        // Pin explicit confirmed_at dates so from/to filters are deterministic.
        $ledger['payment']->forceFill([
            'confirmed_at' => now($timezone)->setTime(10, 15, 0),
        ])->save();
        SupplierPayment::query()
            ->where('payment_number', 'SP-LK-20261012-0002')
            ->update([
                'confirmed_at' => now($timezone)->subDay()->setTime(18, 45, 0),
            ]);

        $alphaDay = now($timezone)->toDateString();
        $betaDay = now($timezone)->subDay()->toDateString();

        $fromOnly = $readService->paginateSupplierPaymentBreakdown(
            20,
            null,
            null,
            $alphaDay,
            null,
        );
        $this->assertSame(1, $fromOnly->total());
        $this->assertSame('Alpha Supplies', $fromOnly->getCollection()->first()['supplier_company_name']);
        $this->assertSame(12450.0, $fromOnly->getCollection()->first()['total_paid']);

        // To-date includes payments throughout the selected end date (evening included).
        $toOnly = $readService->paginateSupplierPaymentBreakdown(
            20,
            null,
            null,
            null,
            $betaDay,
        );
        $this->assertSame(1, $toOnly->total());
        $this->assertSame('Beta Traders', $toOnly->getCollection()->first()['supplier_company_name']);
        $this->assertSame(5750.0, $toOnly->getCollection()->first()['total_paid']);

        $rangeBoth = $readService->paginateSupplierPaymentBreakdown(
            20,
            null,
            null,
            $betaDay,
            $alphaDay,
        );
        $this->assertSame(2, $rangeBoth->total());

        $emptyRange = $readService->paginateSupplierPaymentBreakdown(
            20,
            null,
            null,
            $beforeBeta,
            $beforeBeta,
        );
        $this->assertSame(0, $emptyRange->total());

        $combined = $readService->paginateSupplierPaymentBreakdown(
            20,
            null,
            $alphaId,
            $alphaDay,
            $alphaDay,
        );
        $this->assertSame(1, $combined->total());
        $this->assertSame(12450.0, $combined->getCollection()->first()['total_paid']);
        $this->assertSame(1, $combined->getCollection()->first()['payment_count']);

        $combinedMiss = $readService->paginateSupplierPaymentBreakdown(
            20,
            null,
            $betaId,
            $alphaDay,
            $alphaDay,
        );
        $this->assertSame(0, $combinedMiss->total());

        $invalid = $readService->resolveSupplierPaymentReportFilters(null, $alphaDay, $betaDay);
        $this->assertTrue($invalid['date_range_invalid']);
        $invalidBreakdown = $readService->paginateSupplierPaymentBreakdown(
            20,
            null,
            null,
            $invalid['payment_date_from'],
            $invalid['payment_date_to'],
            true,
        );
        $this->assertSame(0, $invalidBreakdown->total());

        $badFormat = $readService->resolveSupplierPaymentReportFilters(null, 'not-a-date', 'also-bad');
        $this->assertNull($badFormat['payment_date_from']);
        $this->assertNull($badFormat['payment_date_to']);
        $this->assertFalse($badFormat['date_range_invalid']);

        $httpFrom = $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.payments', [
                'payment_date_from' => $alphaDay,
            ]))
            ->assertOk()
            ->assertSee('id="supplierSettlementSupplierBreakdownTable"', false)
            ->assertDontSee('Payment Summary');

        $fromHtml = $httpFrom->getContent();
        $this->assertMatchesRegularExpression(
            '/id="supplierPaymentDateFromFilter"[^>]*value="'.preg_quote($alphaDay, '/').'"/',
            $fromHtml
        );
        $fromTable = $this->supplierBreakdownTableHtml($fromHtml);
        $this->assertStringContainsString('Alpha Supplies', $fromTable);
        $this->assertStringContainsString('12,450.00', $fromTable);
        $this->assertStringNotContainsString('Beta Traders', $fromTable);

        $httpTo = $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.payments', [
                'payment_date_to' => $betaDay,
            ]))
            ->assertOk();
        $toTable = $this->supplierBreakdownTableHtml($httpTo->getContent());
        $this->assertStringContainsString('Beta Traders', $toTable);
        $this->assertStringContainsString('5,750.00', $toTable);
        $this->assertStringNotContainsString('Alpha Supplies', $toTable);

        $httpCombined = $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.payments', [
                'supplier_company_id' => $alphaId,
                'payment_date_from' => $alphaDay,
                'payment_date_to' => $alphaDay,
            ]))
            ->assertOk();
        $combinedTable = $this->supplierBreakdownTableHtml($httpCombined->getContent());
        $this->assertStringContainsString('Alpha Supplies', $combinedTable);
        $this->assertStringContainsString('12,450.00', $combinedTable);
        $this->assertStringNotContainsString('Beta Traders', $combinedTable);

        $cleared = $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.payments'))
            ->assertOk();
        $clearedTable = $this->supplierBreakdownTableHtml($cleared->getContent());
        $this->assertStringContainsString('Alpha Supplies', $clearedTable);
        $this->assertStringContainsString('Beta Traders', $clearedTable);
        $this->assertStringContainsString('Clear Filters', $cleared->getContent());

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.payments', [
                'payment_date_from' => $afterAlpha,
                'payment_date_to' => $betaDay,
            ]))
            ->assertOk()
            ->assertSee('id="supplierSettlementPaymentDateRangeInvalid"', false)
            ->assertSee('No recorded payments match the selected filters.')
            ->assertDontSee('id="supplierSettlementSupplierBreakdownTable"', false);

        // REVERSAL rows and unpaid invoices remain excluded under date filters.
        $this->assertSame(
            0,
            $readService->paginateSupplierPaymentBreakdown(20, null, $betaId, $alphaDay, $alphaDay)->total()
        );
        SupplierSettlementInvoice::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_number' => 'SSI-LK-20261012-UNPAID-FILTER',
            'batch_id' => $ledger['batch']->id,
            'supplier_company_id' => $alphaId,
            'supplier_company_name_snapshot' => 'Alpha Supplies',
            'currency_id' => $ledger['currencyId'],
            'currency_code_snapshot' => 'LKR',
            'payable_total' => '999.00',
            'payment_status' => SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            'instruction_status' => SupplierSettlementInvoice::INSTRUCTION_STATUS_ACTIVE,
            'issued_at' => now(),
        ]);
        $stillAlphaOnly = $readService->paginateSupplierPaymentBreakdown(
            20,
            null,
            $alphaId,
            $alphaDay,
            $alphaDay,
        );
        $this->assertSame(1, $stillAlphaOnly->total());
        $this->assertSame(12450.0, $stillAlphaOnly->getCollection()->first()['total_paid']);
    }

    public function test_supplier_payments_filters_keep_currencies_separate(): void
    {
        $fixture = $this->seedPaymentLedgerFixture();
        $readService = app(AdminSupplierSettlementReadService::class);
        $timezone = (string) config('app.timezone', 'UTC');
        $today = now($timezone)->toDateString();
        $myrCurrencyId = (int) DB::table('currencies')->insertGetId(['code' => 'MYR']);

        $supplierId = (int) $fixture['paidInvoice']->supplier_company_id;
        $myrInvoice = SupplierSettlementInvoice::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_number' => 'SSI-MY-20261012-FILTER-1',
            'batch_id' => $fixture['batch']->id,
            'supplier_company_id' => $supplierId,
            'supplier_company_name_snapshot' => 'Alpha Supplies',
            'currency_id' => $myrCurrencyId,
            'currency_code_snapshot' => 'MYR',
            'payable_total' => '88.00',
            'payment_status' => SupplierSettlementInvoice::PAYMENT_STATUS_PAID,
            'instruction_status' => SupplierSettlementInvoice::INSTRUCTION_STATUS_PAID,
            'issued_at' => now(),
        ]);
        $myrPayment = SupplierPayment::query()->create([
            'uuid' => UuidService::generate(),
            'payment_number' => 'SP-MY-20261012-FILTER-1',
            'entry_type' => SupplierPayment::ENTRY_TYPE_PAYMENT,
            'invoice_id' => $myrInvoice->id,
            'supplier_company_id' => $supplierId,
            'currency_id' => $myrCurrencyId,
            'currency_code_snapshot' => 'MYR',
            'amount' => '88.00',
            'bank_reference' => 'BNK-FILTER-MYR',
            'confirmed_by' => $fixture['admin']->id,
            'confirmed_at' => now($timezone)->setTime(12, 0, 0),
            'idempotency_key' => 'pay-filter-myr-1',
        ]);
        $myrInvoice->forceFill(['effective_payment_id' => $myrPayment->id])->save();

        $fixture['payment']->forceFill([
            'confirmed_at' => now($timezone)->setTime(9, 0, 0),
        ])->save();

        $breakdown = $readService->paginateSupplierPaymentBreakdown(
            20,
            null,
            $supplierId,
            $today,
            $today,
        );
        $rows = $breakdown->getCollection()->values();
        $this->assertSame(2, $rows->count());
        $this->assertSame(1, $rows->where('currency', 'LKR')->count());
        $this->assertSame(1, $rows->where('currency', 'MYR')->count());
        $this->assertSame(12450.0, $rows->firstWhere('currency', 'LKR')['total_paid']);
        $this->assertSame(88.0, $rows->firstWhere('currency', 'MYR')['total_paid']);
        $this->assertNotSame(12538.0, $rows->firstWhere('currency', 'LKR')['total_paid']);

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.payments', [
                'supplier_company_id' => $supplierId,
                'payment_date_from' => $today,
                'payment_date_to' => $today,
            ]))
            ->assertOk()
            ->assertSee('12,450.00')
            ->assertSee('88.00')
            ->assertDontSee('12,538.00')
            ->assertDontSee('Payment Summary');
    }

    public function test_supplier_settlement_requires_orders_view_permission(): void
    {
        $this->allowPermissions([]);

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.suppliers.batches'))
            ->assertForbidden();
    }

    private function supplierBreakdownTableHtml(string $pageHtml): string
    {
        $start = strpos($pageHtml, 'id="supplierSettlementSupplierBreakdownTable"');
        $this->assertNotFalse($start);

        return substr($pageHtml, $start, 8000);
    }

    /**
     * Assert Dompdf output contains expected text without adding a PDF parser dependency.
     * Searches raw bytes, UTF-16BE metadata encodings, and inflated FlateDecode streams.
     */
    private function assertPdfContainsText(string $pdfBinary, string $needle): void
    {
        $this->assertTrue(
            $this->pdfContainsText($pdfBinary, $needle),
            "Failed asserting that PDF contains [{$needle}]."
        );
    }

    private function assertPdfDoesNotContainText(string $pdfBinary, string $needle): void
    {
        $this->assertFalse(
            $this->pdfContainsText($pdfBinary, $needle),
            "Failed asserting that PDF does not contain [{$needle}]."
        );
    }

    private function pdfContainsText(string $pdfBinary, string $needle): bool
    {
        if ($needle === '') {
            return false;
        }

        return str_contains($this->extractPdfPlainText($pdfBinary), $needle);
    }

    /**
     * Best-effort plain-text extraction for Dompdf output used by settlement PDF tests.
     * Inflates FlateDecode streams and normalizes null-separated (UTF-16BE) text runs.
     */
    private function extractPdfPlainText(string $pdfBinary): string
    {
        $chunks = [$pdfBinary, $this->normalizePdfUtf16Text($pdfBinary)];

        if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdfBinary, $matches) !== false) {
            foreach ($matches[1] as $stream) {
                $decoded = @gzuncompress($stream);
                if ($decoded === false) {
                    $decoded = @gzinflate($stream);
                }

                if (! is_string($decoded)) {
                    continue;
                }

                $chunks[] = $decoded;
                $chunks[] = $this->normalizePdfUtf16Text($decoded);

                if (preg_match_all('/\((\\\\.|[^\\\\)])*\)/', $decoded, $stringMatches)) {
                    $literal = '';
                    foreach ($stringMatches[0] as $pdfString) {
                        $inner = substr($pdfString, 1, -1);
                        $literal .= stripcslashes($inner);
                    }
                    $chunks[] = $literal;
                    $chunks[] = $this->normalizePdfUtf16Text($literal);
                }
            }
        }

        return implode("\n", $chunks);
    }

    private function normalizePdfUtf16Text(string $value): string
    {
        $normalized = preg_replace_callback(
            '/(?:\xfe\xff)?(?:\x00[\x20-\x7E])+/',
            static function (array $match): string {
                return str_replace("\x00", '', $match[0]);
            },
            $value
        );

        return is_string($normalized) ? $normalized : '';
    }

    private function extractBatchesTableRowHtml(string $html, string $batchNumber): string
    {
        $tableStart = strpos($html, 'id="supplierSettlementBatchesTable"');
        $this->assertNotFalse($tableStart, 'Payment batches table was not found.');

        $tableHtml = substr($html, $tableStart);
        $rowMarker = '>'.$batchNumber.'<';
        $rowMarkerPos = strpos($tableHtml, $rowMarker);
        $this->assertNotFalse($rowMarkerPos, "Batch row for {$batchNumber} was not found.");

        $rowStart = strrpos(substr($tableHtml, 0, $rowMarkerPos), '<tr');
        $this->assertNotFalse($rowStart, "Opening <tr> for {$batchNumber} was not found.");

        $rowEndRelative = strpos(substr($tableHtml, $rowStart), '</tr>');
        $this->assertNotFalse($rowEndRelative, "Closing </tr> for {$batchNumber} was not found.");

        return substr($tableHtml, $rowStart, $rowEndRelative + strlen('</tr>'));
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
            'email' => 'admin-supplier-settlement-ui-'.Str::uuid().'@feeder.local',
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
    private function seedBatchFixture(): array
    {
        $admin = $this->makeAdmin();
        $currencyId = (int) DB::table('currencies')->insertGetId(['code' => 'LKR']);
        $marketId = (int) DB::table('markets')->insertGetId([
            'code' => 'LK',
            'currency_id' => $currencyId,
        ]);

        $supplier = Company::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Alpha Supplies',
        ]);

        $batch = SupplierSettlementBatch::query()->create([
            'uuid' => UuidService::generate(),
            'batch_number' => 'SSB-LK-20261012-01',
            'market_id' => $marketId,
            'market_code_snapshot' => 'LK',
            'timezone_snapshot' => 'Asia/Colombo',
            'settlement_date' => '2026-10-12',
            'kind' => SupplierSettlementBatch::KIND_DAILY,
            'sequence' => 1,
            'status' => SupplierSettlementBatch::STATUS_LOCKED,
            'generation_source' => SupplierSettlementBatch::GENERATION_SOURCE_MANUAL,
            'generated_by' => $admin->id,
            'generated_at' => now(),
        ]);

        $invoice = SupplierSettlementInvoice::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_number' => 'SSI-LK-20261012-0001',
            'batch_id' => $batch->id,
            'supplier_company_id' => $supplier->id,
            'supplier_company_name_snapshot' => 'Alpha Supplies',
            'currency_id' => $currencyId,
            'currency_code_snapshot' => 'LKR',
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
            'currency_code_snapshot' => 'LKR',
            'line_payment_status' => SupplierSettlementInvoiceLine::LINE_PAYMENT_STATUS_UNPAID,
        ]);

        return compact('admin', 'supplier', 'batch', 'invoice', 'currencyId', 'marketId');
    }

    /**
     * @param  array{
     *     admin: User,
     *     currencyId: int,
     *     marketId: int
     * }  $fixture
     * @return array{
     *     supplier: Company,
     *     batch: SupplierSettlementBatch,
     *     invoice: SupplierSettlementInvoice
     * }
     */
    private function seedSecondBatchAndSupplier(array $fixture): array
    {
        $supplier = Company::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Beta Traders',
        ]);

        $batch = SupplierSettlementBatch::query()->create([
            'uuid' => UuidService::generate(),
            'batch_number' => 'SSB-LK-20261011-01',
            'market_id' => $fixture['marketId'],
            'market_code_snapshot' => 'LK',
            'timezone_snapshot' => 'Asia/Colombo',
            'settlement_date' => '2026-10-11',
            'kind' => SupplierSettlementBatch::KIND_DAILY,
            'sequence' => 1,
            'status' => SupplierSettlementBatch::STATUS_OPEN,
            'generation_source' => SupplierSettlementBatch::GENERATION_SOURCE_MANUAL,
            'generated_by' => $fixture['admin']->id,
            'generated_at' => now(),
        ]);

        $invoice = SupplierSettlementInvoice::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_number' => 'SSI-LK-20261011-0001',
            'batch_id' => $batch->id,
            'supplier_company_id' => $supplier->id,
            'supplier_company_name_snapshot' => 'Beta Traders',
            'currency_id' => $fixture['currencyId'],
            'currency_code_snapshot' => 'LKR',
            'payable_total' => '5750.00',
            'payment_status' => SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            'instruction_status' => SupplierSettlementInvoice::INSTRUCTION_STATUS_ACTIVE,
            'issued_at' => now(),
        ]);

        SupplierSettlementInvoiceLine::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_id' => $invoice->id,
            'settlement_date' => '2026-10-11',
            'order_id' => 2002,
            'order_item_id' => 3002,
            'order_number_snapshot' => 'ORD-200200',
            'order_status_snapshot' => 'DELIVERED',
            'supplier_user_id' => $fixture['admin']->id,
            'shipment_id' => 2,
            'tracking_number_snapshot' => 'TRK-2',
            'courier_service_id' => 1,
            'courier_receipt_import_id' => 1,
            'courier_receipt_import_row_id' => 2,
            'product_id' => 2,
            'product_variant_id' => 2,
            'product_name_snapshot' => 'Other Product',
            'variant_name_snapshot' => 'Red',
            'quantity' => 1,
            'unit_cost' => '5750.00',
            'line_payable' => '5750.00',
            'currency_id' => $fixture['currencyId'],
            'currency_code_snapshot' => 'LKR',
            'line_payment_status' => SupplierSettlementInvoiceLine::LINE_PAYMENT_STATUS_UNPAID,
        ]);

        return compact('supplier', 'batch', 'invoice');
    }

    /**
     * @return array{
     *     admin: User,
     *     batch: SupplierSettlementBatch,
     *     paidInvoice: SupplierSettlementInvoice,
     *     reversedInvoice: SupplierSettlementInvoice,
     *     payment: SupplierPayment,
     *     currencyId: int,
     *     marketId: int
     * }
     */
    private function seedPaymentLedgerFixture(): array
    {
        $base = $this->seedBatchFixture();
        $admin = $base['admin'];
        $currencyId = $base['currencyId'];
        $marketId = $base['marketId'];
        $batch = $base['batch'];
        $paidInvoice = $base['invoice'];

        $beta = Company::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Beta Traders',
        ]);

        $reversedInvoice = SupplierSettlementInvoice::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_number' => 'SSI-LK-20261012-0002',
            'batch_id' => $batch->id,
            'supplier_company_id' => $beta->id,
            'supplier_company_name_snapshot' => 'Beta Traders',
            'currency_id' => $currencyId,
            'currency_code_snapshot' => 'LKR',
            'payable_total' => '5750.00',
            'payment_status' => SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            'instruction_status' => SupplierSettlementInvoice::INSTRUCTION_STATUS_ACTIVE,
            'issued_at' => now(),
        ]);

        $alphaPayment = SupplierPayment::query()->create([
            'uuid' => UuidService::generate(),
            'payment_number' => 'SP-LK-20261012-0001',
            'entry_type' => SupplierPayment::ENTRY_TYPE_PAYMENT,
            'invoice_id' => $paidInvoice->id,
            'supplier_company_id' => $base['supplier']->id,
            'currency_id' => $currencyId,
            'currency_code_snapshot' => 'LKR',
            'amount' => '12450.00',
            'bank_reference' => 'BNK-REF-77821',
            'confirmed_by' => $admin->id,
            'confirmed_at' => now(),
            'idempotency_key' => 'pay-alpha-1',
        ]);

        $paidInvoice->forceFill([
            'payment_status' => SupplierSettlementInvoice::PAYMENT_STATUS_PAID,
            'instruction_status' => SupplierSettlementInvoice::INSTRUCTION_STATUS_PAID,
            'effective_payment_id' => $alphaPayment->id,
        ])->save();

        $betaPayment = SupplierPayment::query()->create([
            'uuid' => UuidService::generate(),
            'payment_number' => 'SP-LK-20261012-0002',
            'entry_type' => SupplierPayment::ENTRY_TYPE_PAYMENT,
            'invoice_id' => $reversedInvoice->id,
            'supplier_company_id' => $beta->id,
            'currency_id' => $currencyId,
            'currency_code_snapshot' => 'LKR',
            'amount' => '5750.00',
            'bank_reference' => 'BNK-REF-11001',
            'confirmed_by' => $admin->id,
            'confirmed_at' => now()->subHour(),
            'idempotency_key' => 'pay-beta-1',
        ]);

        SupplierPayment::query()->create([
            'uuid' => UuidService::generate(),
            'payment_number' => 'SP-LK-20261012-0003',
            'entry_type' => SupplierPayment::ENTRY_TYPE_REVERSAL,
            'invoice_id' => $reversedInvoice->id,
            'supplier_company_id' => $beta->id,
            'currency_id' => $currencyId,
            'currency_code_snapshot' => 'LKR',
            'amount' => '5750.00',
            'bank_reference' => 'BNK-REV-11002',
            'confirmed_by' => $admin->id,
            'confirmed_at' => now(),
            'reverses_payment_id' => $betaPayment->id,
            'reversal_reason' => 'Bank rejected beneficiary account',
            'idempotency_key' => 'rev-beta-1',
        ]);

        return [
            'admin' => $admin,
            'batch' => $batch,
            'paidInvoice' => $paidInvoice->fresh(),
            'reversedInvoice' => $reversedInvoice->fresh(),
            'payment' => $alphaPayment->fresh(),
            'currencyId' => $currencyId,
            'marketId' => $marketId,
        ];
    }

    /**
     * @param  array{
     *     admin: User,
     *     currencyId: int
     * }  $fixture
     * @return array{batch: SupplierSettlementBatch, marketId: int}
     */
    private function seedSecondMarketBatchFixture(array $fixture): array
    {
        $myrCurrencyId = (int) DB::table('currencies')->insertGetId(['code' => 'MYR']);
        $marketId = (int) DB::table('markets')->insertGetId([
            'code' => 'MY',
            'currency_id' => $myrCurrencyId,
        ]);

        $supplier = Company::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'MY Supplies',
        ]);

        $batch = SupplierSettlementBatch::query()->create([
            'uuid' => UuidService::generate(),
            'batch_number' => 'SSB-MY-20261012-01',
            'market_id' => $marketId,
            'market_code_snapshot' => 'MY',
            'timezone_snapshot' => 'Asia/Kuala_Lumpur',
            'settlement_date' => '2026-10-12',
            'kind' => SupplierSettlementBatch::KIND_DAILY,
            'sequence' => 1,
            'status' => SupplierSettlementBatch::STATUS_OPEN,
            'generation_source' => SupplierSettlementBatch::GENERATION_SOURCE_MANUAL,
            'generated_by' => $fixture['admin']->id,
            'generated_at' => now(),
        ]);

        SupplierSettlementInvoice::query()->create([
            'uuid' => UuidService::generate(),
            'invoice_number' => 'SSI-MY-20261012-0001',
            'batch_id' => $batch->id,
            'supplier_company_id' => $supplier->id,
            'supplier_company_name_snapshot' => 'MY Supplies',
            'currency_id' => $myrCurrencyId,
            'currency_code_snapshot' => 'MYR',
            'payable_total' => '820.00',
            'payment_status' => SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID,
            'instruction_status' => SupplierSettlementInvoice::INSTRUCTION_STATUS_ACTIVE,
            'issued_at' => now(),
        ]);

        return compact('batch', 'marketId');
    }

    private function seedReadyExport(
        SupplierSettlementBatch $batch,
        int $currencyId,
        bool $withFile,
        string $currencyCode = 'LKR',
        string $status = SupplierSettlementBankExport::STATUS_READY,
        mixed $supersededAt = null,
        int $attemptNumber = 1,
    ): SupplierSettlementBankExport {
        $fileUuid = UuidService::generate();

        $export = SupplierSettlementBankExport::query()->create([
            'uuid' => UuidService::generate(),
            'batch_id' => $batch->id,
            'currency_id' => $currencyId,
            'currency_code_snapshot' => $currencyCode,
            'purpose' => SupplierSettlementBankExport::PURPOSE_SETTLEMENT,
            'attempt_number' => $attemptNumber,
            'ready_version' => $status === SupplierSettlementBankExport::STATUS_READY ? 1 : null,
            'status' => $status,
            'value_date' => '2026-10-12',
            'file_uuid' => $fileUuid,
            'content_sha256' => str_repeat('a', 64),
            'byte_size' => 12,
            'original_filename' => 'supplier-settlement-test-'.$currencyCode.'-a'.$attemptNumber.'.xlsx',
            'failure_reason' => $status === SupplierSettlementBankExport::STATUS_FAILED
                ? 'Fixture failed export'
                : null,
            'superseded_at' => $supersededAt,
            'generated_by' => $batch->generated_by,
            'generated_at' => now(),
        ]);

        if ($withFile) {
            Storage::disk('local')->put(
                'supplier-settlement-bank-exports/'.$batch->id.'/'.$fileUuid.'.xlsx',
                'fake-xlsx-bytes'
            );
        }

        return $export;
    }
}
