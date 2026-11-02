<?php

namespace Tests\Feature\Settlement;

use Carbon\CarbonImmutable;
use Feeder\Core\Enums\CourierReceiptImportRowMatchResult;
use Feeder\Core\Enums\CourierReceiptImportStatus;
use Feeder\Core\Enums\OrderPaymentMethod;
use Feeder\Core\Enums\OrderPaymentReviewStatus;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Enums\ShipmentStatus;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\CourierReceiptImport;
use Feeder\Core\Models\CourierReceiptImportRow;
use Feeder\Core\Models\Currency;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\OrderItem;
use Feeder\Core\Models\OrderPaymentSubmission;
use Feeder\Core\Models\ResellerEarningObligation;
use Feeder\Core\Models\ResellerSettlementInvoice;
use Feeder\Core\Models\ResellerSettlementInvoiceLine;
use Feeder\Core\Models\Shipment;
use Feeder\Core\Models\User;
use Feeder\Core\Services\ResellerServiceChargeService;
use Feeder\Core\Services\Settlement\ResellerEarningEligibilityEvaluator;
use Feeder\Core\Services\Settlement\ResellerEarningObligationService;
use Feeder\Core\Services\Settlement\ResellerSettlementBatchService;
use Feeder\Core\Services\Settlement\ResellerSettlementEligibilityCollector;
use Feeder\Core\Services\Settlement\ResellerSettlementFinancialCalculator;
use Feeder\Core\Services\Settlement\ResellerSettlementGenerationService;
use Feeder\Core\Services\UuidService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\UsesIsolatedSqliteResellerSettlementDatabase;
use Tests\TestCase;

/**
 * Phase 1 reseller earning calculation on isolated SQLite only.
 *
 * Never targets the shared dropshipping / UsesMysqlTestDatabase path.
 */
class ResellerEarningPhase1CalculationTest extends TestCase
{
    use UsesIsolatedSqliteResellerSettlementDatabase;

    private User $actor;

    private User $reseller;

    private Market $market;

    private Currency $currency;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        if (! extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped(
                'Phase 1 earning feature tests require pdo_sqlite for isolated :memory: SQLite. '
                .'Skipped rather than falling back to MySQL (including isolated MySQL) per Phase 1 safety rules. '
                .'Calculator coverage remains in feeder-core unit tests (no database).'
            );
        }

        $this->setUpIsolatedSqliteResellerSettlementDatabase();
        $this->extendSchemaForPhase1EarningTests();

        $default = (string) config('database.default');
        $database = (string) config("database.connections.{$default}.database");
        $this->assertSame('sqlite', $default);
        $this->assertSame(':memory:', $database);
        $this->assertNotSame('dropshipping', $database);

        config([
            'cache.default' => 'array',
            'feeder.markets.timezones.lk' => 'Asia/Colombo',
        ]);

        $this->currency = Currency::query()->create([
            'code' => 'LKR',
            'iso_code' => 'LKR',
            'is_active' => true,
        ]);
        $this->market = Market::query()->create([
            'code' => 'lk',
            'name' => 'Sri Lanka',
            'currency_id' => $this->currency->id,
            'is_active' => true,
        ]);
        $this->company = Company::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Phase1 Reseller Co',
        ]);
        DB::table('reseller_market_access')->insert([
            'uuid' => (string) Str::uuid(),
            'company_id' => $this->company->id,
            'market_id' => $this->market->id,
            'granted_by' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->actor = User::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Phase1 Actor',
            'email' => 'phase1-actor-'.Str::lower(Str::random(6)).'@example.test',
            'password' => Hash::make('password'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
        ]);
        $this->reseller = User::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Phase1 Reseller',
            'email' => 'phase1-reseller-'.Str::lower(Str::random(6)).'@example.test',
            'password' => Hash::make('password'),
            'user_type' => 'RESELLER',
            'status' => UserStatus::ACTIVE->value,
            'company_id' => $this->company->id,
        ]);

        app(ResellerServiceChargeService::class)->setDefaultCharge($this->market, '75.00');
    }

    public function test_earnings_formula_deducts_historical_supplier_cost(): void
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

        $financial = app(ResellerSettlementFinancialCalculator::class)
            ->calculateGrossResellerProfitBeforeDebt($context['order']->fresh(['items', 'paymentSubmissions']));

        // Before Phase 1: 1000 − 75 − 120 − 350 = 455 (no supplier cost)
        // After Phase 1: 1000 − 140 − 120 − 75 − 350 = 315
        $this->assertTrue($financial['calculable']);
        $this->assertSame('1000.00', $financial['cod_amount']);
        $this->assertSame('140.00', $financial['supplier_cost']);
        $this->assertSame('315.00', $financial['gross_reseller_profit']);
        $this->assertNotEquals('455.00', $financial['gross_reseller_profit']);
        $this->assertNotEquals('250.00', $financial['courier_charge']);
    }

    public function test_multiple_items_with_different_historical_costs_and_quantities(): void
    {
        $context = $this->seedDeliveredConfirmedOrder([
            'cod' => '2000.00',
            'service_charge' => '0.00',
            'courier_charge' => '0.00',
            'items' => [
                ['quantity' => 3, 'unit_commission' => '10.00', 'unit_cost' => '25.50'],
                ['quantity' => 2, 'unit_commission' => '5.00', 'unit_cost' => '100.00'],
            ],
        ]);

        $financial = app(ResellerSettlementFinancialCalculator::class)
            ->calculateGrossResellerProfitBeforeDebt($context['order']->fresh(['items', 'paymentSubmissions']));

        $this->assertSame('276.50', $financial['supplier_cost']);
        $this->assertSame('1683.50', $financial['gross_reseller_profit']);
    }

    public function test_cod_amount_source_uses_customer_payable(): void
    {
        $context = $this->seedDeliveredConfirmedOrder(['cod' => '880.25']);

        $resolved = app(ResellerSettlementFinancialCalculator::class)
            ->resolveEligibleOrderAmount($context['order']->fresh(['paymentSubmissions']));

        $this->assertTrue($resolved['calculable']);
        $this->assertSame('COD', $resolved['source']);
        $this->assertSame('880.25', $resolved['amount']);
    }

    public function test_approved_bank_transfer_amount_source(): void
    {
        $context = $this->seedDeliveredConfirmedOrder([
            'cod' => '9999.00',
            'service_charge' => '25.00',
            'courier_charge' => '30.00',
            'items' => [
                ['quantity' => 1, 'unit_commission' => '50.00', 'unit_cost' => '100.00'],
            ],
            'bank_transfers' => [
                ['status' => OrderPaymentReviewStatus::APPROVED, 'amount' => '750.00'],
            ],
        ]);

        $financial = app(ResellerSettlementFinancialCalculator::class)
            ->calculateGrossResellerProfitBeforeDebt($context['order']->fresh(['items', 'paymentSubmissions']));

        $this->assertSame('BANK_TRANSFER', $financial['eligible_amount_source']);
        $this->assertSame('750.00', $financial['cod_amount']);
        $this->assertSame('545.00', $financial['gross_reseller_profit']);
    }

    public function test_bank_transfer_without_remittance_confirmed_delivered_is_ineligible(): void
    {
        $context = $this->seedDeliveredConfirmedOrder([
            'bank_transfers' => [
                ['status' => OrderPaymentReviewStatus::APPROVED, 'amount' => '750.00'],
            ],
        ]);

        $context['order']->forceFill([
            'status' => OrderStatus::DISPATCHED,
            'delivered_at' => null,
        ])->save();

        CourierReceiptImport::query()->whereKey($context['import']->id)->update([
            'status' => CourierReceiptImportStatus::PREVIEWED->value,
            'confirmed_at' => null,
        ]);

        $evaluation = app(ResellerEarningEligibilityEvaluator::class)
            ->evaluate($context['order']->fresh(['items', 'market', 'shipment', 'paymentSubmissions']));

        $this->assertFalse($evaluation['eligible']);
        $this->assertSame('ORDER_NOT_DELIVERED', $evaluation['exclusion_code']);

        $context['order']->forceFill([
            'status' => OrderStatus::DELIVERED,
            'delivered_at' => now(),
        ])->save();

        $stillMissing = app(ResellerEarningEligibilityEvaluator::class)
            ->evaluate($context['order']->fresh(['items', 'market', 'shipment', 'paymentSubmissions']));

        $this->assertFalse($stillMissing['eligible']);
        $this->assertSame('DELIVERY_CONFIRMATION_MISSING', $stillMissing['exclusion_code']);
    }

    public function test_pending_bank_transfer_without_approved_submission_is_ineligible(): void
    {
        $context = $this->seedDeliveredConfirmedOrder([
            'bank_transfers' => [
                ['status' => OrderPaymentReviewStatus::PENDING_REVIEW, 'amount' => '750.00'],
            ],
        ]);

        $evaluation = app(ResellerEarningEligibilityEvaluator::class)
            ->evaluate($context['order']->fresh(['items', 'market', 'shipment', 'paymentSubmissions']));

        $this->assertFalse($evaluation['eligible']);
        $this->assertFalse($evaluation['calculable']);
        $this->assertSame(
            ResellerSettlementFinancialCalculator::EXCLUSION_NO_APPROVED_BANK_TRANSFER,
            $evaluation['exclusion_code']
        );
        $this->assertNull($evaluation['financial']['cod_amount'] ?? null);
        $this->assertNotSame('1000.00', $evaluation['financial']['cod_amount'] ?? null);
    }

    public function test_rejected_bank_transfer_without_approved_submission_is_ineligible(): void
    {
        $context = $this->seedDeliveredConfirmedOrder([
            'cod' => '1000.00',
            'bank_transfers' => [
                ['status' => OrderPaymentReviewStatus::REJECTED, 'amount' => '750.00'],
            ],
        ]);

        $order = $context['order']->fresh(['items', 'market', 'shipment', 'paymentSubmissions']);
        $resolved = app(ResellerSettlementFinancialCalculator::class)->resolveEligibleOrderAmount($order);
        $evaluation = app(ResellerEarningEligibilityEvaluator::class)->evaluate($order);

        $this->assertFalse($resolved['calculable']);
        $this->assertSame('BANK_TRANSFER', $resolved['source']);
        $this->assertSame(
            ResellerSettlementFinancialCalculator::EXCLUSION_NO_APPROVED_BANK_TRANSFER,
            $resolved['exclusion_code']
        );
        $this->assertFalse($evaluation['eligible']);
        $this->assertFalse($evaluation['calculable']);
        $this->assertSame(
            ResellerSettlementFinancialCalculator::EXCLUSION_NO_APPROVED_BANK_TRANSFER,
            $evaluation['exclusion_code']
        );
        $this->assertNull($evaluation['financial']['cod_amount'] ?? null);
        $this->assertNotSame('1000.00', $evaluation['financial']['cod_amount'] ?? null);
    }

    public function test_multiple_approved_transfers_produce_ambiguous_code(): void
    {
        $context = $this->seedDeliveredConfirmedOrder([
            'bank_transfers' => [
                ['status' => OrderPaymentReviewStatus::APPROVED, 'amount' => '400.00'],
                ['status' => OrderPaymentReviewStatus::APPROVED, 'amount' => '400.00'],
            ],
        ]);

        $evaluation = app(ResellerEarningEligibilityEvaluator::class)
            ->evaluate($context['order']->fresh(['items', 'market', 'shipment', 'paymentSubmissions']));

        $this->assertFalse($evaluation['eligible']);
        $this->assertSame(
            ResellerSettlementFinancialCalculator::EXCLUSION_AMBIGUOUS_APPROVED_PAYMENT,
            $evaluation['exclusion_code']
        );
    }

    public function test_invalid_approved_transfer_amount_does_not_fall_back_to_cod(): void
    {
        $context = $this->seedDeliveredConfirmedOrder([
            'cod' => '1000.00',
            'bank_transfers' => [
                ['status' => OrderPaymentReviewStatus::APPROVED, 'amount' => null],
            ],
        ]);

        $evaluation = app(ResellerEarningEligibilityEvaluator::class)
            ->evaluate($context['order']->fresh(['items', 'market', 'shipment', 'paymentSubmissions']));

        $this->assertFalse($evaluation['eligible']);
        $this->assertSame(
            ResellerSettlementFinancialCalculator::EXCLUSION_INVALID_APPROVED_PAYMENT_AMOUNT,
            $evaluation['exclusion_code']
        );
        $this->assertNull($evaluation['financial']['cod_amount'] ?? null);
    }

    public function test_missing_supplier_cost_makes_whole_order_non_calculable(): void
    {
        $context = $this->seedDeliveredConfirmedOrder([
            'items' => [
                ['quantity' => 1, 'unit_commission' => '20.00', 'unit_cost' => '10.00'],
                ['quantity' => 1, 'unit_commission' => '20.00', 'unit_cost' => null],
            ],
        ]);

        $evaluation = app(ResellerEarningEligibilityEvaluator::class)
            ->evaluate($context['order']->fresh(['items', 'market', 'shipment', 'paymentSubmissions']));

        $this->assertFalse($evaluation['calculable']);
        $this->assertSame(
            ResellerSettlementFinancialCalculator::EXCLUSION_INVALID_SUPPLIER_COST_SNAPSHOT,
            $evaluation['exclusion_code']
        );
    }

    public function test_valid_zero_supplier_cost_snapshots_are_allowed(): void
    {
        $context = $this->seedDeliveredConfirmedOrder([
            'cod' => '200.00',
            'service_charge' => '10.00',
            'courier_charge' => '20.00',
            'items' => [
                ['quantity' => 2, 'unit_commission' => '15.00', 'unit_cost' => '0.00'],
            ],
        ]);

        $financial = app(ResellerSettlementFinancialCalculator::class)
            ->calculateGrossResellerProfitBeforeDebt($context['order']->fresh(['items', 'paymentSubmissions']));

        $this->assertTrue($financial['calculable']);
        $this->assertSame('0.00', $financial['supplier_cost']);
        $this->assertSame('140.00', $financial['gross_reseller_profit']);
    }

    public function test_currency_separation_idempotency_and_invoice_snapshot_immutability(): void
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

        $service = app(ResellerEarningObligationService::class);
        $first = $service->recordEarningForConfirmedDelivery(
            $context['order']->fresh(['items', 'market', 'currency', 'shipment', 'paymentSubmissions']),
            $context['import'],
            $context['row'],
            (int) $this->actor->id,
        );
        $second = $service->recordEarningForConfirmedDelivery(
            $context['order']->fresh(['items', 'market', 'currency', 'shipment', 'paymentSubmissions']),
            $context['import'],
            $context['row'],
            (int) $this->actor->id,
        );

        $this->assertTrue($first['created']);
        $this->assertFalse($second['created']);
        $this->assertSame($first['obligation']?->id, $second['obligation']?->id);
        $this->assertSame('315.00', number_format((float) $first['obligation']->gross_reseller_profit, 2, '.', ''));
        $this->assertSame('140.00', number_format((float) $first['obligation']->supplier_cost_snapshot, 2, '.', ''));
        $this->assertSame('LKR', $first['obligation']->currency_code_snapshot);

        $usd = Currency::query()->create([
            'code' => 'USD',
            'iso_code' => 'USD',
        ]);
        $usdMarket = Market::query()->create([
            'code' => 'my',
            'currency_id' => $usd->id,
            'is_active' => true,
        ]);
        config(['feeder.markets.timezones.my' => 'Asia/Kuala_Lumpur']);

        $usdContext = $this->seedDeliveredConfirmedOrder([
            'cod' => '100.00',
            'service_charge' => '5.00',
            'courier_charge' => '10.00',
            'items' => [
                ['quantity' => 1, 'unit_commission' => '5.00', 'unit_cost' => '20.00'],
            ],
            'market' => $usdMarket,
            'currency' => $usd,
            'currency_code' => 'USD',
        ]);

        $usdResult = $service->recordEarningForConfirmedDelivery(
            $usdContext['order']->fresh(['items', 'market', 'currency', 'shipment', 'paymentSubmissions']),
            $usdContext['import'],
            $usdContext['row'],
            (int) $this->actor->id,
        );
        $this->assertTrue($usdResult['created']);
        $this->assertSame('USD', $usdResult['obligation']->currency_code_snapshot);
        $this->assertSame('60.00', number_format((float) $usdResult['obligation']->gross_reseller_profit, 2, '.', ''));

        $batch = app(ResellerSettlementBatchService::class)->createOrGetDailyBatch(
            $this->market,
            $this->actor,
            CarbonImmutable::parse(
                $first['obligation']->business_date->format('Y-m-d').' 12:00:00',
                'Asia/Colombo',
            ),
        );
        app(ResellerSettlementGenerationService::class)->generate($batch);

        $line = ResellerSettlementInvoiceLine::query()
            ->where('earning_obligation_id', $first['obligation']->id)
            ->firstOrFail();
        $originalGross = number_format((float) $line->gross_reseller_profit, 2, '.', '');
        $originalCod = number_format((float) $line->cod_amount_snapshot, 2, '.', '');

        // Mutate live order financials after invoice snapshot — invoice must stay frozen.
        $context['order']->forceFill([
            'customer_payable_amount' => '1.00',
            'reseller_service_charge_snapshot' => '1.00',
        ])->save();
        OrderItem::query()->where('order_id', $context['order']->id)->update([
            'unit_cost_snapshot' => '1.00',
        ]);

        $line->refresh();
        $this->assertSame($originalGross, number_format((float) $line->gross_reseller_profit, 2, '.', ''));
        $this->assertSame($originalCod, number_format((float) $line->cod_amount_snapshot, 2, '.', ''));
        $this->assertSame('315.00', $originalGross);

        $invoice = ResellerSettlementInvoice::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame('LKR', $invoice->currency_code_snapshot);
        $this->assertSame(0, ResellerSettlementInvoiceLine::query()
            ->where('earning_obligation_id', $usdResult['obligation']->id)
            ->count());
    }

    public function test_missing_order_service_charge_snapshot_uses_lkr_default_exactly_once(): void
    {
        $context = $this->seedDeliveredConfirmedOrder([
            'cod' => '1000.00',
            'service_charge' => null,
            'courier_charge' => '120.00',
            'items' => [
                ['quantity' => 2, 'unit_commission' => '150.00', 'unit_cost' => '50.00'],
                ['quantity' => 1, 'unit_commission' => '50.00', 'unit_cost' => '40.00'],
            ],
        ]);

        $this->assertNull($context['order']->fresh()->getAttributes()['reseller_service_charge_snapshot'] ?? null);

        $service = app(ResellerEarningObligationService::class);
        $first = $service->recordEarningForConfirmedDelivery(
            $context['order']->fresh(['items', 'market', 'currency', 'shipment', 'paymentSubmissions']),
            $context['import'],
            $context['row'],
            (int) $this->actor->id,
        );
        $second = $service->recordEarningForConfirmedDelivery(
            $context['order']->fresh(['items', 'market', 'currency', 'shipment', 'paymentSubmissions']),
            $context['import'],
            $context['row'],
            (int) $this->actor->id,
        );

        $this->assertTrue($first['created']);
        $this->assertFalse($second['created']);
        $this->assertSame($first['obligation']?->id, $second['obligation']?->id);
        $this->assertSame('75.00', (string) $context['order']->fresh()->reseller_service_charge_snapshot);
        $this->assertSame('75.00', number_format((float) $first['obligation']->service_charge_snapshot, 2, '.', ''));
        $this->assertSame('315.00', number_format((float) $first['obligation']->gross_reseller_profit, 2, '.', ''));
        $this->assertSame(1, ResellerEarningObligation::query()->where('order_id', $context['order']->id)->count());
    }

    public function test_reseller_zero_override_and_default_change_do_not_rewrite_existing_earning_snapshot(): void
    {
        $charges = app(ResellerServiceChargeService::class);
        $charges->setResellerOverride($this->reseller->fresh(['company.allowedMarkets']), $this->market, '0.00');

        $context = $this->seedDeliveredConfirmedOrder([
            'cod' => '1000.00',
            'service_charge' => null,
            'courier_charge' => '120.00',
            'items' => [
                ['quantity' => 2, 'unit_commission' => '150.00', 'unit_cost' => '50.00'],
                ['quantity' => 1, 'unit_commission' => '50.00', 'unit_cost' => '40.00'],
            ],
        ]);

        $service = app(ResellerEarningObligationService::class);
        $created = $service->recordEarningForConfirmedDelivery(
            $context['order']->fresh(['items', 'market', 'currency', 'shipment', 'paymentSubmissions']),
            $context['import'],
            $context['row'],
            (int) $this->actor->id,
        );

        $this->assertTrue($created['created']);
        $this->assertSame('0.00', number_format((float) $created['obligation']->service_charge_snapshot, 2, '.', ''));
        // 1000 − 140 − 120 − 0 − 350 = 390
        $this->assertSame('390.00', number_format((float) $created['obligation']->gross_reseller_profit, 2, '.', ''));

        $charges->setDefaultCharge($this->market, '99.00');
        $charges->setResellerOverride($this->reseller->fresh(['company.allowedMarkets']), $this->market, '40.00');

        $retry = $service->recordEarningForConfirmedDelivery(
            $context['order']->fresh(['items', 'market', 'currency', 'shipment', 'paymentSubmissions']),
            $context['import'],
            $context['row'],
            (int) $this->actor->id,
        );

        $this->assertFalse($retry['created']);
        $this->assertSame('0.00', number_format((float) $retry['obligation']->service_charge_snapshot, 2, '.', ''));
        $this->assertSame('0.00', (string) $context['order']->fresh()->reseller_service_charge_snapshot);
        $this->assertSame(1, ResellerEarningObligation::query()->where('order_id', $context['order']->id)->count());
    }

    public function test_existing_null_supplier_cost_snapshot_is_handled_safely(): void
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

        $legacy = ResellerEarningObligation::query()->create([
            'uuid' => UuidService::generate(),
            'obligation_number' => 'REO-LEGACY-'.$context['order']->id,
            'reseller_id' => $this->reseller->id,
            'reseller_company_id' => $this->company->id,
            'order_id' => $context['order']->id,
            'market_id' => $this->market->id,
            'currency_id' => $this->currency->id,
            'currency_code_snapshot' => 'LKR',
            'business_date' => now('Asia/Colombo')->toDateString(),
            'cod_amount_snapshot' => '1000.00',
            'supplier_cost_snapshot' => null,
            'service_charge_snapshot' => '75.00',
            'courier_charge_snapshot' => '120.00',
            'company_commission_snapshot' => '350.00',
            'gross_reseller_profit' => '455.00',
            'courier_receipt_import_id' => $context['import']->id,
            'courier_receipt_import_row_id' => $context['row']->id,
            'source_type' => ResellerEarningObligation::SOURCE_COURIER_RECEIPT_CONFIRMATION,
            'source_idempotency_key' => ResellerEarningObligationService::earningIdempotencyKey((int) $context['order']->id),
            'recorded_by' => $this->actor->id,
        ]);

        $result = app(ResellerEarningObligationService::class)->recordEarningForConfirmedDelivery(
            $context['order']->fresh(['items', 'market', 'currency', 'shipment', 'paymentSubmissions']),
            $context['import'],
            $context['row'],
            (int) $this->actor->id,
        );

        $this->assertFalse($result['created']);
        $this->assertSame($legacy->id, $result['obligation']?->id);
        $this->assertNull($result['obligation']->getAttributes()['supplier_cost_snapshot'] ?? null);
        $this->assertSame('455.00', number_format((float) $result['obligation']->gross_reseller_profit, 2, '.', ''));

        $collector = app(ResellerSettlementEligibilityCollector::class);
        $batch = app(ResellerSettlementBatchService::class)->createOrGetDailyBatch(
            $this->market,
            $this->actor,
            CarbonImmutable::parse($legacy->business_date->format('Y-m-d').' 12:00:00', 'Asia/Colombo'),
        );
        $collected = $collector->collect($batch, $this->market);
        $this->assertCount(1, $collected['payable_candidates']);
        $this->assertSame('455.00', $collected['payable_candidates'][0]['gross_reseller_profit']);
    }

    private function extendSchemaForPhase1EarningTests(): void
    {
        // Base isolated schema already includes orders.order_type; only add Phase 1 columns.
        Schema::table('orders', function (Blueprint $table) {
            if (! Schema::hasColumn('orders', 'currency_code_snapshot')) {
                $table->string('currency_code_snapshot', 3)->nullable();
            }
            if (! Schema::hasColumn('orders', 'reseller_company_id')) {
                $table->unsignedBigInteger('reseller_company_id')->nullable();
            }
            if (! Schema::hasColumn('orders', 'customer_payable_amount')) {
                $table->decimal('customer_payable_amount', 15, 2)->nullable();
            }
            if (! Schema::hasColumn('orders', 'reseller_service_charge_snapshot')) {
                $table->decimal('reseller_service_charge_snapshot', 15, 2)->nullable();
            }
            if (! Schema::hasColumn('orders', 'reseller_courier_charge_snapshot')) {
                $table->decimal('reseller_courier_charge_snapshot', 15, 2)->nullable();
            }
            if (! Schema::hasColumn('orders', 'courier_fee_amount')) {
                $table->decimal('courier_fee_amount', 15, 2)->nullable();
            }
            if (! Schema::hasColumn('orders', 'delivered_at')) {
                $table->timestamp('delivered_at')->nullable();
            }
        });

        if (! Schema::hasColumn('markets', 'name')) {
            Schema::table('markets', function (Blueprint $table) {
                $table->string('name')->nullable();
            });
        }

        Schema::table('currencies', function (Blueprint $table) {
            if (! Schema::hasColumn('currencies', 'iso_code')) {
                $table->string('iso_code', 3)->nullable();
            }
            if (! Schema::hasColumn('currencies', 'uuid')) {
                $table->string('uuid', 10)->nullable();
            }
            if (! Schema::hasColumn('currencies', 'is_active')) {
                $table->boolean('is_active')->default(true);
            }
        });

        if (! Schema::hasTable('reseller_market_service_charge_overrides')) {
            Schema::create('reseller_market_service_charge_overrides', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('market_id');
                $table->decimal('amount', 15, 2)->nullable();
                $table->timestamps();
                $table->unique(['user_id', 'market_id']);
            });
        }

        if (! Schema::hasTable('reseller_market_access')) {
            Schema::create('reseller_market_access', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->unsignedBigInteger('company_id');
                $table->unsignedBigInteger('market_id');
                $table->unsignedBigInteger('granted_by')->nullable();
                $table->timestamps();
                $table->unique(['company_id', 'market_id']);
            });
        }

        if (! Schema::hasTable('order_items')) {
            Schema::create('order_items', function (Blueprint $table) {
                $table->id();
                $table->string('uuid', 36)->nullable();
                $table->unsignedBigInteger('order_id');
                $table->unsignedInteger('quantity')->default(1);
                $table->decimal('unit_cost_snapshot', 15, 2)->nullable();
                $table->decimal('unit_company_commission_snapshot', 15, 2)->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('order_payment_submissions')) {
            Schema::create('order_payment_submissions', function (Blueprint $table) {
                $table->id();
                $table->string('uuid', 36)->unique();
                $table->unsignedBigInteger('order_id');
                $table->string('method', 30);
                $table->string('review_status', 30);
                $table->decimal('amount', 15, 2)->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('shipments')) {
            Schema::create('shipments', function (Blueprint $table) {
                $table->id();
                $table->string('uuid', 36)->nullable();
                $table->unsignedBigInteger('order_id');
                $table->unsignedBigInteger('courier_service_id')->nullable();
                $table->string('tracking_number')->nullable();
                $table->string('status')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('courier_receipt_imports')) {
            Schema::create('courier_receipt_imports', function (Blueprint $table) {
                $table->id();
                $table->string('uuid', 36)->nullable();
                $table->unsignedBigInteger('courier_service_id')->nullable();
                $table->string('status', 30)->nullable();
                $table->timestamp('confirmed_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('courier_receipt_import_rows')) {
            Schema::create('courier_receipt_import_rows', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('courier_receipt_import_id');
                $table->unsignedInteger('row_number')->default(1);
                $table->string('normalized_tracking_number')->nullable();
                $table->unsignedBigInteger('matched_order_id')->nullable();
                $table->unsignedBigInteger('matched_shipment_id')->nullable();
                $table->string('match_result', 30)->nullable();
                $table->timestamps();
            });
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{order: Order, import: CourierReceiptImport, row: CourierReceiptImportRow}
     */
    private function seedDeliveredConfirmedOrder(array $overrides = []): array
    {
        /** @var Market $market */
        $market = $overrides['market'] ?? $this->market;
        /** @var Currency $currency */
        $currency = $overrides['currency'] ?? $this->currency;
        $currencyCode = (string) ($overrides['currency_code'] ?? 'LKR');

        $order = Order::query()->create([
            'uuid' => UuidService::generate(),
            'order_number' => 'ORD-P1-'.Str::upper(Str::random(6)),
            'reseller_id' => $this->reseller->id,
            'reseller_company_id' => $this->company->id,
            'market_id' => $market->id,
            'currency_id' => $currency->id,
            'currency_code_snapshot' => $currencyCode,
            'status' => OrderStatus::DELIVERED->value,
            'customer_payable_amount' => $overrides['cod'] ?? '1000.00',
            'reseller_service_charge_snapshot' => array_key_exists('service_charge', $overrides)
                ? $overrides['service_charge']
                : '75.00',
            'reseller_courier_charge_snapshot' => array_key_exists('courier_charge', $overrides)
                ? $overrides['courier_charge']
                : '120.00',
            'courier_fee_amount' => '250.00',
            'delivered_at' => now(),
        ]);

        $items = $overrides['items'] ?? [
            ['quantity' => 2, 'unit_commission' => '150.00', 'unit_cost' => '50.00'],
            ['quantity' => 1, 'unit_commission' => '50.00', 'unit_cost' => '40.00'],
        ];

        foreach ($items as $item) {
            OrderItem::query()->create([
                'order_id' => $order->id,
                'quantity' => (int) $item['quantity'],
                'unit_cost_snapshot' => $item['unit_cost'] ?? null,
                'unit_company_commission_snapshot' => $item['unit_commission'] ?? null,
            ]);
        }

        foreach ($overrides['bank_transfers'] ?? [] as $transfer) {
            OrderPaymentSubmission::query()->create([
                'uuid' => (string) Str::uuid(),
                'order_id' => $order->id,
                'method' => OrderPaymentMethod::BANK_TRANSFER->value,
                'review_status' => ($transfer['status'] instanceof OrderPaymentReviewStatus
                    ? $transfer['status']
                    : OrderPaymentReviewStatus::from((string) $transfer['status']))->value,
                'amount' => $transfer['amount'] ?? null,
            ]);
        }

        $tracking = 'TRK-P1-'.Str::upper(Str::random(8));
        $shipment = Shipment::query()->create([
            'uuid' => UuidService::generate(),
            'order_id' => $order->id,
            'courier_service_id' => 1,
            'tracking_number' => $tracking,
            'status' => ShipmentStatus::BOOKED->value,
        ]);

        $import = CourierReceiptImport::query()->create([
            'courier_service_id' => 1,
            'status' => CourierReceiptImportStatus::CONFIRMED->value,
            'confirmed_at' => now(),
        ]);

        $row = CourierReceiptImportRow::query()->create([
            'courier_receipt_import_id' => $import->id,
            'row_number' => 1,
            'normalized_tracking_number' => $tracking,
            'match_result' => CourierReceiptImportRowMatchResult::MATCHED->value,
            'matched_order_id' => $order->id,
            'matched_shipment_id' => $shipment->id,
        ]);

        return [
            'order' => $order->fresh(['items', 'market', 'currency', 'shipment', 'paymentSubmissions']),
            'import' => $import->fresh(),
            'row' => $row->fresh(),
        ];
    }
}
