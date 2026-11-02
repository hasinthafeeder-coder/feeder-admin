<?php

namespace Tests\Feature\Finance;

use App\Services\Finance\AdminFinancialOverviewService;
use Feeder\Core\Models\FinancialPaymentCycle;
use Feeder\Core\Models\FinancialSummaryContribution;
use Feeder\Core\Services\Finance\FinancialDailySummaryUpdater;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Next Payment must use one payable-cycle population across income, courier, and
 * service charge, and orphan OPEN cycles must roll over only when both sides are
 * fully paid. Scratch MySQL only — never mutates shared dropshipping.
 */
class NextPaymentCycleConsistencyTest extends TestCase
{
    private const SCRATCH_DATABASE = 'feeder_next_payment_cycle_consistency_test';

    protected function setUp(): void
    {
        parent::setUp();

        $server = new \PDO('mysql:host=127.0.0.1;port=3306', 'root', 'admin');
        $server->exec('DROP DATABASE IF EXISTS '.self::SCRATCH_DATABASE);
        $server->exec('CREATE DATABASE '.self::SCRATCH_DATABASE);

        config([
            'database.default' => 'mysql',
            'database.connections.mysql.url' => null,
            'database.connections.mysql.host' => '127.0.0.1',
            'database.connections.mysql.port' => '3306',
            'database.connections.mysql.database' => self::SCRATCH_DATABASE,
            'database.connections.mysql.username' => 'root',
            'database.connections.mysql.password' => 'admin',
        ]);
        DB::purge('mysql');
        DB::reconnect('mysql');

        $this->createTables();
        $this->seedMarkets();
    }

    protected function tearDown(): void
    {
        DB::purge('mysql');
        (new \PDO('mysql:host=127.0.0.1;port=3306', 'root', 'admin'))
            ->exec('DROP DATABASE IF EXISTS '.self::SCRATCH_DATABASE);
        parent::tearDown();
    }

    public function test_unclaimed_orders_with_differing_cra_and_earning_dates_stay_in_same_next_population(): void
    {
        $this->seedFullyPaidTerminalBatches('2026-10-25');
        $this->seedUnclaimedRemittanceWithSkewedEarning(
            orderId: 13440,
            remittanceDate: '2026-10-23',
            earningDate: '2026-10-28',
            net: '1500.00',
            charge: '700.00',
            service: '75.00',
        );

        $next = app(AdminFinancialOverviewService::class)->overviewCards()['modes']['next'];

        $this->assertSame(1500.0, $this->amount($next['income'], 'LKR'));
        $this->assertSame(700.0, $this->amount($next['courier'], 'LKR'));
        $this->assertSame(75.0, $this->amount($next['service_charge'], 'LKR'));
        $this->assertSame('0.00', (string) ($next['supplier']['currencies']['LKR']['amount'] ?? '0.00'));
        $this->assertSame('0.00', (string) ($next['reseller']['currencies']['LKR']['amount'] ?? '0.00'));
    }

    public function test_next_income_and_courier_include_applied_remittance_without_earning_obligation(): void
    {
        $this->seedFullyPaidTerminalBatches('2026-10-25');

        DB::table('orders')->insert([
            'id' => 501,
            'market_id' => 1,
            'currency_id' => 1,
            'customer_payable_amount' => 1900,
            'reseller_id' => 1,
        ]);
        DB::table('courier_remittance_applications')->insert([
            'order_id' => 501,
            'courier_receipt_import_id' => 501,
            'business_date' => '2026-10-28',
            'currency_code' => 'LKR',
            'gross_remittance_amount' => '1900.00',
            'courier_charge_amount' => '425.00',
            'net_remittance_amount' => '1475.00',
        ]);
        // Returned-style remittance must not appear: no CRA row is created for returns in
        // production; seed only the delivered application above.

        $next = app(AdminFinancialOverviewService::class)->overviewCards()['modes']['next'];

        $this->assertSame(1900.0, $this->amount($next['income'], 'LKR'));
        $this->assertSame(425.0, $this->amount($next['courier'], 'LKR'));
        $this->assertSame('0.00', (string) ($next['service_charge']['currencies']['LKR']['amount'] ?? '0.00'));
    }

    public function test_missing_service_contributions_do_not_zero_live_next_service_charge(): void
    {
        $this->seedFullyPaidTerminalBatches('2026-10-25');
        $this->seedUnclaimedRemittanceWithSkewedEarning(
            orderId: 200,
            remittanceDate: '2026-10-20',
            earningDate: '2026-10-28',
            net: '100.00',
            charge: '10.00',
            service: '5.00',
        );

        // CRA-only summary contributions on an orphan OPEN cycle (no service metric).
        $cycleId = (int) DB::table('financial_payment_cycles')->insertGetId([
            'market_id' => 1,
            'currency_code' => 'LKR',
            'status' => 'OPEN',
            'open_slot' => 1,
            'opened_at' => '2026-10-28 12:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $summaryId = (int) DB::table('financial_daily_summaries')->insertGetId([
            'payment_cycle_id' => $cycleId,
            'market_id' => 1,
            'currency_code' => 'LKR',
            'business_date' => '2026-10-20',
            'total_income' => 100,
            'total_income_row_count' => 1,
            'courier_charges' => 10,
            'courier_charges_row_count' => 1,
            'service_charge' => null,
            'service_charge_row_count' => 0,
            'company_profit_status' => 'incomplete',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $applicationId = (int) DB::table('courier_remittance_applications')->where('order_id', 200)->value('id');
        DB::table('financial_summary_contributions')->insert([
            [
                'daily_summary_id' => $summaryId,
                'payment_cycle_id' => $cycleId,
                'metric' => FinancialSummaryContribution::METRIC_INCOME,
                'source_type' => FinancialSummaryContribution::SOURCE_COURIER_REMITTANCE,
                'source_id' => $applicationId,
                'order_id' => 200,
                'amount' => 100,
                'amount_present' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'daily_summary_id' => $summaryId,
                'payment_cycle_id' => $cycleId,
                'metric' => FinancialSummaryContribution::METRIC_COURIER,
                'source_type' => FinancialSummaryContribution::SOURCE_COURIER_REMITTANCE,
                'source_id' => $applicationId,
                'order_id' => 200,
                'amount' => 10,
                'amount_present' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $next = app(AdminFinancialOverviewService::class)->overviewCards()['modes']['next'];

        // Next ignores incomplete open-cycle summary preference and keeps one live population.
        $this->assertSame(100.0, $this->amount($next['income'], 'LKR'));
        $this->assertSame(10.0, $this->amount($next['courier'], 'LKR'));
        $this->assertSame(5.0, $this->amount($next['service_charge'], 'LKR'));
    }

    public function test_fully_paid_batches_roll_over_orphan_open_cycle_without_inventing_amounts(): void
    {
        $this->seedFullyPaidTerminalBatches('2026-10-25');
        $this->seedUnclaimedRemittanceWithSkewedEarning(
            orderId: 300,
            remittanceDate: '2026-10-22',
            earningDate: '2026-10-28',
            net: '50.00',
            charge: '5.00',
            service: '3.00',
        );

        $orphanId = (int) DB::table('financial_payment_cycles')->insertGetId([
            'market_id' => 1,
            'currency_code' => 'LKR',
            'status' => 'OPEN',
            'open_slot' => 1,
            'opened_at' => '2026-10-28 12:00:00',
            'supplier_batch_id' => null,
            'reseller_batch_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('financial_daily_summaries')->insert([
            'payment_cycle_id' => $orphanId,
            'market_id' => 1,
            'currency_code' => 'LKR',
            'business_date' => '2026-10-22',
            'total_income' => 50,
            'total_income_row_count' => 1,
            'courier_charges' => 5,
            'courier_charges_row_count' => 1,
            'company_profit_status' => 'incomplete',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $closed = app(FinancialDailySummaryUpdater::class)->reconcileOpenCyclesAgainstFullyPaidSettlements();

        $this->assertSame(1, $closed);
        $this->assertSame('CLOSED', FinancialPaymentCycle::query()->whereKey($orphanId)->value('status'));
        $this->assertSame(86, (int) FinancialPaymentCycle::query()->whereKey($orphanId)->value('supplier_batch_id'));
        $this->assertSame(53, (int) FinancialPaymentCycle::query()->whereKey($orphanId)->value('reseller_batch_id'));

        $open = FinancialPaymentCycle::query()->where('status', 'OPEN')->where('currency_code', 'LKR')->first();
        $this->assertNotNull($open);
        $this->assertNotSame($orphanId, (int) $open->id);
        $this->assertSame(0, DB::table('financial_daily_summaries')->where('payment_cycle_id', $open->id)->count());

        // Idempotent: fresh empty open cycle is not closed again.
        $this->assertSame(0, app(FinancialDailySummaryUpdater::class)->reconcileOpenCyclesAgainstFullyPaidSettlements());
        $this->assertSame(1, FinancialPaymentCycle::query()->where('status', 'OPEN')->where('currency_code', 'LKR')->count());
    }

    public function test_partial_reseller_payment_and_locked_unpaid_do_not_close_cycle(): void
    {
        DB::table('supplier_settlement_batches')->insert([
            'id' => 86, 'market_id' => 1, 'settlement_date' => '2026-10-25', 'status' => 'LOCKED', 'voided_at' => null,
        ]);
        DB::table('supplier_settlement_invoices')->insert([
            'batch_id' => 86, 'instruction_status' => 'ACTIVE', 'payment_status' => 'PAID',
            'currency_code_snapshot' => 'LKR', 'payable_total' => 100,
        ]);
        DB::table('reseller_settlement_batches')->insert([
            'id' => 53, 'market_id' => 1, 'settlement_date' => '2026-10-25', 'status' => 'LOCKED', 'voided_at' => null,
        ]);
        DB::table('reseller_settlement_invoices')->insert([
            'batch_id' => 53, 'instruction_status' => 'ACTIVE', 'currency_code_snapshot' => 'LKR',
            'net_payable' => 80, 'outstanding_balance' => 40,
        ]);

        $orphanId = (int) DB::table('financial_payment_cycles')->insertGetId([
            'market_id' => 1,
            'currency_code' => 'LKR',
            'status' => 'OPEN',
            'open_slot' => 1,
            'opened_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('financial_daily_summaries')->insert([
            'payment_cycle_id' => $orphanId,
            'market_id' => 1,
            'currency_code' => 'LKR',
            'business_date' => '2026-10-22',
            'total_income' => 10,
            'total_income_row_count' => 1,
            'company_profit_status' => 'incomplete',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(0, app(FinancialDailySummaryUpdater::class)->reconcileOpenCyclesAgainstFullyPaidSettlements());
        $this->assertSame('OPEN', FinancialPaymentCycle::query()->whereKey($orphanId)->value('status'));

        DB::table('reseller_settlement_invoices')->where('batch_id', 53)->update(['outstanding_balance' => 0]);
        DB::table('supplier_settlement_invoices')->where('batch_id', 86)->update(['payment_status' => 'UNPAID']);

        $this->assertSame(0, app(FinancialDailySummaryUpdater::class)->reconcileOpenCyclesAgainstFullyPaidSettlements());
        $this->assertSame('OPEN', FinancialPaymentCycle::query()->whereKey($orphanId)->value('status'));
    }

    public function test_next_return_charges_exclude_debts_claimed_on_active_minus_deduction_lines(): void
    {
        $this->seedFullyPaidTerminalBatches('2026-10-25');

        DB::table('reseller_debt_obligations')->insert([
            [
                'id' => 1,
                'obligation_type' => 'RETURN_FINE',
                'order_id' => 501,
                'fine_condition' => 'BASE',
                'effective_date' => '2026-10-28',
                'currency_code_snapshot' => 'LKR',
                'original_amount' => 15,
                'outstanding_amount' => 15,
            ],
            [
                'id' => 2,
                'obligation_type' => 'RETURN_FINE',
                'order_id' => 502,
                'fine_condition' => 'BASE',
                'effective_date' => '2026-10-28',
                'currency_code_snapshot' => 'LKR',
                'original_amount' => 15,
                'outstanding_amount' => 15,
            ],
            [
                'id' => 3,
                'obligation_type' => 'RETURN_FINE',
                'order_id' => 503,
                'fine_condition' => 'BASE',
                'effective_date' => '2026-10-28',
                'currency_code_snapshot' => 'LKR',
                'original_amount' => 15,
                'outstanding_amount' => 0,
            ],
        ]);

        DB::table('reseller_settlement_batches')->insert([
            'id' => 160,
            'market_id' => 1,
            'settlement_date' => '2026-10-28',
            'status' => 'LOCKED',
            'voided_at' => null,
        ]);
        DB::table('reseller_settlement_deduction_lines')->insert([
            'batch_id' => 160,
            'debt_obligation_id' => 1,
            'outstanding_amount_snapshot' => 15,
        ]);

        $next = app(AdminFinancialOverviewService::class)->overviewCards()['modes']['next']['fine_return']['currencies']['LKR'];

        // Claimed-on-MINUS debt 1 excluded; paid debt 3 excluded; unclaimed unpaid debt 2 remains.
        $this->assertSame(15.0, (float) ($next['return']['amount'] ?? 0));
        $this->assertSame(15.0, (float) ($next['combined'] ?? 0));
        $this->assertSame('0.00', (string) ($next['fine']['amount'] ?? '0.00'));
    }

    public function test_voided_minus_claim_does_not_hide_unpaid_return_charge(): void
    {
        $this->seedFullyPaidTerminalBatches('2026-10-25');

        DB::table('reseller_debt_obligations')->insert([
            'id' => 10,
            'obligation_type' => 'RETURN_FINE',
            'order_id' => 510,
            'fine_condition' => 'BASE',
            'effective_date' => '2026-10-28',
            'currency_code_snapshot' => 'LKR',
            'original_amount' => 15,
            'outstanding_amount' => 15,
        ]);
        DB::table('reseller_settlement_batches')->insert([
            'id' => 161,
            'market_id' => 1,
            'settlement_date' => '2026-10-28',
            'status' => 'LOCKED',
            'voided_at' => '2026-10-28 18:00:00',
        ]);
        DB::table('reseller_settlement_deduction_lines')->insert([
            'batch_id' => 161,
            'debt_obligation_id' => 10,
            'outstanding_amount_snapshot' => 15,
        ]);

        $next = app(AdminFinancialOverviewService::class)->overviewCards()['modes']['next']['fine_return']['currencies']['LKR'];

        $this->assertSame(15.0, (float) ($next['return']['amount'] ?? 0));
        $this->assertSame(15.0, (float) ($next['combined'] ?? 0));
    }

    public function test_lkr_and_myr_next_populations_stay_separate(): void
    {
        $this->seedFullyPaidTerminalBatches('2026-10-25');
        DB::table('supplier_settlement_batches')->insert([
            'id' => 87, 'market_id' => 2, 'settlement_date' => '2026-10-25', 'status' => 'LOCKED', 'voided_at' => null,
        ]);
        DB::table('supplier_settlement_invoices')->insert([
            'batch_id' => 87, 'instruction_status' => 'ACTIVE', 'payment_status' => 'PAID',
            'currency_code_snapshot' => 'MYR', 'payable_total' => 1,
        ]);
        DB::table('reseller_settlement_batches')->insert([
            'id' => 54, 'market_id' => 2, 'settlement_date' => '2026-10-25', 'status' => 'LOCKED', 'voided_at' => null,
        ]);
        DB::table('reseller_settlement_invoices')->insert([
            'batch_id' => 54, 'instruction_status' => 'ACTIVE', 'currency_code_snapshot' => 'MYR',
            'net_payable' => 1, 'outstanding_balance' => 0,
        ]);

        $this->seedUnclaimedRemittanceWithSkewedEarning(
            orderId: 401,
            remittanceDate: '2026-10-20',
            earningDate: '2026-10-28',
            net: '200.00',
            charge: '20.00',
            service: '8.00',
            currency: 'LKR',
            marketId: 1,
        );
        $this->seedUnclaimedRemittanceWithSkewedEarning(
            orderId: 402,
            remittanceDate: '2026-10-20',
            earningDate: '2026-10-28',
            net: '40.00',
            charge: '4.00',
            service: '2.00',
            currency: 'MYR',
            marketId: 2,
        );

        $next = app(AdminFinancialOverviewService::class)->overviewCards()['modes']['next'];

        $this->assertSame(200.0, $this->amount($next['income'], 'LKR'));
        $this->assertSame(40.0, $this->amount($next['income'], 'MYR'));
        $this->assertSame(8.0, $this->amount($next['service_charge'], 'LKR'));
        $this->assertSame(2.0, $this->amount($next['service_charge'], 'MYR'));
    }

    private function seedFullyPaidTerminalBatches(string $settlementDate): void
    {
        DB::table('supplier_settlement_batches')->insert([
            'id' => 86, 'market_id' => 1, 'settlement_date' => $settlementDate, 'status' => 'LOCKED', 'voided_at' => null,
        ]);
        DB::table('supplier_settlement_invoices')->insert([
            'batch_id' => 86, 'instruction_status' => 'ACTIVE', 'payment_status' => 'PAID',
            'currency_code_snapshot' => 'LKR', 'payable_total' => 1000,
        ]);
        DB::table('reseller_settlement_batches')->insert([
            'id' => 53, 'market_id' => 1, 'settlement_date' => $settlementDate, 'status' => 'LOCKED', 'voided_at' => null,
        ]);
        DB::table('reseller_settlement_invoices')->insert([
            ['batch_id' => 53, 'instruction_status' => 'ACTIVE', 'currency_code_snapshot' => 'LKR', 'net_payable' => 100, 'outstanding_balance' => 0],
            ['batch_id' => 53, 'instruction_status' => 'ACTIVE', 'currency_code_snapshot' => 'LKR', 'net_payable' => 200, 'outstanding_balance' => 0],
        ]);
    }

    private function seedUnclaimedRemittanceWithSkewedEarning(
        int $orderId,
        string $remittanceDate,
        string $earningDate,
        string $net,
        string $charge,
        string $service,
        string $currency = 'LKR',
        int $marketId = 1,
    ): void {
        DB::table('orders')->insert([
            'id' => $orderId,
            'market_id' => $marketId,
            'currency_id' => $currency === 'LKR' ? 1 : 2,
            'customer_payable_amount' => $net,
            'reseller_id' => 1,
        ]);
        DB::table('courier_remittance_applications')->insert([
            'order_id' => $orderId,
            'courier_receipt_import_id' => 999,
            'business_date' => $remittanceDate,
            'currency_code' => $currency,
            'gross_remittance_amount' => $net,
            'courier_charge_amount' => $charge,
            'net_remittance_amount' => $net,
        ]);
        DB::table('reseller_earning_obligations')->insert([
            'id' => $orderId,
            'order_id' => $orderId,
            'business_date' => $earningDate,
            'currency_code_snapshot' => $currency,
            'cod_amount_snapshot' => $net,
            'service_charge_snapshot' => $service,
        ]);
    }

    private function amount(array $card, string $code): ?float
    {
        $amount = $card['currencies'][$code]['amount'] ?? null;

        return $amount === null ? null : (float) $amount;
    }

    private function seedMarkets(): void
    {
        DB::table('currencies')->insert([
            ['id' => 1, 'iso_code' => 'LKR', 'deleted_at' => null],
            ['id' => 2, 'iso_code' => 'MYR', 'deleted_at' => null],
        ]);
        DB::table('markets')->insert([
            ['id' => 1, 'code' => 'lk', 'currency_id' => 1, 'is_active' => 1, 'deleted_at' => null],
            ['id' => 2, 'code' => 'my', 'currency_id' => 2, 'is_active' => 1, 'deleted_at' => null],
        ]);
    }

    private function createTables(): void
    {
        Schema::create('currencies', function (Blueprint $t): void {
            $t->unsignedBigInteger('id')->primary();
            $t->string('iso_code')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('markets', function (Blueprint $t): void {
            $t->unsignedBigInteger('id')->primary();
            $t->string('code');
            $t->unsignedBigInteger('currency_id');
            $t->boolean('is_active')->default(true);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('orders', function (Blueprint $t): void {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('market_id');
            $t->unsignedBigInteger('currency_id');
            $t->unsignedBigInteger('reseller_id')->nullable();
            $t->decimal('customer_payable_amount', 15, 2)->nullable();
        });
        Schema::create('courier_remittance_applications', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('order_id')->unique();
            $t->unsignedBigInteger('courier_receipt_import_id')->nullable();
            $t->date('business_date')->nullable();
            $t->string('currency_code', 3)->nullable();
            $t->decimal('gross_remittance_amount', 15, 2)->nullable();
            $t->decimal('courier_charge_amount', 15, 2)->nullable();
            $t->decimal('net_remittance_amount', 15, 2)->nullable();
        });
        Schema::create('reseller_earning_obligations', function (Blueprint $t): void {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('order_id')->unique();
            $t->date('business_date');
            $t->string('currency_code_snapshot', 3);
            $t->decimal('cod_amount_snapshot', 15, 2)->nullable();
            $t->decimal('service_charge_snapshot', 15, 2)->nullable();
        });
        Schema::create('reseller_settlement_invoice_lines', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('invoice_id')->nullable();
            $t->unsignedBigInteger('earning_obligation_id')->nullable();
            $t->unsignedBigInteger('order_id')->nullable();
        });
        Schema::create('reseller_debt_obligations', function (Blueprint $t): void {
            $t->id();
            $t->string('obligation_type');
            $t->unsignedBigInteger('order_id')->nullable();
            $t->string('fine_condition')->nullable();
            $t->date('effective_date');
            $t->string('currency_code_snapshot', 3);
            $t->decimal('original_amount', 15, 2)->nullable();
            $t->decimal('outstanding_amount', 15, 2)->nullable();
        });
        Schema::create('reseller_settlement_deduction_lines', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('batch_id');
            $t->unsignedBigInteger('debt_obligation_id');
            $t->decimal('outstanding_amount_snapshot', 15, 2)->nullable();
        });
        Schema::create('supplier_settlement_batches', function (Blueprint $t): void {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('market_id');
            $t->date('settlement_date');
            $t->string('status')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->timestamp('voided_at')->nullable();
        });
        Schema::create('supplier_settlement_invoices', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('batch_id');
            $t->string('instruction_status');
            $t->string('payment_status');
            $t->string('currency_code_snapshot', 3);
            $t->decimal('payable_total', 15, 2)->nullable();
        });
        Schema::create('reseller_settlement_batches', function (Blueprint $t): void {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('market_id');
            $t->date('settlement_date');
            $t->string('status')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->timestamp('voided_at')->nullable();
        });
        Schema::create('reseller_settlement_invoices', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('batch_id');
            $t->string('instruction_status');
            $t->string('currency_code_snapshot', 3);
            $t->decimal('net_payable', 15, 2)->nullable();
            $t->decimal('outstanding_balance', 15, 2)->nullable();
        });
        Schema::create('financial_payment_cycles', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('market_id');
            $t->char('currency_code', 3);
            $t->string('status', 20);
            $t->unsignedTinyInteger('open_slot')->nullable();
            $t->timestamp('opened_at');
            $t->timestamp('closed_at')->nullable();
            $t->unsignedBigInteger('supplier_batch_id')->nullable();
            $t->unsignedBigInteger('reseller_batch_id')->nullable();
            $t->timestamp('supplier_generated_at')->nullable();
            $t->timestamp('reseller_generated_at')->nullable();
            $t->timestamp('supplier_fully_paid_at')->nullable();
            $t->timestamp('reseller_fully_paid_at')->nullable();
            $t->date('settlement_date')->nullable();
            $t->timestamps();
            $t->unique(['market_id', 'currency_code', 'open_slot'], 'fpc_open_slot_unique');
        });
        Schema::create('financial_daily_summaries', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('payment_cycle_id');
            $t->unsignedBigInteger('market_id');
            $t->char('currency_code', 3);
            $t->date('business_date');
            $t->decimal('total_income', 15, 2)->nullable();
            $t->unsignedInteger('total_income_row_count')->default(0);
            $t->unsignedInteger('total_income_omitted_count')->default(0);
            $t->decimal('courier_charges', 15, 2)->nullable();
            $t->unsignedInteger('courier_charges_row_count')->default(0);
            $t->unsignedInteger('courier_charges_omitted_count')->default(0);
            $t->decimal('service_charge', 15, 2)->nullable();
            $t->unsignedInteger('service_charge_row_count')->default(0);
            $t->unsignedInteger('service_charge_omitted_count')->default(0);
            $t->decimal('fine_charges', 15, 2)->nullable();
            $t->unsignedInteger('fine_charges_row_count')->default(0);
            $t->unsignedInteger('fine_charges_omitted_count')->default(0);
            $t->decimal('return_charges', 15, 2)->nullable();
            $t->unsignedInteger('return_charges_row_count')->default(0);
            $t->unsignedInteger('return_charges_omitted_count')->default(0);
            $t->decimal('supplier_settlement_total', 15, 2)->nullable();
            $t->unsignedInteger('supplier_settlement_row_count')->default(0);
            $t->decimal('reseller_settlement_total', 15, 2)->nullable();
            $t->unsignedInteger('reseller_settlement_row_count')->default(0);
            $t->decimal('supplier_payments_confirmed', 15, 2)->nullable();
            $t->unsignedInteger('supplier_payments_confirmed_row_count')->default(0);
            $t->unsignedInteger('supplier_payments_confirmed_omitted_count')->default(0);
            $t->decimal('reseller_payments_confirmed', 15, 2)->nullable();
            $t->unsignedInteger('reseller_payments_confirmed_row_count')->default(0);
            $t->unsignedInteger('reseller_payments_confirmed_omitted_count')->default(0);
            $t->decimal('supplier_outstanding_balance', 15, 2)->nullable();
            $t->decimal('reseller_outstanding_balance', 15, 2)->nullable();
            $t->decimal('introducer_bonus_reserved', 15, 2)->nullable();
            $t->unsignedInteger('introducer_bonus_reserved_row_count')->default(0);
            $t->unsignedInteger('introducer_bonus_reserved_omitted_count')->default(0);
            $t->decimal('introducer_bonus_paid', 15, 2)->nullable();
            $t->unsignedInteger('introducer_bonus_paid_row_count')->default(0);
            $t->unsignedInteger('introducer_bonus_paid_omitted_count')->default(0);
            $t->decimal('company_profit', 15, 2)->nullable();
            $t->string('company_profit_status', 30)->default('incomplete');
            $t->boolean('supplier_batch_generated')->default(false);
            $t->boolean('reseller_batch_generated')->default(false);
            $t->boolean('supplier_fully_paid')->default(false);
            $t->boolean('reseller_fully_paid')->default(false);
            $t->timestamps();
        });
        Schema::create('financial_summary_contributions', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('daily_summary_id');
            $t->unsignedBigInteger('payment_cycle_id');
            $t->string('metric', 40);
            $t->string('source_type', 60);
            $t->unsignedBigInteger('source_id');
            $t->unsignedBigInteger('order_id')->nullable();
            $t->decimal('amount', 15, 2)->nullable();
            $t->boolean('amount_present')->default(false);
            $t->json('meta')->nullable();
            $t->timestamp('voided_at')->nullable();
            $t->timestamps();
            $t->unique(['source_type', 'source_id', 'metric'], 'fsc_source_metric_unique');
        });
    }
}
