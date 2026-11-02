<?php

namespace Tests\Feature\Settlement;

use App\Models\User;
use Carbon\CarbonInterface;
use Feeder\Core\Enums\CompanyStatus;
use Feeder\Core\Enums\CourierReceiptImportRowMatchResult;
use Feeder\Core\Enums\CourierReceiptImportStatus;
use Feeder\Core\Enums\OrderSource;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\ProductStatus;
use Feeder\Core\Enums\ResellerDebtObligationType;
use Feeder\Core\Enums\ResellerReturnReason;
use Feeder\Core\Enums\ShipmentStatus;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Exceptions\ResellerEarningObligationException;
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
use Feeder\Core\Models\OrderItem;
use Feeder\Core\Models\Portal;
use Feeder\Core\Models\Product;
use Feeder\Core\Models\ProductCategory;
use Feeder\Core\Models\ProductVariant;
use Feeder\Core\Models\ResellerDebtObligation;
use Feeder\Core\Models\ResellerEarningObligation;
use Feeder\Core\Models\Shipment;
use Feeder\Core\Services\Courier\ReceiptImport\CourierReceiptImportService;
use Feeder\Core\Services\Settlement\ResellerEarningEligibilityEvaluator;
use Feeder\Core\Services\Settlement\ResellerEarningObligationService;
use Feeder\Core\Services\Settlement\ResellerPlusReportQueryService;
use Feeder\Core\Services\Settlement\ResellerSettlementDebtOffsetCalculator;
use Feeder\Core\Services\Settlement\ResellerSettlementFinancialCalculator;
use Feeder\Core\Services\UuidService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

/**
 * Plus Report eligibility, earning persistence, and read-only debt offset.
 */
class ResellerPlusReportEarningCalculationTest extends TestCase
{
    use UsesMysqlTestDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpMysqlTestDatabase();
        config(['cache.default' => 'array']);
    }

    protected function tearDown(): void
    {
        $this->tearDownMysqlTestDatabase();

        parent::tearDown();
    }

    public function test_delivered_confirmed_order_with_snapshots_is_eligible_and_calculates_correctly(): void
    {
        $context = $this->seedDeliveredConfirmedOrder([
            'cod' => '1000.00',
            'service_charge' => '75.00',
            'courier_charge' => '120.00',
            'items' => [
                ['quantity' => 2, 'unit_commission' => '150.00', 'unit_cost' => '50.00'],
                ['quantity' => 1, 'unit_commission' => '50.00', 'unit_cost' => '40.00'],
            ],
        ]);

        $order = $context['order']->fresh(['items']);
        $evaluation = app(ResellerEarningEligibilityEvaluator::class)->evaluate($order);
        $this->assertTrue($evaluation['eligible']);
        $this->assertTrue($evaluation['calculable']);

        $financial = app(ResellerSettlementFinancialCalculator::class)
            ->calculateGrossResellerProfitBeforeDebt($order);

        // 1000 − supplier(100+40) − courier 120 − service 75 − commission 350 = 315
        $this->assertSame('1000.00', $financial['cod_amount']);
        $this->assertSame('140.00', $financial['supplier_cost']);
        $this->assertSame('75.00', $financial['service_charge']);
        $this->assertSame('120.00', $financial['courier_charge']);
        $this->assertSame('350.00', $financial['company_commission']);
        $this->assertSame('315.00', $financial['gross_reseller_profit']);
        $this->assertNotEquals('250.00', $financial['courier_charge']);
    }

    public function test_dispatched_cancelled_returned_and_undelivered_are_excluded(): void
    {
        foreach ([OrderStatus::DISPATCHED, OrderStatus::CANCELLED, OrderStatus::RETURNED] as $status) {
            $context = $this->seedDeliveredConfirmedOrder();
            $context['order']->forceFill(['status' => $status])->save();

            $evaluation = app(ResellerEarningEligibilityEvaluator::class)
                ->evaluate($context['order']->fresh(['items', 'market', 'shipment']));

            $this->assertFalse($evaluation['eligible'], $status->value);
            $this->assertSame('ORDER_NOT_DELIVERED', $evaluation['exclusion_code'], $status->value);
        }

        $noConfirm = $this->seedDeliveredConfirmedOrder();
        CourierReceiptImport::query()->whereKey($noConfirm['import']->id)->update([
            'status' => CourierReceiptImportStatus::PREVIEWED->value,
            'confirmed_at' => null,
        ]);

        $evaluation = app(ResellerEarningEligibilityEvaluator::class)
            ->evaluate($noConfirm['order']->fresh(['items', 'market', 'shipment']));
        $this->assertFalse($evaluation['eligible']);
        $this->assertSame('DELIVERY_CONFIRMATION_MISSING', $evaluation['exclusion_code']);
    }

    public function test_missing_financial_snapshots_are_non_calculable_with_explicit_reason(): void
    {
        $context = $this->seedDeliveredConfirmedOrder([
            'service_charge' => null,
            'courier_charge' => null,
            'items' => [],
        ]);

        $evaluation = app(ResellerEarningEligibilityEvaluator::class)
            ->evaluate($context['order']->fresh(['items', 'market', 'shipment']));

        $this->assertFalse($evaluation['eligible']);
        $this->assertFalse($evaluation['calculable']);
        $this->assertSame('MISSING_FINANCIAL_SNAPSHOTS', $evaluation['exclusion_code']);
        $this->assertStringContainsString('reseller_service_charge_snapshot', (string) $evaluation['exclusion_reason']);
        $this->assertStringContainsString('reseller_courier_charge_snapshot', (string) $evaluation['exclusion_reason']);
        $this->assertStringContainsString('unit_company_commission_snapshot', (string) $evaluation['exclusion_reason']);
    }

    public function test_zero_value_amounts_are_handled(): void
    {
        $context = $this->seedDeliveredConfirmedOrder([
            'cod' => '0.00',
            'service_charge' => '0.00',
            'courier_charge' => '0.00',
            'items' => [
                ['quantity' => 1, 'unit_commission' => '0.00', 'unit_cost' => '0.00'],
            ],
        ]);

        $financial = app(ResellerSettlementFinancialCalculator::class)
            ->calculateGrossResellerProfitBeforeDebt($context['order']->fresh(['items']));

        $this->assertTrue($financial['calculable']);
        $this->assertSame('0.00', $financial['gross_reseller_profit']);
    }

    public function test_eligible_order_produces_one_earning_obligation_idempotently(): void
    {
        $context = $this->seedDeliveredConfirmedOrder();
        $service = app(ResellerEarningObligationService::class);

        $first = $service->recordEarningForConfirmedDelivery(
            $context['order']->fresh(['items', 'market', 'currency', 'shipment']),
            $context['import'],
            $context['row'],
            null,
        );
        $second = $service->recordEarningForConfirmedDelivery(
            $context['order']->fresh(['items', 'market', 'currency', 'shipment']),
            $context['import'],
            $context['row'],
            null,
        );

        $this->assertTrue($first['created']);
        $this->assertFalse($second['created']);
        $this->assertSame($first['obligation']?->id, $second['obligation']?->id);
        $this->assertSame(1, ResellerEarningObligation::query()->where('order_id', $context['order']->id)->count());
        $this->assertSame('315.00', number_format((float) $first['obligation']->gross_reseller_profit, 2, '.', ''));
        $this->assertSame('140.00', number_format((float) $first['obligation']->supplier_cost_snapshot, 2, '.', ''));
    }

    public function test_courier_receipt_confirm_records_earning_without_duplicates_on_retry_path(): void
    {
        $context = $this->seedDeliveredConfirmedOrder();
        $order = $context['order'];
        $import = $context['import'];

        // Rewind to pre-confirm state for the real confirmation path.
        $order->forceFill([
            'status' => OrderStatus::DISPATCHED,
            'delivered_at' => null,
        ])->save();
        ResellerEarningObligation::query()->where('order_id', $order->id)->delete();
        $import->forceFill([
            'status' => CourierReceiptImportStatus::PREVIEWED,
            'confirmed_at' => null,
            'confirmed_by' => null,
            'confirmation_summary' => null,
        ])->save();

        $admin = User::query()->create([
            'uuid' => UuidService::generate(),
            'email' => 'admin-plus-confirm-'.Str::uuid().'@feeder.local',
            'phone' => '073'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);

        app(CourierReceiptImportService::class)->confirm($admin, $import->fresh(['rows']));

        $this->assertSame(OrderStatus::DELIVERED, $order->fresh()->status);
        $this->assertSame(1, ResellerEarningObligation::query()->where('order_id', $order->id)->count());

        $retry = app(ResellerEarningObligationService::class)->recordEarningForConfirmedDelivery(
            $order->fresh(['items', 'market', 'currency', 'shipment']),
            $import->fresh(),
            $context['row']->fresh(),
            (int) $admin->id,
        );
        $this->assertFalse($retry['created']);
        $this->assertSame(1, ResellerEarningObligation::query()->where('order_id', $order->id)->count());
    }

    public function test_database_uniqueness_protects_duplicate_earning_inserts(): void
    {
        $context = $this->seedDeliveredConfirmedOrder();
        $service = app(ResellerEarningObligationService::class);
        $created = $service->recordEarningForConfirmedDelivery(
            $context['order']->fresh(['items', 'market', 'currency', 'shipment']),
            $context['import'],
            $context['row'],
        );
        $this->assertTrue($created['created']);
        $existing = $created['obligation'];

        try {
            ResellerEarningObligation::query()->create([
                'obligation_number' => 'REO-DUP-'.$context['order']->id,
                'reseller_id' => $existing->reseller_id,
                'reseller_company_id' => $existing->reseller_company_id,
                'order_id' => $existing->order_id,
                'market_id' => $existing->market_id,
                'currency_id' => $existing->currency_id,
                'currency_code_snapshot' => 'LKR',
                'business_date' => $existing->business_date,
                'cod_amount_snapshot' => '1000.00',
                'supplier_cost_snapshot' => '140.00',
                'service_charge_snapshot' => '75.00',
                'courier_charge_snapshot' => '120.00',
                'company_commission_snapshot' => '350.00',
                'gross_reseller_profit' => '315.00',
                'source_type' => ResellerEarningObligation::SOURCE_COURIER_RECEIPT_CONFIRMATION,
                'source_idempotency_key' => 'earning:order:'.$context['order']->id.'-dup',
            ]);
            $this->fail('Duplicate order_id earning obligation must be rejected by the database.');
        } catch (QueryException $exception) {
            $this->assertTrue(
                str_contains(strtolower($exception->getMessage()), 'unique')
                || str_contains(strtolower($exception->getMessage()), 'duplicate')
            );
        }

        $this->assertSame(1, ResellerEarningObligation::query()->where('order_id', $context['order']->id)->count());
    }

    public function test_historical_earning_does_not_change_when_live_commission_changes(): void
    {
        $context = $this->seedDeliveredConfirmedOrder();
        $service = app(ResellerEarningObligationService::class);
        $result = $service->recordEarningForConfirmedDelivery(
            $context['order']->fresh(['items', 'market', 'currency', 'shipment']),
            $context['import'],
            $context['row'],
        );
        $obligation = $result['obligation'];
        $this->assertNotNull($obligation);

        $item = $context['order']->items()->first();
        $item->forceFill(['unit_company_commission_snapshot' => '999.00'])->save();
        ProductVariant::query()->whereKey($item->product_variant_id)->update(['company_commission' => 888]);

        $fresh = $obligation->fresh();
        $this->assertSame('350.00', number_format((float) $fresh->company_commission_snapshot, 2, '.', ''));
        $this->assertSame('140.00', number_format((float) $fresh->supplier_cost_snapshot, 2, '.', ''));
        $this->assertSame('315.00', number_format((float) $fresh->gross_reseller_profit, 2, '.', ''));
    }

    public function test_unsupported_delivery_correction_does_not_rewrite_history(): void
    {
        $context = $this->seedDeliveredConfirmedOrder();
        app(ResellerEarningObligationService::class)->recordEarningForConfirmedDelivery(
            $context['order']->fresh(['items', 'market', 'currency', 'shipment']),
            $context['import'],
            $context['row'],
        );

        $context['order']->forceFill(['status' => OrderStatus::DISPATCHED])->save();

        $report = app(ResellerEarningObligationService::class)
            ->reportUnsupportedDeliveryCorrection($context['order']->fresh());

        $this->assertTrue($report['unresolved']);
        $this->assertFalse($report['corrected']);
        $this->assertSame(1, ResellerEarningObligation::query()->where('order_id', $context['order']->id)->count());
        $this->assertSame(
            '315.00',
            number_format((float) ResellerEarningObligation::query()->where('order_id', $context['order']->id)->value('gross_reseller_profit'), 2, '.', '')
        );
    }

    public function test_debt_offset_boundaries_and_plus_report_do_not_mutate_debt(): void
    {
        $context = $this->seedDeliveredConfirmedOrder([
            'cod' => '1000.00',
            'service_charge' => '75.00',
            'courier_charge' => '120.00',
            'items' => [
                ['quantity' => 2, 'unit_commission' => '150.00', 'unit_cost' => '50.00'],
                ['quantity' => 1, 'unit_commission' => '50.00', 'unit_cost' => '40.00'],
            ],
        ]);

        app(ResellerEarningObligationService::class)->recordEarningForConfirmedDelivery(
            $context['order']->fresh(['items', 'market', 'currency', 'shipment']),
            $context['import'],
            $context['row'],
        );

        // Gross 455; debt 300 → payable 155, remaining 0
        $debt = ResellerDebtObligation::query()->create([
            'obligation_number' => 'RDO-RF-TEST-'.$context['order']->id,
            'reseller_id' => $context['order']->reseller_id,
            'reseller_company_id' => $context['order']->reseller_company_id,
            'order_id' => $context['order']->id,
            'market_id' => $context['order']->market_id,
            'currency_id' => $context['order']->currency_id,
            'currency_code_snapshot' => 'LKR',
            'obligation_type' => ResellerDebtObligationType::RETURN_FINE,
            'return_reason' => ResellerReturnReason::OTHER,
            'original_amount' => '300.00',
            'outstanding_amount' => '300.00',
            'effective_date' => now()->toDateString(),
            'source_type' => ResellerDebtObligation::SOURCE_SUPPLIER_RETURN_SCAN,
            'source_idempotency_key' => 'return_fine:order:plus-test-'.$context['order']->id,
        ]);

        $offset = app(ResellerSettlementDebtOffsetCalculator::class)->calculate('315.00', '300.00');
        $this->assertSame('15.00', $offset['payable_earnings']);
        $this->assertSame('0.00', $offset['remaining_debt']);

        $highDebt = app(ResellerSettlementDebtOffsetCalculator::class)->calculate('200.00', '350.00');
        $this->assertSame('0.00', $highDebt['payable_earnings']);
        $this->assertSame('150.00', $highDebt['remaining_debt']);

        $zeroEarn = app(ResellerSettlementDebtOffsetCalculator::class)->calculate('0.00', '150.00');
        $this->assertSame('0.00', $zeroEarn['payable_earnings']);
        $this->assertSame('150.00', $zeroEarn['remaining_debt']);

        $beforeOutstanding = (string) $debt->outstanding_amount;
        $beforeUpdatedAt = (string) $debt->updated_at;
        $beforeEarnings = ResellerEarningObligation::query()->count();

        $report = app(ResellerPlusReportQueryService::class)->buildReport([
            'reseller_id' => (int) $context['order']->reseller_id,
            'market_id' => (int) $context['order']->market_id,
        ]);
        $reportAgain = app(ResellerPlusReportQueryService::class)->buildReport([
            'reseller_id' => (int) $context['order']->reseller_id,
            'market_id' => (int) $context['order']->market_id,
        ]);

        $this->assertNotEmpty($report['offset_summaries']);
        $summary = $report['offset_summaries'][0];
        $this->assertSame('LKR', $summary['currency']);
        $this->assertSame('315.00', $summary['eligible_earnings']);
        $this->assertSame('300.00', $summary['outstanding_debt']);
        $this->assertSame('15.00', $summary['payable_earnings']);
        $this->assertSame('0.00', $summary['remaining_debt']);

        $this->assertSame($beforeOutstanding, (string) $debt->fresh()->outstanding_amount);
        $this->assertSame($beforeUpdatedAt, (string) $debt->fresh()->updated_at);
        $this->assertSame($beforeEarnings, ResellerEarningObligation::query()->count());
        $this->assertSame(
            $report['offset_summaries'][0]['payable_earnings'],
            $reportAgain['offset_summaries'][0]['payable_earnings']
        );
    }

    public function test_debt_is_not_mixed_across_resellers_or_currencies(): void
    {
        $a = $this->seedDeliveredConfirmedOrder(['cod' => '500.00', 'service_charge' => '0.00', 'courier_charge' => '0.00', 'items' => [
            ['quantity' => 1, 'unit_commission' => '0.00', 'unit_cost' => '10.00'],
        ]]);
        $b = $this->seedDeliveredConfirmedOrder(['cod' => '500.00', 'service_charge' => '0.00', 'courier_charge' => '0.00', 'items' => [
            ['quantity' => 1, 'unit_commission' => '0.00', 'unit_cost' => '10.00'],
        ]]);

        foreach ([$a, $b] as $ctx) {
            app(ResellerEarningObligationService::class)->recordEarningForConfirmedDelivery(
                $ctx['order']->fresh(['items', 'market', 'currency', 'shipment']),
                $ctx['import'],
                $ctx['row'],
            );
        }

        ResellerDebtObligation::query()->create([
            'obligation_number' => 'RDO-RF-A-'.$a['order']->id,
            'reseller_id' => $a['order']->reseller_id,
            'reseller_company_id' => $a['order']->reseller_company_id,
            'order_id' => $a['order']->id,
            'market_id' => $a['order']->market_id,
            'currency_id' => $a['order']->currency_id,
            'currency_code_snapshot' => 'LKR',
            'obligation_type' => ResellerDebtObligationType::RETURN_FINE,
            'return_reason' => ResellerReturnReason::OTHER,
            'original_amount' => '100.00',
            'outstanding_amount' => '100.00',
            'effective_date' => now()->toDateString(),
            'source_type' => ResellerDebtObligation::SOURCE_SUPPLIER_RETURN_SCAN,
            'source_idempotency_key' => 'return_fine:order:mix-a-'.$a['order']->id,
        ]);

        $report = app(ResellerPlusReportQueryService::class)->buildReport([
            'reseller_id' => (int) $b['order']->reseller_id,
        ]);

        foreach ($report['offset_summaries'] as $summary) {
            $this->assertSame((int) $b['order']->reseller_id, (int) $summary['reseller_id']);
            $this->assertSame('0.00', $summary['outstanding_debt']);
            // Phase 1: 500 COD − 10 supplier cost = 490
            $this->assertSame('490.00', $summary['payable_earnings']);
        }
    }

    public function test_plus_report_excludes_non_calculable_orders_from_payable_earnings(): void
    {
        $good = $this->seedDeliveredConfirmedOrder();
        $bad = $this->seedDeliveredConfirmedOrder([
            'service_charge' => null,
            'courier_charge' => '10.00',
            'items' => [
                ['quantity' => 1, 'unit_commission' => '10.00', 'unit_cost' => '10.00'],
            ],
        ]);

        app(ResellerEarningObligationService::class)->recordEarningForConfirmedDelivery(
            $good['order']->fresh(['items', 'market', 'currency', 'shipment']),
            $good['import'],
            $good['row'],
        );
        $skipped = app(ResellerEarningObligationService::class)->recordEarningForConfirmedDelivery(
            $bad['order']->fresh(['items', 'market', 'currency', 'shipment']),
            $bad['import'],
            $bad['row'],
        );
        $this->assertTrue($skipped['skipped']);

        $report = app(ResellerPlusReportQueryService::class)->buildReport([]);
        $earningOrderIds = collect($report['earnings']->items())->pluck('order_id')->all();
        $exclusionOrderIds = collect($report['exclusions'])->pluck('order_id')->all();

        $this->assertContains((int) $good['order']->id, $earningOrderIds);
        $this->assertNotContains((int) $bad['order']->id, $earningOrderIds);
        $this->assertContains((int) $bad['order']->id, $exclusionOrderIds);
    }

    public function test_matching_earning_retry_remains_idempotent(): void
    {
        $context = $this->seedDeliveredConfirmedOrder();
        $service = app(ResellerEarningObligationService::class);

        $first = $service->recordEarningForConfirmedDelivery(
            $context['order']->fresh(['items', 'market', 'currency', 'shipment']),
            $context['import'],
            $context['row'],
        );
        $second = $service->recordEarningForConfirmedDelivery(
            $context['order']->fresh(['items', 'market', 'currency', 'shipment']),
            $context['import'],
            $context['row'],
        );

        $this->assertTrue($first['created']);
        $this->assertFalse($second['created']);
        $this->assertSame($first['obligation']?->id, $second['obligation']?->id);
    }

    public function test_gross_mismatch_fails_closed_without_overwriting_obligation(): void
    {
        $context = $this->seedDeliveredConfirmedOrder();
        $service = app(ResellerEarningObligationService::class);
        $created = $service->recordEarningForConfirmedDelivery(
            $context['order']->fresh(['items', 'market', 'currency', 'shipment']),
            $context['import'],
            $context['row'],
        );
        $this->assertTrue($created['created']);

        $item = $context['order']->items()->first();
        $item->forceFill(['unit_company_commission_snapshot' => '999.00'])->save();

        try {
            $service->recordEarningForConfirmedDelivery(
                $context['order']->fresh(['items', 'market', 'currency', 'shipment']),
                $context['import'],
                $context['row'],
            );
            $this->fail('Gross mismatch must throw ResellerEarningObligationException.');
        } catch (ResellerEarningObligationException $exception) {
            $this->assertSame('RESELLER_EARNING_GROSS_MISMATCH', $exception->errorCode);
            $this->assertStringContainsString('Manual review is required', $exception->getMessage());
        }

        $fresh = ResellerEarningObligation::query()->where('order_id', $context['order']->id)->first();
        $this->assertNotNull($fresh);
        $this->assertSame('315.00', number_format((float) $fresh->gross_reseller_profit, 2, '.', ''));
        $this->assertSame('140.00', number_format((float) $fresh->supplier_cost_snapshot, 2, '.', ''));
        $this->assertSame('350.00', number_format((float) $fresh->company_commission_snapshot, 2, '.', ''));
    }

    public function test_identity_mismatch_fails_closed(): void
    {
        $context = $this->seedDeliveredConfirmedOrder();
        $service = app(ResellerEarningObligationService::class);
        $created = $service->recordEarningForConfirmedDelivery(
            $context['order']->fresh(['items', 'market', 'currency', 'shipment']),
            $context['import'],
            $context['row'],
        );
        $this->assertTrue($created['created']);

        $other = $this->seedDeliveredConfirmedOrder();
        ResellerEarningObligation::query()->where('order_id', $context['order']->id)->update([
            'reseller_id' => $other['order']->reseller_id,
        ]);

        try {
            $service->recordEarningForConfirmedDelivery(
                $context['order']->fresh(['items', 'market', 'currency', 'shipment']),
                $context['import'],
                $context['row'],
            );
            $this->fail('Reseller identity mismatch must throw.');
        } catch (ResellerEarningObligationException $exception) {
            $this->assertSame('RESELLER_EARNING_RESELLER_MISMATCH', $exception->errorCode);
        }
    }

    public function test_earning_conflict_rolls_back_courier_receipt_confirmation(): void
    {
        $context = $this->seedDeliveredConfirmedOrder();
        $order = $context['order'];
        $import = $context['import'];

        $order->forceFill([
            'status' => OrderStatus::DISPATCHED,
            'delivered_at' => null,
        ])->save();
        ResellerEarningObligation::query()->where('order_id', $order->id)->delete();

        // Pre-create a conflicting obligation for this order identity with wrong gross.
        ResellerEarningObligation::query()->create([
            'obligation_number' => 'REO-CONFLICT-'.$order->id,
            'reseller_id' => $order->reseller_id,
            'reseller_company_id' => $order->reseller_company_id,
            'order_id' => $order->id,
            'market_id' => $order->market_id,
            'currency_id' => $order->currency_id,
            'currency_code_snapshot' => 'LKR',
            'business_date' => now()->toDateString(),
            'cod_amount_snapshot' => '1000.00',
            'service_charge_snapshot' => '75.00',
            'courier_charge_snapshot' => '120.00',
            'company_commission_snapshot' => '350.00',
            'gross_reseller_profit' => '1.00',
            'courier_receipt_import_id' => $import->id,
            'courier_receipt_import_row_id' => $context['row']->id,
            'source_type' => ResellerEarningObligation::SOURCE_COURIER_RECEIPT_CONFIRMATION,
            'source_idempotency_key' => ResellerEarningObligationService::earningIdempotencyKey((int) $order->id),
        ]);

        $import->forceFill([
            'status' => CourierReceiptImportStatus::PREVIEWED,
            'confirmed_at' => null,
            'confirmed_by' => null,
            'confirmation_summary' => null,
            'failure_reason' => null,
        ])->save();

        $admin = User::query()->create([
            'uuid' => UuidService::generate(),
            'email' => 'admin-earn-conflict-'.Str::uuid().'@feeder.local',
            'phone' => '073'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);

        try {
            app(CourierReceiptImportService::class)->confirm($admin, $import->fresh(['rows']));
            $this->fail('Confirmation must roll back on earning conflict.');
        } catch (ValidationException $exception) {
            $message = implode(' ', $exception->errors()['import'] ?? []);
            $this->assertStringContainsString('rolled back', $message);
            $this->assertStringNotContainsString('Delivery confirmed but', $message);
        }

        $this->assertSame(OrderStatus::DISPATCHED, $order->fresh()->status);
        $this->assertSame(CourierReceiptImportStatus::PREVIEWED, $import->fresh()->status);
        $this->assertNotNull($import->fresh()->failure_reason);
        $this->assertSame(
            '1.00',
            number_format((float) ResellerEarningObligation::query()->where('order_id', $order->id)->value('gross_reseller_profit'), 2, '.', '')
        );
    }

    public function test_unpersisted_calculated_earnings_do_not_inflate_payable_totals(): void
    {
        $recorded = $this->seedDeliveredConfirmedOrder([
            'cod' => '500.00',
            'service_charge' => '0.00',
            'courier_charge' => '0.00',
            'items' => [
                ['quantity' => 1, 'unit_commission' => '0.00', 'unit_cost' => '10.00'],
            ],
        ]);
        $unrecorded = $this->seedDeliveredConfirmedOrder([
            'cod' => '800.00',
            'service_charge' => '0.00',
            'courier_charge' => '0.00',
            'items' => [
                ['quantity' => 1, 'unit_commission' => '0.00', 'unit_cost' => '10.00'],
            ],
        ]);

        // Force both orders onto the same reseller/market so payable scope is isolated.
        $unrecorded['order']->forceFill([
            'reseller_id' => $recorded['order']->reseller_id,
            'reseller_company_id' => $recorded['order']->reseller_company_id,
            'market_id' => $recorded['order']->market_id,
            'currency_id' => $recorded['order']->currency_id,
            'currency_code_snapshot' => 'LKR',
        ])->save();

        app(ResellerEarningObligationService::class)->recordEarningForConfirmedDelivery(
            $recorded['order']->fresh(['items', 'market', 'currency', 'shipment']),
            $recorded['import'],
            $recorded['row'],
        );

        $resellerId = (int) $recorded['order']->reseller_id;
        $report = app(ResellerPlusReportQueryService::class)->buildReport([
            'reseller_id' => $resellerId,
            'market_id' => (int) $recorded['order']->market_id,
        ]);

        $earningIds = collect($report['earnings']->items())->pluck('order_id')->all();
        $calculatedIds = collect($report['calculated_but_not_recorded'])->pluck('order_id')->all();

        $this->assertContains((int) $recorded['order']->id, $earningIds);
        $this->assertNotContains((int) $unrecorded['order']->id, $earningIds);
        $this->assertContains((int) $unrecorded['order']->id, $calculatedIds);

        $grossTotal = collect($report['totals_by_currency'])
            ->firstWhere('currency', 'LKR')['gross_earnings_total'] ?? '0.00';
        // Persisted only: 500 COD − 10 supplier cost = 490 (unrecorded order must not inflate totals)
        $this->assertSame('490.00', $grossTotal);

        $payable = collect($report['offset_summaries'])->first();
        $this->assertNotNull($payable);
        $this->assertSame('490.00', $payable['payable_earnings']);
        $this->assertSame(1, (int) $report['completeness']['calculated_but_not_recorded']);
    }

    public function test_completeness_counts_delivered_without_obligation_and_invalid_evidence(): void
    {
        $withObligation = $this->seedDeliveredConfirmedOrder();
        $resellerId = (int) $withObligation['order']->reseller_id;
        $marketId = (int) $withObligation['order']->market_id;

        $withoutObligation = $this->seedDeliveredConfirmedOrder();
        $withoutObligation['order']->forceFill([
            'reseller_id' => $resellerId,
            'reseller_company_id' => $withObligation['order']->reseller_company_id,
            'market_id' => $marketId,
            'currency_id' => $withObligation['order']->currency_id,
            'currency_code_snapshot' => 'LKR',
        ])->save();

        $missingSnapshots = $this->seedDeliveredConfirmedOrder([
            'service_charge' => null,
            'courier_charge' => null,
            'items' => [],
        ]);
        $missingSnapshots['order']->forceFill([
            'reseller_id' => $resellerId,
            'reseller_company_id' => $withObligation['order']->reseller_company_id,
            'market_id' => $marketId,
            'currency_id' => $withObligation['order']->currency_id,
            'currency_code_snapshot' => 'LKR',
        ])->save();

        app(ResellerEarningObligationService::class)->recordEarningForConfirmedDelivery(
            $withObligation['order']->fresh(['items', 'market', 'currency', 'shipment']),
            $withObligation['import'],
            $withObligation['row'],
        );

        $withObligation['order']->shipment->forceFill([
            'tracking_number' => 'CHANGED-'.$withObligation['order']->id,
        ])->save();

        $report = app(ResellerPlusReportQueryService::class)->buildReport([
            'reseller_id' => $resellerId,
            'market_id' => $marketId,
        ]);
        $completeness = $report['completeness'];

        $this->assertSame(2, (int) $completeness['delivered_without_earning_obligation']);
        $this->assertSame(1, (int) $completeness['obligations_with_invalid_evidence']);
        $this->assertSame(1, (int) $completeness['calculated_but_not_recorded']);
        $this->assertStringContainsString('do not themselves establish an amount payable', $completeness['disclaimer']);

        $exclusionCodes = collect($completeness['remittance_confirmed_excluded_by_reason'])->pluck('exclusion_code')->all();
        $this->assertContains('MISSING_FINANCIAL_SNAPSHOTS', $exclusionCodes);
        $this->assertContains((int) $withoutObligation['order']->id, collect($report['calculated_but_not_recorded'])->pluck('order_id')->all());
        $this->assertContains((int) $missingSnapshots['order']->id, collect($report['exclusions'])->pluck('order_id')->all());
    }

    public function test_date_range_offset_label_uses_full_outstanding_debt(): void
    {
        $context = $this->seedDeliveredConfirmedOrder();
        app(ResellerEarningObligationService::class)->recordEarningForConfirmedDelivery(
            $context['order']->fresh(['items', 'market', 'currency', 'shipment']),
            $context['import'],
            $context['row'],
        );

        ResellerDebtObligation::query()->create([
            'obligation_number' => 'RDO-RF-DATE-'.$context['order']->id,
            'reseller_id' => $context['order']->reseller_id,
            'reseller_company_id' => $context['order']->reseller_company_id,
            'order_id' => $context['order']->id,
            'market_id' => $context['order']->market_id,
            'currency_id' => $context['order']->currency_id,
            'currency_code_snapshot' => 'LKR',
            'obligation_type' => ResellerDebtObligationType::RETURN_FINE,
            'return_reason' => ResellerReturnReason::OTHER,
            'original_amount' => '100.00',
            'outstanding_amount' => '100.00',
            'effective_date' => now()->subYear()->toDateString(),
            'source_type' => ResellerDebtObligation::SOURCE_SUPPLIER_RETURN_SCAN,
            'source_idempotency_key' => 'return_fine:order:date-label-'.$context['order']->id,
        ]);

        $businessDate = ResellerEarningObligation::query()
            ->where('order_id', $context['order']->id)
            ->value('business_date');
        $businessDate = $businessDate instanceof CarbonInterface
            ? $businessDate->format('Y-m-d')
            : (string) $businessDate;

        $report = app(ResellerPlusReportQueryService::class)->buildReport([
            'reseller_id' => (int) $context['order']->reseller_id,
            'market_id' => (int) $context['order']->market_id,
            'date_from' => $businessDate,
            'date_to' => $businessDate,
        ]);

        $this->assertTrue($report['offset_period']['date_filtered']);
        $this->assertSame(
            'Earnings in selected date range versus all outstanding debt',
            $report['offset_period']['label']
        );
        $this->assertNotEmpty($report['offset_summaries']);
        $this->assertTrue($report['offset_summaries'][0]['uses_full_outstanding_debt']);
        $this->assertSame('100.00', $report['offset_summaries'][0]['outstanding_debt']);
        // Phase 1 gross 315 − full outstanding debt 100 = 215
        $this->assertSame('215.00', $report['offset_summaries'][0]['payable_earnings']);
    }

    public function test_evidence_prefers_obligation_linked_row_and_surfaces_ambiguity(): void
    {
        $context = $this->seedDeliveredConfirmedOrder();
        $service = app(ResellerEarningObligationService::class);
        $created = $service->recordEarningForConfirmedDelivery(
            $context['order']->fresh(['items', 'market', 'currency', 'shipment']),
            $context['import'],
            $context['row'],
        );
        $this->assertTrue($created['created']);

        $evaluator = app(ResellerEarningEligibilityEvaluator::class);
        $obligation = $created['obligation'];
        $resolved = $evaluator->resolveConfirmedDeliveryEvidence(
            $context['order']->fresh(['items', 'market', 'shipment']),
            null,
            $obligation,
        );
        $this->assertSame('resolved', $resolved['resolution']);
        $this->assertSame((int) $context['row']->id, (int) $resolved['row']->id);

        // Second confirmed import with a different confirmation day → ambiguous when no obligation preference.
        $laterImport = CourierReceiptImport::query()->create([
            'courier_service_id' => $context['import']->courier_service_id,
            'uploaded_by' => $context['reseller']->id,
            'original_filename' => 'plus-later-'.$context['order']->id.'.csv',
            'file_type' => 'csv',
            'stored_path' => 'testing/plus-later-'.$context['order']->id.'.csv',
            'content_hash' => hash('sha256', 'later-'.$context['order']->id.Str::uuid()),
            'format_id' => 'royal_express_invoice',
            'entered_order_count' => 1,
            'entered_total_collected_cod' => '1000.00',
            'entered_delivery_charge' => '0.00',
            'entered_net_income' => '1000.00',
            'file_row_count' => 1,
            'matched_count' => 1,
            'unmatched_count' => 0,
            'ambiguous_count' => 0,
            'duplicate_count' => 0,
            'previously_processed_count' => 0,
            'service_mismatch_count' => 0,
            'invalid_count' => 0,
            'status' => CourierReceiptImportStatus::CONFIRMED,
            'confirmed_at' => now()->addDays(3),
            'confirmed_by' => $context['reseller']->id,
        ]);
        CourierReceiptImportRow::query()->create([
            'courier_receipt_import_id' => $laterImport->id,
            'row_number' => 1,
            'raw_tracking_number' => $context['order']->shipment->tracking_number,
            'normalized_tracking_number' => $context['order']->shipment->tracking_number,
            'match_result' => CourierReceiptImportRowMatchResult::MATCHED,
            'matched_order_id' => $context['order']->id,
            'matched_shipment_id' => $context['order']->shipment->id,
            'matched_order_number' => $context['order']->order_number,
            'matched_supplier_id' => $context['supplier']->id,
            'order_status_snapshot' => OrderStatus::DELIVERED->value,
        ]);

        // With obligation, still prefer linked evidence (not the later row).
        $withObligation = $evaluator->resolveConfirmedDeliveryEvidence(
            $context['order']->fresh(['items', 'market', 'shipment']),
            null,
            $obligation->fresh(),
        );
        $this->assertSame('resolved', $withObligation['resolution']);
        $this->assertSame((int) $context['row']->id, (int) $withObligation['row']->id);

        // Without obligation, differing business dates → ambiguous.
        ResellerEarningObligation::query()->where('order_id', $context['order']->id)->delete();
        $ambiguous = $evaluator->resolveConfirmedDeliveryEvidence(
            $context['order']->fresh(['items', 'market', 'shipment']),
            null,
            null,
        );
        $this->assertSame('ambiguous', $ambiguous['resolution']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{
     *     order: Order,
     *     import: CourierReceiptImport,
     *     row: CourierReceiptImportRow,
     *     reseller: User,
     *     supplier: User
     * }
     */
    private function seedDeliveredConfirmedOrder(array $overrides = []): array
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
            'name' => 'Plus Supplier '.Str::lower(Str::random(4)),
            'email' => 'plus-supplier-co-'.Str::uuid().'@feeder.local',
            'phone' => '076'.random_int(100000, 999999),
            'registration_number' => 'PS-'.Str::random(6),
            'status' => CompanyStatus::ACTIVE->value,
            'operation_market_id' => $market->id,
        ]);
        $resellerCompany = Company::query()->create([
            'uuid' => UuidService::generate(),
            'portal_id' => $resellerPortal->id,
            'name' => 'Plus Reseller '.Str::lower(Str::random(4)),
            'email' => 'plus-reseller-co-'.Str::uuid().'@feeder.local',
            'phone' => '077'.random_int(100000, 999999),
            'registration_number' => 'PR-'.Str::random(6),
            'status' => CompanyStatus::ACTIVE->value,
        ]);

        $supplier = User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => $supplierCompany->id,
            'email' => 'plus-supplier-'.Str::uuid().'@feeder.local',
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
            'email' => 'plus-reseller-'.Str::uuid().'@feeder.local',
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
            'display_name' => 'Plus Customer',
            'primary_country_id' => $country->id,
            'is_banned' => false,
        ]);

        $serviceCharge = array_key_exists('service_charge', $overrides)
            ? $overrides['service_charge']
            : '75.00';
        $courierCharge = array_key_exists('courier_charge', $overrides)
            ? $overrides['courier_charge']
            : '120.00';
        $cod = $overrides['cod'] ?? '1000.00';

        $order = Order::query()->create([
            'uuid' => (string) Str::uuid(),
            'order_number' => 'ORD-PLUS-'.Str::upper(Str::random(6)),
            'source' => OrderSource::MANUAL,
            'status' => OrderStatus::DELIVERED,
            'market_id' => $market->id,
            'currency_id' => $market->currency_id,
            'market_code_snapshot' => $market->code,
            'currency_code_snapshot' => 'LKR',
            'reseller_id' => $reseller->id,
            'reseller_company_id' => $resellerCompany->id,
            'supplier_id' => $supplier->id,
            'customer_id' => $customer->id,
            'customer_name_snapshot' => 'Plus Customer',
            'primary_phone_snapshot' => '070'.random_int(1000000, 9999999),
            'primary_phone_country_id' => $country->id,
            'items_subtotal' => 800,
            'discount_amount' => 0,
            'courier_fee_amount' => 250,
            'reseller_service_charge_snapshot' => $serviceCharge,
            'reseller_courier_charge_snapshot' => $courierCharge,
            'customer_payable_amount' => $cod,
            'total_weight' => 0.5,
            'delivered_at' => now(),
            'created_by' => $reseller->id,
            'updated_by' => $reseller->id,
        ]);

        $items = $overrides['items'] ?? [
            ['quantity' => 2, 'unit_commission' => '150.00', 'unit_cost' => '50.00'],
            ['quantity' => 1, 'unit_commission' => '50.00', 'unit_cost' => '40.00'],
        ];

        $category = ProductCategory::query()->orderBy('id')->first();
        if ($category === null) {
            $nextId = ((int) ProductCategory::query()->max('id')) + 1;
            $category = ProductCategory::query()->create([
                'id' => max(1, $nextId),
                'name' => 'Plus Report Test',
                'slug' => 'plus-report-test-'.Str::lower(Str::random(4)),
                'is_active' => true,
                'sort_order' => 0,
            ]);
        }

        foreach ($items as $index => $itemSpec) {
            $product = Product::query()->create([
                'uuid' => UuidService::generate(),
                'supplier_id' => $supplier->id,
                'category_id' => $category->id,
                'market_id' => $market->id,
                'name' => 'Plus Product '.$index.' '.Str::random(4),
                'slug' => 'plus-prod-'.Str::lower(Str::random(8)),
                'status' => ProductStatus::ACTIVE,
                'system_visible' => true,
                'web_visible' => true,
                'price_locked' => true,
                'published_at' => now(),
                'created_by' => $supplier->id,
                'updated_by' => $supplier->id,
            ]);
            $variant = ProductVariant::query()->create([
                'uuid' => UuidService::generate(),
                'product_id' => $product->id,
                'name' => 'Variant '.$index,
                'barcode' => '9'.str_pad((string) random_int(0, 99999), 5, '0', STR_PAD_LEFT),
                'cost' => $itemSpec['unit_cost'] ?? 50,
                'selling_price' => 400,
                'company_commission' => $itemSpec['unit_commission'] ?? 0,
                'weight' => 0.2,
                'sort_order' => 0,
                'is_active' => true,
                'created_by' => $supplier->id,
                'updated_by' => $supplier->id,
            ]);

            $qty = (int) $itemSpec['quantity'];
            $unitPrice = 400.00;
            OrderItem::query()->create([
                'order_id' => $order->id,
                'product_id' => $product->id,
                'product_variant_id' => $variant->id,
                'product_name_snapshot' => $product->name,
                'variant_name_snapshot' => $variant->name,
                'quantity' => $qty,
                'unit_selling_price' => $unitPrice,
                'unit_cost_snapshot' => $itemSpec['unit_cost'] ?? 50,
                'unit_company_commission_snapshot' => $itemSpec['unit_commission'],
                'unit_weight_snapshot' => 0.2,
                'line_selling_total' => $unitPrice * $qty,
                'line_weight_total' => 0.2 * $qty,
            ]);
        }

        $courier = Courier::query()->firstOrCreate(
            ['code' => 'ROYAL'],
            ['name' => 'Royal Express', 'is_active' => true]
        );
        $courierService = CourierService::query()->firstOrCreate(
            ['courier_id' => $courier->id, 'code' => 'STANDARD'],
            [
                'name' => 'Standard Delivery',
                'external_service_id' => 'royal-standard',
                'is_active' => true,
            ]
        );

        $city = CourierCity::query()
            ->where('courier_id', $courier->id)
            ->orderBy('id')
            ->first();
        if ($city === null) {
            $city = CourierCity::query()->create([
                'courier_id' => $courier->id,
                'external_id' => 'plus-city-'.Str::random(4),
                'name' => 'Plus City',
                'city_name' => 'Colombo',
                'is_active' => true,
            ]);
        }

        $tracking = 'RA-PLUS-'.Str::upper(Str::random(8));
        $shipment = Shipment::query()->create([
            'uuid' => (string) Str::uuid(),
            'order_id' => $order->id,
            'supplier_id' => $supplier->id,
            'courier_id' => $courier->id,
            'courier_service_id' => $courierService->id,
            'courier_city_id' => $city->id,
            'tracking_number' => $tracking,
            'status' => ShipmentStatus::BOOKED,
            'weight_snapshot' => 0.5,
            'courier_fee_snapshot' => 250,
            'currency_id' => $market->currency_id,
        ]);

        $import = CourierReceiptImport::query()->create([
            'courier_service_id' => $courierService->id,
            'uploaded_by' => $reseller->id,
            'original_filename' => 'plus-'.$tracking.'.csv',
            'file_type' => 'csv',
            'stored_path' => 'testing/plus-'.$tracking.'.csv',
            'content_hash' => hash('sha256', $tracking.Str::uuid()),
            'format_id' => 'royal_express_invoice',
            'entered_order_count' => 1,
            'entered_total_collected_cod' => $cod,
            'entered_delivery_charge' => '0.00',
            'entered_net_income' => $cod,
            'file_row_count' => 1,
            'matched_count' => 1,
            'unmatched_count' => 0,
            'ambiguous_count' => 0,
            'duplicate_count' => 0,
            'previously_processed_count' => 0,
            'service_mismatch_count' => 0,
            'invalid_count' => 0,
            'status' => CourierReceiptImportStatus::CONFIRMED,
            'confirmed_at' => now(),
            'confirmed_by' => $reseller->id,
        ]);

        $row = CourierReceiptImportRow::query()->create([
            'courier_receipt_import_id' => $import->id,
            'row_number' => 1,
            'raw_tracking_number' => $tracking,
            'normalized_tracking_number' => $tracking,
            'match_result' => CourierReceiptImportRowMatchResult::MATCHED,
            'matched_order_id' => $order->id,
            'matched_shipment_id' => $shipment->id,
            'matched_order_number' => $order->order_number,
            'matched_supplier_id' => $supplier->id,
            'order_status_snapshot' => OrderStatus::DELIVERED->value,
        ]);

        return [
            'order' => $order->fresh(['items', 'market', 'currency', 'shipment']),
            'import' => $import->fresh(),
            'row' => $row->fresh(),
            'reseller' => $reseller,
            'supplier' => $supplier,
        ];
    }
}
