<?php

namespace Tests\Feature\Finance;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Feeder\Core\Models\FinancialDailySummary;
use Feeder\Core\Models\FinancialPaymentCycle;
use Feeder\Core\Models\FinancialSummaryContribution;
use Feeder\Core\Services\Finance\FinancialDailySummaryReader;
use Feeder\Core\Services\Finance\FinancialDailySummaryUpdater;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Persisted daily summary lifecycle for the admin financial overview.
 * Uses an isolated MySQL schema so the shared dropshipping database is untouched.
 */
class FinancialDailySummaryLifecycleTest extends TestCase
{
    private const SCRATCH_DATABASE = 'feeder_financial_summary_lifecycle_test';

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

        Carbon::setTestNow('2037-03-10 20:00:00');
        CarbonImmutable::setTestNow('2037-03-10 20:00:00');

        $this->createTables();
        $this->seedMarkets();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        DB::purge('mysql');
        (new \PDO('mysql:host=127.0.0.1;port=3306', 'root', 'admin'))
            ->exec('DROP DATABASE IF EXISTS '.self::SCRATCH_DATABASE);
        parent::tearDown();
    }

    public function test_courier_confirmation_records_income_and_courier_charges_without_double_count(): void
    {
        $this->seedOrder(10, 1, 'LKR');
        $applicationId = $this->insertRemittance(10, '2037-03-10', 'LKR', '1100.00', '100.00', '1000.00');

        $updater = app(FinancialDailySummaryUpdater::class);
        $updater->recordCourierRemittanceApplication(
            \Feeder\Core\Models\CourierRemittanceApplication::query()->findOrFail($applicationId)
        );
        $updater->recordCourierRemittanceApplication(
            \Feeder\Core\Models\CourierRemittanceApplication::query()->findOrFail($applicationId)
        );

        $summary = FinancialDailySummary::query()->first();
        $this->assertNotNull($summary);
        $this->assertSame('1100.00', (string) $summary->total_income);
        $this->assertSame('100.00', (string) $summary->courier_charges);
        $this->assertSame(1, FinancialSummaryContribution::query()
            ->where('metric', 'income')
            ->whereNull('voided_at')
            ->count());
    }

    public function test_null_remittance_business_date_falls_back_to_market_applied_day_without_double_count(): void
    {
        $this->seedOrder(40, 1, 'LKR');
        $applicationId = $this->insertRemittance(40, null, 'LKR', '900.00', '75.00', '825.00', '2037-03-10 09:15:00');

        $updater = app(FinancialDailySummaryUpdater::class);
        $updater->recordCourierRemittanceApplication(
            \Feeder\Core\Models\CourierRemittanceApplication::query()->findOrFail($applicationId)
        );
        $updater->recordCourierRemittanceApplication(
            \Feeder\Core\Models\CourierRemittanceApplication::query()->findOrFail($applicationId)
        );

        $summary = FinancialDailySummary::query()->whereDate('business_date', '2037-03-10')->first();
        $this->assertNotNull($summary);
        $this->assertSame('900.00', (string) $summary->total_income);
        $this->assertSame('75.00', (string) $summary->courier_charges);
        $this->assertSame(1, FinancialSummaryContribution::query()
            ->where('metric', FinancialSummaryContribution::METRIC_INCOME)
            ->whereNull('voided_at')
            ->count());
        $this->assertSame(1, FinancialSummaryContribution::query()
            ->where('metric', FinancialSummaryContribution::METRIC_COURIER)
            ->whereNull('voided_at')
            ->count());
        // Insert-only CRA row stays null; contribution dating uses the fallback.
        $this->assertNull(DB::table('courier_remittance_applications')->where('id', $applicationId)->value('business_date'));
    }

    public function test_bank_transfer_eligible_amount_is_used_for_income_not_gross_plus_transfer(): void
    {
        $this->seedOrder(11, 1, 'LKR');
        DB::table('order_payment_submissions')->insert([
            'id' => 1,
            'order_id' => 11,
            'method' => 'BANK_TRANSFER',
            'review_status' => 'APPROVED',
            'amount' => 1500.00,
        ]);
        $applicationId = $this->insertRemittance(11, '2037-03-10', 'LKR', '0.00', '50.00', '0.00');

        app(FinancialDailySummaryUpdater::class)->recordCourierRemittanceApplication(
            \Feeder\Core\Models\CourierRemittanceApplication::query()->findOrFail($applicationId)
        );

        $summary = FinancialDailySummary::query()->first();
        $this->assertSame('1500.00', (string) $summary->total_income);
        $this->assertSame('50.00', (string) $summary->courier_charges);
    }

    public function test_supplier_and_reseller_batch_generation_updates_summary_without_marking_paid(): void
    {
        $this->seedOrder(12, 1, 'LKR');
        $this->insertRemittance(12, '2037-03-09', 'LKR', '500.00', '50.00', '450.00');
        app(FinancialDailySummaryUpdater::class)->recordCourierRemittanceApplication(
            \Feeder\Core\Models\CourierRemittanceApplication::query()->where('order_id', 12)->firstOrFail()
        );

        DB::table('supplier_settlement_batches')->insert([
            'id' => 1, 'market_id' => 1, 'settlement_date' => '2037-03-10', 'status' => 'OPEN', 'voided_at' => null,
        ]);
        DB::table('supplier_settlement_invoices')->insert([
            'id' => 1, 'batch_id' => 1, 'instruction_status' => 'ACTIVE', 'payment_status' => 'UNPAID',
            'currency_code_snapshot' => 'LKR', 'payable_total' => 200,
        ]);
        DB::table('reseller_settlement_batches')->insert([
            'id' => 1, 'market_id' => 1, 'settlement_date' => '2037-03-10', 'status' => 'OPEN', 'voided_at' => null,
        ]);
        DB::table('reseller_settlement_invoices')->insert([
            'id' => 1, 'batch_id' => 1, 'instruction_status' => 'ACTIVE',
            'currency_code_snapshot' => 'LKR', 'net_payable' => 150, 'outstanding_balance' => 150,
        ]);

        $updater = app(FinancialDailySummaryUpdater::class);
        $updater->recordSupplierBatchGenerated(
            \Feeder\Core\Models\SupplierSettlementBatch::query()->findOrFail(1)
        );
        $updater->recordResellerBatchGenerated(
            \Feeder\Core\Models\ResellerSettlementBatch::query()->findOrFail(1)
        );

        $cycle = FinancialPaymentCycle::query()->where('status', 'OPEN')->first();
        $this->assertNotNull($cycle->supplier_generated_at);
        $this->assertNotNull($cycle->reseller_generated_at);
        $this->assertNull($cycle->supplier_fully_paid_at);
        $this->assertNull($cycle->reseller_fully_paid_at);
        $this->assertSame('OPEN', $cycle->status);

        $day = FinancialDailySummary::query()
            ->whereDate('business_date', '2037-03-10')
            ->first();
        $this->assertSame('200.00', (string) $day->supplier_settlement_total);
        $this->assertSame('150.00', (string) $day->reseller_settlement_total);
        $this->assertFalse((bool) $day->supplier_fully_paid);
        $this->assertFalse((bool) $day->reseller_fully_paid);
        // Settlement day has no same-day income/courier, so profit stays incomplete.
        $this->assertSame(FinancialDailySummary::PROFIT_STATUS_INCOMPLETE, $day->company_profit_status);
        $this->assertNull($day->company_profit);
    }

    public function test_return_fine_is_recorded_as_return_charge_not_company_income(): void
    {
        $this->seedOrder(20, 1, 'LKR');
        Schema::create('reseller_debt_obligations', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('order_id')->nullable();
            $t->unsignedBigInteger('market_id')->nullable();
            $t->string('currency_code_snapshot', 3)->nullable();
            $t->string('obligation_type', 30);
            $t->string('fine_condition', 30)->nullable();
            $t->decimal('original_amount', 15, 2)->nullable();
            $t->decimal('outstanding_amount', 15, 2)->nullable();
            $t->date('effective_date')->nullable();
        });

        $debtId = DB::table('reseller_debt_obligations')->insertGetId([
            'order_id' => 20,
            'market_id' => 1,
            'currency_code_snapshot' => 'LKR',
            'obligation_type' => 'RETURN_FINE',
            'fine_condition' => 'BASE',
            'original_amount' => 15.00,
            'outstanding_amount' => 15.00,
            'effective_date' => '2037-03-10',
        ]);

        app(FinancialDailySummaryUpdater::class)->recordDebtObligation(
            \Feeder\Core\Models\ResellerDebtObligation::query()->findOrFail($debtId)
        );
        app(FinancialDailySummaryUpdater::class)->recordDebtObligation(
            \Feeder\Core\Models\ResellerDebtObligation::query()->findOrFail($debtId)
        );

        $summary = FinancialDailySummary::query()->first();
        $this->assertNotNull($summary);
        $this->assertNull($summary->total_income);
        $this->assertSame('15.00', (string) $summary->return_charges);
        $this->assertNull($summary->fine_charges);
        $this->assertSame(0, FinancialSummaryContribution::query()
            ->where('metric', FinancialSummaryContribution::METRIC_INCOME)
            ->count());
        $this->assertSame(1, FinancialSummaryContribution::query()
            ->where('metric', FinancialSummaryContribution::METRIC_RETURN_CHARGE)
            ->whereNull('voided_at')
            ->count());
        $this->assertSame(FinancialDailySummary::PROFIT_STATUS_INCOMPLETE, $summary->company_profit_status);
        $this->assertNull($summary->company_profit);
    }

    public function test_company_profit_formula_and_incomplete_protection(): void
    {
        $this->seedOrder(13, 1, 'LKR');
        $appId = $this->insertRemittance(13, '2037-03-10', 'LKR', '1000.00', '100.00', '900.00');
        $updater = app(FinancialDailySummaryUpdater::class);
        $updater->recordCourierRemittanceApplication(
            \Feeder\Core\Models\CourierRemittanceApplication::query()->findOrFail($appId)
        );

        $summary = FinancialDailySummary::query()->first();
        $this->assertSame(FinancialDailySummary::PROFIT_STATUS_INCOMPLETE, $summary->company_profit_status);
        $this->assertNull($summary->company_profit);

        DB::table('supplier_settlement_batches')->insert([
            'id' => 2, 'market_id' => 1, 'settlement_date' => '2037-03-10', 'status' => 'OPEN', 'voided_at' => null,
        ]);
        DB::table('supplier_settlement_invoices')->insert([
            'id' => 2, 'batch_id' => 2, 'instruction_status' => 'ACTIVE', 'payment_status' => 'UNPAID',
            'currency_code_snapshot' => 'LKR', 'payable_total' => 300,
        ]);
        DB::table('reseller_settlement_batches')->insert([
            'id' => 2, 'market_id' => 1, 'settlement_date' => '2037-03-10', 'status' => 'OPEN', 'voided_at' => null,
        ]);
        DB::table('reseller_settlement_invoices')->insert([
            'id' => 2, 'batch_id' => 2, 'instruction_status' => 'ACTIVE',
            'currency_code_snapshot' => 'LKR', 'net_payable' => 400, 'outstanding_balance' => 400,
        ]);

        $updater->recordSupplierBatchGenerated(\Feeder\Core\Models\SupplierSettlementBatch::query()->findOrFail(2));
        $updater->recordResellerBatchGenerated(\Feeder\Core\Models\ResellerSettlementBatch::query()->findOrFail(2));

        $summary->refresh();
        // 1000 − 100 − 300 − 400 = 200
        $this->assertSame('200.00', (string) $summary->company_profit);
        $this->assertSame(FinancialDailySummary::PROFIT_STATUS_AVAILABLE, $summary->company_profit_status);
    }

    public function test_partial_payment_keeps_cycle_open_and_full_payment_resets_next(): void
    {
        $this->seedOrder(14, 1, 'LKR');
        $appId = $this->insertRemittance(14, '2037-03-10', 'LKR', '800.00', '80.00', '720.00');
        $updater = app(FinancialDailySummaryUpdater::class);
        $updater->recordCourierRemittanceApplication(
            \Feeder\Core\Models\CourierRemittanceApplication::query()->findOrFail($appId)
        );

        DB::table('supplier_settlement_batches')->insert([
            'id' => 3, 'market_id' => 1, 'settlement_date' => '2037-03-10', 'status' => 'LOCKED', 'voided_at' => null,
        ]);
        DB::table('supplier_settlement_invoices')->insert([
            'id' => 3, 'batch_id' => 3, 'instruction_status' => 'ACTIVE', 'payment_status' => 'UNPAID',
            'currency_code_snapshot' => 'LKR', 'payable_total' => 100,
        ]);
        DB::table('reseller_settlement_batches')->insert([
            'id' => 3, 'market_id' => 1, 'settlement_date' => '2037-03-10', 'status' => 'LOCKED', 'voided_at' => null,
        ]);
        DB::table('reseller_settlement_invoices')->insert([
            'id' => 3, 'batch_id' => 3, 'instruction_status' => 'ACTIVE',
            'currency_code_snapshot' => 'LKR', 'net_payable' => 200, 'outstanding_balance' => 200,
        ]);
        $updater->recordSupplierBatchGenerated(\Feeder\Core\Models\SupplierSettlementBatch::query()->findOrFail(3));
        $updater->recordResellerBatchGenerated(\Feeder\Core\Models\ResellerSettlementBatch::query()->findOrFail(3));

        DB::table('supplier_settlement_invoices')->where('id', 3)->update(['payment_status' => 'PAID']);
        $updater->refreshSupplierPaymentState(\Feeder\Core\Models\SupplierSettlementBatch::query()->findOrFail(3));
        $this->assertSame(1, FinancialPaymentCycle::query()->where('status', 'OPEN')->count());

        DB::table('reseller_settlement_invoices')->where('id', 3)->update(['outstanding_balance' => 50]);
        $updater->refreshResellerPaymentState(\Feeder\Core\Models\ResellerSettlementBatch::query()->findOrFail(3));
        $this->assertSame('OPEN', FinancialPaymentCycle::query()->where('supplier_batch_id', 3)->value('status'));

        DB::table('reseller_settlement_invoices')->where('id', 3)->update(['outstanding_balance' => 0]);
        $updater->refreshResellerPaymentState(\Feeder\Core\Models\ResellerSettlementBatch::query()->findOrFail(3));

        $closed = FinancialPaymentCycle::query()->where('status', 'CLOSED')->first();
        $open = FinancialPaymentCycle::query()->where('status', 'OPEN')->first();
        $this->assertNotNull($closed);
        $this->assertNotNull($open);
        $this->assertNotSame($closed->id, $open->id);
        $this->assertSame(0, FinancialDailySummary::query()->where('payment_cycle_id', $open->id)->count());

        $reader = app(FinancialDailySummaryReader::class);
        $nextIncome = $reader->cardFigure('income', 'next', 'LKR', null);
        // Empty open cycle: reader returns null so the dashboard falls back to live
        // aggregation instead of inventing a zero from missing summary rows.
        $this->assertNull($nextIncome);
        $this->assertSame(0, FinancialDailySummary::query()->where('payment_cycle_id', $open->id)->count());
    }

    public function test_latest_keeps_income_courier_and_profit_after_next_payment_completes_same_day(): void
    {
        $this->seedOrder(41, 1, 'LKR');
        $appId = $this->insertRemittance(41, '2037-03-10', 'LKR', '800.00', '80.00', '720.00');
        $updater = app(FinancialDailySummaryUpdater::class);
        $updater->recordCourierRemittanceApplication(
            \Feeder\Core\Models\CourierRemittanceApplication::query()->findOrFail($appId)
        );

        DB::table('supplier_settlement_batches')->insert([
            'id' => 41, 'market_id' => 1, 'settlement_date' => '2037-03-10', 'status' => 'LOCKED', 'voided_at' => null,
        ]);
        DB::table('supplier_settlement_invoices')->insert([
            'id' => 41, 'batch_id' => 41, 'instruction_status' => 'ACTIVE', 'payment_status' => 'UNPAID',
            'currency_code_snapshot' => 'LKR', 'payable_total' => 100,
        ]);
        DB::table('reseller_settlement_batches')->insert([
            'id' => 41, 'market_id' => 1, 'settlement_date' => '2037-03-10', 'status' => 'LOCKED', 'voided_at' => null,
        ]);
        DB::table('reseller_settlement_invoices')->insert([
            'id' => 41, 'batch_id' => 41, 'instruction_status' => 'ACTIVE',
            'currency_code_snapshot' => 'LKR', 'net_payable' => 200, 'outstanding_balance' => 200,
        ]);
        $updater->recordSupplierBatchGenerated(\Feeder\Core\Models\SupplierSettlementBatch::query()->findOrFail(41));
        $updater->recordResellerBatchGenerated(\Feeder\Core\Models\ResellerSettlementBatch::query()->findOrFail(41));

        $openBefore = FinancialDailySummary::query()->first();
        $this->assertNotNull($openBefore);
        $this->assertSame('800.00', (string) $openBefore->total_income);
        $this->assertSame('80.00', (string) $openBefore->courier_charges);
        // 800 − 80 − 100 − 200 = 420
        $this->assertSame('420.00', (string) $openBefore->company_profit);

        DB::table('supplier_settlement_invoices')->where('id', 41)->update(['payment_status' => 'PAID']);
        $updater->refreshSupplierPaymentState(\Feeder\Core\Models\SupplierSettlementBatch::query()->findOrFail(41));
        DB::table('reseller_settlement_invoices')->where('id', 41)->update(['outstanding_balance' => 0]);
        $updater->refreshResellerPaymentState(\Feeder\Core\Models\ResellerSettlementBatch::query()->findOrFail(41));

        $closed = FinancialPaymentCycle::query()->where('supplier_batch_id', 41)->first();
        $this->assertNotNull($closed);
        $this->assertSame('CLOSED', $closed->status);
        $this->assertSame(1, FinancialPaymentCycle::query()->where('status', 'OPEN')->count());
        $this->assertSame(0, FinancialDailySummary::query()
            ->where('payment_cycle_id', '!=', $closed->id)
            ->count());

        $reader = app(FinancialDailySummaryReader::class);
        // Market-local "today" is 2037-03-10 (test now). Closed-cycle amounts on that
        // same day must remain visible in Latest after Next Payment completes.
        $income = $reader->cardFigure('income', 'latest', 'LKR', '2037-03-10');
        $courier = $reader->cardFigure('courier', 'latest', 'LKR', '2037-03-10');
        $profit = $reader->profitFigure('latest', 'LKR', '2037-03-10');
        $nextIncome = $reader->cardFigure('income', 'next', 'LKR', null);

        $this->assertSame('800.00', $income['amount'] ?? null);
        $this->assertSame('2037-03-10', $income['date'] ?? null);
        $this->assertSame('80.00', $courier['amount'] ?? null);
        $this->assertSame('2037-03-10', $courier['date'] ?? null);
        $this->assertSame('420.00', $profit['amount'] ?? null);
        $this->assertSame('2037-03-10', $profit['date'] ?? null);
        $this->assertNull($nextIncome);
    }

    public function test_lkr_and_myr_cycles_stay_separate(): void
    {
        $this->seedOrder(15, 1, 'LKR');
        $this->seedOrder(16, 2, 'MYR');
        $updater = app(FinancialDailySummaryUpdater::class);

        $lkr = $this->insertRemittance(15, '2037-03-10', 'LKR', '100.00', '10.00', '90.00');
        $myr = $this->insertRemittance(16, '2037-03-10', 'MYR', '40.00', '4.00', '36.00');
        $updater->recordCourierRemittanceApplication(
            \Feeder\Core\Models\CourierRemittanceApplication::query()->findOrFail($lkr)
        );
        $updater->recordCourierRemittanceApplication(
            \Feeder\Core\Models\CourierRemittanceApplication::query()->findOrFail($myr)
        );

        $this->assertSame(2, FinancialPaymentCycle::query()->where('status', 'OPEN')->count());
        $this->assertSame('100.00', (string) FinancialDailySummary::query()->where('currency_code', 'LKR')->value('total_income'));
        $this->assertSame('40.00', (string) FinancialDailySummary::query()->where('currency_code', 'MYR')->value('total_income'));
        $this->assertNotSame(
            (string) FinancialDailySummary::query()->where('currency_code', 'LKR')->value('total_income'),
            (string) FinancialDailySummary::query()->where('currency_code', 'MYR')->value('total_income'),
        );

        $reader = app(FinancialDailySummaryReader::class);
        $lkrIncome = $reader->cardFigure('income', 'latest', 'LKR', '2037-03-11');
        $myrIncome = $reader->cardFigure('income', 'latest', 'MYR', '2037-03-11');
        $this->assertSame('100.00', $lkrIncome['amount'] ?? null);
        $this->assertSame('40.00', $myrIncome['amount'] ?? null);
        $this->assertNotSame($lkrIncome['amount'] ?? null, $myrIncome['amount'] ?? null);
        $this->assertNull($reader->cardFigure('income', 'latest', 'MYR', '2037-03-11', '2037-03-09'));
    }

    public function test_latest_card_date_follows_metric_not_newest_any_summary_row(): void
    {
        // Remittance day: gross income 700 with net 0 (charge equals gross).
        $this->seedOrder(21, 1, 'LKR');
        $applicationId = $this->insertRemittance(21, '2037-03-08', 'LKR', '700.00', '700.00', '0.00');
        $updater = app(FinancialDailySummaryUpdater::class);
        $updater->recordCourierRemittanceApplication(
            \Feeder\Core\Models\CourierRemittanceApplication::query()->findOrFail($applicationId)
        );

        // Newer settlement-only day must not steal income/courier card dates.
        DB::table('supplier_settlement_batches')->insert([
            'id' => 21, 'market_id' => 1, 'settlement_date' => '2037-03-09', 'status' => 'OPEN', 'voided_at' => null,
        ]);
        DB::table('supplier_settlement_invoices')->insert([
            'id' => 21, 'batch_id' => 21, 'instruction_status' => 'ACTIVE', 'payment_status' => 'UNPAID',
            'currency_code_snapshot' => 'LKR', 'payable_total' => 200,
        ]);
        DB::table('reseller_settlement_batches')->insert([
            'id' => 21, 'market_id' => 1, 'settlement_date' => '2037-03-09', 'status' => 'OPEN', 'voided_at' => null,
        ]);
        DB::table('reseller_settlement_invoices')->insert([
            'id' => 21, 'batch_id' => 21, 'instruction_status' => 'ACTIVE',
            'currency_code_snapshot' => 'LKR', 'net_payable' => 150, 'outstanding_balance' => 150,
        ]);
        $updater->recordSupplierBatchGenerated(\Feeder\Core\Models\SupplierSettlementBatch::query()->findOrFail(21));
        $updater->recordResellerBatchGenerated(\Feeder\Core\Models\ResellerSettlementBatch::query()->findOrFail(21));

        $reader = app(FinancialDailySummaryReader::class);
        $income = $reader->cardFigure('income', 'latest', 'LKR', '2037-03-10');
        $courier = $reader->cardFigure('courier', 'latest', 'LKR', '2037-03-10');
        $supplier = $reader->cardFigure('supplier', 'latest', 'LKR', '2037-03-10');
        $reseller = $reader->cardFigure('reseller', 'latest', 'LKR', '2037-03-10');

        $this->assertSame('2037-03-08', $income['date'] ?? null);
        $this->assertSame('700.00', $income['amount'] ?? null);
        $this->assertSame('2037-03-08', $courier['date'] ?? null);
        $this->assertSame('700.00', $courier['amount'] ?? null);
        $this->assertSame('2037-03-09', $supplier['date'] ?? null);
        $this->assertSame('200.00', $supplier['amount'] ?? null);
        $this->assertSame('2037-03-09', $reseller['date'] ?? null);
        $this->assertSame('150.00', $reseller['amount'] ?? null);

        $exactIncome = $reader->cardFigure('income', 'latest', 'LKR', '2037-03-10', '2037-03-09');
        $this->assertNull($exactIncome);

        $exactSupplier = $reader->cardFigure('supplier', 'latest', 'LKR', '2037-03-10', '2037-03-09');
        $this->assertSame('200.00', $exactSupplier['amount'] ?? null);
        $this->assertSame('2037-03-09', $exactSupplier['date'] ?? null);

        $zeroDay = FinancialDailySummary::query()->whereDate('business_date', '2037-03-08')->first();
        $this->assertNotNull($zeroDay);
        $zeroDay->forceFill([
            'total_income' => '0.00',
            'total_income_row_count' => 1,
            'courier_charges' => '0.00',
            'courier_charges_row_count' => 1,
        ])->save();

        $zeroIncome = $reader->cardFigure('income', 'latest', 'LKR', '2037-03-10');
        $this->assertSame('0.00', $zeroIncome['amount'] ?? null);
        $this->assertSame('2037-03-08', $zeroIncome['date'] ?? null);
        $this->assertTrue((bool) ($zeroIncome['recorded'] ?? false));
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

    private function seedOrder(int $orderId, int $marketId, string $currency): void
    {
        DB::table('orders')->insert([
            'id' => $orderId,
            'market_id' => $marketId,
            'currency_id' => $currency === 'LKR' ? 1 : 2,
            'customer_payable_amount' => 1100,
            'reseller_id' => 1,
        ]);
    }

    private function insertRemittance(
        int $orderId,
        ?string $date,
        string $currency,
        string $gross,
        string $charge,
        string $net,
        ?string $appliedAt = null,
    ): int {
        return (int) DB::table('courier_remittance_applications')->insertGetId([
            'order_id' => $orderId,
            'courier_receipt_import_id' => $orderId,
            'business_date' => $date,
            'currency_code' => $currency,
            'gross_remittance_amount' => $gross,
            'courier_charge_amount' => $charge,
            'net_remittance_amount' => $net,
            'applied_at' => $appliedAt,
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
        Schema::create('order_payment_submissions', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('order_id');
            $t->string('method');
            $t->string('review_status');
            $t->decimal('amount', 15, 2)->nullable();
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
            $t->timestamp('applied_at')->nullable();
        });
        Schema::create('supplier_settlement_batches', function (Blueprint $t): void {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('market_id');
            $t->date('settlement_date');
            $t->string('status')->nullable();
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
            $t->unique(['payment_cycle_id', 'business_date']);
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
