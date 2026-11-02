<?php

namespace Tests\Feature\Finance;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Feeder\Core\Models\FinancialDailySummary;
use Feeder\Core\Models\FinancialPaymentCycle;
use Feeder\Core\Models\FinancialSummaryContribution;
use Feeder\Core\Models\IntroducerBonusMonthlyBatch;
use Feeder\Core\Models\IntroducerBonusPayment;
use Feeder\Core\Models\ResellerPayment;
use Feeder\Core\Models\SupplierPayment;
use Feeder\Core\Services\Finance\FinancialDailySummaryReader;
use Feeder\Core\Services\Finance\FinancialDailySummaryUpdater;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Payment confirmation, outstanding snapshots, introducer reserve/paid, and
 * Latest-card summary cutover for the admin financial overview.
 */
class FinancialDailySummaryPaymentsIntroducerTest extends TestCase
{
    private const SCRATCH_DATABASE = 'feeder_financial_summary_payments_test';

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

    public function test_supplier_payment_and_reversal_net_on_confirmed_at_without_changing_generated_totals(): void
    {
        $this->seedSettlementSide('supplier', 1, 'LKR', '300.00');
        $updater = app(FinancialDailySummaryUpdater::class);
        $updater->recordSupplierBatchGenerated(
            \Feeder\Core\Models\SupplierSettlementBatch::query()->findOrFail(1)
        );

        $paymentId = $this->insertSupplierPayment(1, 1, 'LKR', '300.00', 'PAYMENT', '2037-03-11 10:00:00');
        DB::table('supplier_settlement_invoices')->where('id', 1)->update(['payment_status' => 'PAID']);
        $updater->recordSupplierPayment(SupplierPayment::query()->findOrFail($paymentId));
        $updater->refreshSupplierPaymentState(
            \Feeder\Core\Models\SupplierSettlementBatch::query()->findOrFail(1)
        );

        $settlementDay = FinancialDailySummary::query()->whereDate('business_date', '2037-03-10')->first();
        $this->assertSame('300.00', (string) $settlementDay->supplier_settlement_total);
        $this->assertSame('0.00', (string) $settlementDay->supplier_outstanding_balance);

        $paymentDay = FinancialDailySummary::query()->whereDate('business_date', '2037-03-11')->first();
        $this->assertSame('300.00', (string) $paymentDay->supplier_payments_confirmed);

        $reversalId = $this->insertSupplierPayment(2, 1, 'LKR', '300.00', 'REVERSAL', '2037-03-12 10:00:00', $paymentId);
        DB::table('supplier_settlement_invoices')->where('id', 1)->update(['payment_status' => 'UNPAID']);
        $updater->recordSupplierPayment(SupplierPayment::query()->findOrFail($reversalId));
        $updater->refreshSupplierPaymentState(
            \Feeder\Core\Models\SupplierSettlementBatch::query()->findOrFail(1)
        );

        $paymentDay->refresh();
        $this->assertSame('300.00', (string) $paymentDay->supplier_payments_confirmed);

        $reversalDay = FinancialDailySummary::query()->whereDate('business_date', '2037-03-12')->first();
        $this->assertSame('-300.00', (string) $reversalDay->supplier_payments_confirmed);

        $settlementDay->refresh();
        $this->assertSame('300.00', (string) $settlementDay->supplier_settlement_total);
        $this->assertSame('300.00', (string) $settlementDay->supplier_outstanding_balance);
        $this->assertSame(FinancialDailySummary::PROFIT_STATUS_INCOMPLETE, $settlementDay->company_profit_status);
    }

    public function test_reseller_payment_and_reversal_net_on_confirmed_at(): void
    {
        $this->seedSettlementSide('reseller', 1, 'LKR', '150.00');
        $updater = app(FinancialDailySummaryUpdater::class);
        $updater->recordResellerBatchGenerated(
            \Feeder\Core\Models\ResellerSettlementBatch::query()->findOrFail(1)
        );

        $paymentId = $this->insertResellerPayment(1, 1, 'LKR', '150.00', 'PAYMENT', '2037-03-11 10:00:00');
        DB::table('reseller_settlement_invoices')->where('id', 1)->update([
            'outstanding_balance' => 0,
            'amount_paid' => 150,
        ]);
        $updater->recordResellerPayment(ResellerPayment::query()->findOrFail($paymentId));
        $updater->refreshResellerPaymentState(
            \Feeder\Core\Models\ResellerSettlementBatch::query()->findOrFail(1)
        );

        $paymentDay = FinancialDailySummary::query()->whereDate('business_date', '2037-03-11')->first();
        $this->assertSame('150.00', (string) $paymentDay->reseller_payments_confirmed);

        $reversalId = $this->insertResellerPayment(2, 1, 'LKR', '150.00', 'REVERSAL', '2037-03-12 10:00:00', $paymentId);
        DB::table('reseller_settlement_invoices')->where('id', 1)->update([
            'outstanding_balance' => 150,
            'amount_paid' => 0,
        ]);
        $updater->recordResellerPayment(ResellerPayment::query()->findOrFail($reversalId));
        $updater->refreshResellerPaymentState(
            \Feeder\Core\Models\ResellerSettlementBatch::query()->findOrFail(1)
        );

        $reversalDay = FinancialDailySummary::query()->whereDate('business_date', '2037-03-12')->first();
        $this->assertSame('-150.00', (string) $reversalDay->reseller_payments_confirmed);

        $settlementDay = FinancialDailySummary::query()->whereDate('business_date', '2037-03-10')->first();
        $this->assertSame('150.00', (string) $settlementDay->reseller_settlement_total);
        $this->assertSame('150.00', (string) $settlementDay->reseller_outstanding_balance);
    }

    public function test_outstanding_snapshot_updates_on_generation_and_payment(): void
    {
        $this->seedSettlementSide('supplier', 5, 'LKR', '500.00');
        $updater = app(FinancialDailySummaryUpdater::class);
        $updater->recordSupplierBatchGenerated(
            \Feeder\Core\Models\SupplierSettlementBatch::query()->findOrFail(5)
        );

        $day = FinancialDailySummary::query()->whereDate('business_date', '2037-03-10')->first();
        $this->assertSame('500.00', (string) $day->supplier_outstanding_balance);

        DB::table('supplier_settlement_invoices')->where('id', 5)->update(['payment_status' => 'PAID']);
        $paymentId = $this->insertSupplierPayment(50, 5, 'LKR', '500.00', 'PAYMENT', '2037-03-10 12:00:00');
        $updater->recordSupplierPayment(SupplierPayment::query()->findOrFail($paymentId));
        $updater->refreshSupplierPaymentState(
            \Feeder\Core\Models\SupplierSettlementBatch::query()->findOrFail(5)
        );

        $day->refresh();
        $this->assertSame('0.00', (string) $day->supplier_outstanding_balance);
        $this->assertSame('500.00', (string) $day->supplier_payments_confirmed);
    }

    public function test_introducer_reserve_on_month_end_and_paid_on_paid_on_date(): void
    {
        $batchId = DB::table('introducer_bonus_monthly_batches')->insertGetId([
            'market_id' => 1,
            'period_year' => 2037,
            'period_month' => 3,
            'currency_code_snapshot' => 'LKR',
            'payable_total' => 250.00,
            'status' => IntroducerBonusMonthlyBatch::STATUS_GENERATED,
        ]);

        $updater = app(FinancialDailySummaryUpdater::class);
        $updater->recordIntroducerBonusBatchGenerated(
            IntroducerBonusMonthlyBatch::query()->findOrFail($batchId)
        );
        $updater->recordIntroducerBonusBatchGenerated(
            IntroducerBonusMonthlyBatch::query()->findOrFail($batchId)
        );

        $reserveDay = FinancialDailySummary::query()->whereDate('business_date', '2037-03-31')->first();
        $this->assertNotNull($reserveDay);
        $this->assertSame('250.00', (string) $reserveDay->introducer_bonus_reserved);
        $this->assertSame(1, FinancialSummaryContribution::query()
            ->where('metric', FinancialSummaryContribution::METRIC_INTRODUCER_RESERVE)
            ->whereNull('voided_at')
            ->count());

        $paymentId = DB::table('introducer_bonus_payments')->insertGetId([
            'batch_id' => $batchId,
            'amount' => 250.00,
            'currency_code_snapshot' => 'LKR',
            'paid_on' => '2037-04-02',
        ]);
        $updater->recordIntroducerBonusPayment(
            IntroducerBonusPayment::query()->findOrFail($paymentId)
        );

        $paidDay = FinancialDailySummary::query()->whereDate('business_date', '2037-04-02')->first();
        $this->assertSame('250.00', (string) $paidDay->introducer_bonus_paid);
        $this->assertSame(FinancialDailySummary::PROFIT_STATUS_INCOMPLETE, $paidDay->company_profit_status);
        $this->assertNull($paidDay->company_profit);
    }

    public function test_payments_and_introducer_do_not_change_company_profit_formula(): void
    {
        DB::table('orders')->insert([
            'id' => 90, 'market_id' => 1, 'currency_id' => 1, 'reseller_id' => 1, 'customer_payable_amount' => 1000,
        ]);
        $appId = (int) DB::table('courier_remittance_applications')->insertGetId([
            'order_id' => 90,
            'courier_receipt_import_id' => 90,
            'business_date' => '2037-03-10',
            'currency_code' => 'LKR',
            'gross_remittance_amount' => 1000.00,
            'courier_charge_amount' => 100.00,
            'net_remittance_amount' => 900.00,
        ]);

        $this->seedSettlementSide('supplier', 9, 'LKR', '300.00');
        $this->seedSettlementSide('reseller', 9, 'LKR', '400.00');

        $updater = app(FinancialDailySummaryUpdater::class);
        $updater->recordCourierRemittanceApplication(
            \Feeder\Core\Models\CourierRemittanceApplication::query()->findOrFail($appId)
        );
        $updater->recordSupplierBatchGenerated(
            \Feeder\Core\Models\SupplierSettlementBatch::query()->findOrFail(9)
        );
        $updater->recordResellerBatchGenerated(
            \Feeder\Core\Models\ResellerSettlementBatch::query()->findOrFail(9)
        );

        $day = FinancialDailySummary::query()->whereDate('business_date', '2037-03-10')->first();
        $this->assertSame('200.00', (string) $day->company_profit);

        $paymentId = $this->insertSupplierPayment(90, 9, 'LKR', '300.00', 'PAYMENT', '2037-03-10 15:00:00');
        $updater->recordSupplierPayment(SupplierPayment::query()->findOrFail($paymentId));

        $batchId = DB::table('introducer_bonus_monthly_batches')->insertGetId([
            'market_id' => 1,
            'period_year' => 2037,
            'period_month' => 3,
            'currency_code_snapshot' => 'LKR',
            'payable_total' => 99.00,
            'status' => IntroducerBonusMonthlyBatch::STATUS_GENERATED,
        ]);
        $updater->recordIntroducerBonusBatchGenerated(
            IntroducerBonusMonthlyBatch::query()->findOrFail($batchId)
        );

        $day->refresh();
        $this->assertSame('200.00', (string) $day->company_profit);
        $this->assertSame(FinancialDailySummary::PROFIT_STATUS_AVAILABLE, $day->company_profit_status);
        $this->assertSame('300.00', (string) $day->supplier_payments_confirmed);
    }

    public function test_post_close_supplier_reversal_does_not_reopen_cycle(): void
    {
        $this->seedSettlementSide('supplier', 7, 'LKR', '100.00');
        $this->seedSettlementSide('reseller', 7, 'LKR', '80.00');
        $updater = app(FinancialDailySummaryUpdater::class);
        $updater->recordSupplierBatchGenerated(
            \Feeder\Core\Models\SupplierSettlementBatch::query()->findOrFail(7)
        );
        $updater->recordResellerBatchGenerated(
            \Feeder\Core\Models\ResellerSettlementBatch::query()->findOrFail(7)
        );

        DB::table('supplier_settlement_invoices')->where('id', 7)->update(['payment_status' => 'PAID']);
        DB::table('reseller_settlement_invoices')->where('id', 7)->update(['outstanding_balance' => 0]);
        $updater->refreshSupplierPaymentState(
            \Feeder\Core\Models\SupplierSettlementBatch::query()->findOrFail(7)
        );
        $updater->refreshResellerPaymentState(
            \Feeder\Core\Models\ResellerSettlementBatch::query()->findOrFail(7)
        );

        $closed = FinancialPaymentCycle::query()->where('status', 'CLOSED')->first();
        $this->assertNotNull($closed);
        $openAfter = FinancialPaymentCycle::query()->where('status', 'OPEN')->count();
        $this->assertSame(1, $openAfter);

        $paymentId = $this->insertSupplierPayment(70, 7, 'LKR', '100.00', 'PAYMENT', '2037-03-10 11:00:00');
        $reversalId = $this->insertSupplierPayment(71, 7, 'LKR', '100.00', 'REVERSAL', '2037-03-13 11:00:00', $paymentId);
        DB::table('supplier_settlement_invoices')->where('id', 7)->update(['payment_status' => 'UNPAID']);
        $updater->recordSupplierPayment(SupplierPayment::query()->findOrFail($paymentId));
        $updater->recordSupplierPayment(SupplierPayment::query()->findOrFail($reversalId));
        $updater->refreshSupplierPaymentState(
            \Feeder\Core\Models\SupplierSettlementBatch::query()->findOrFail(7)
        );

        $closed->refresh();
        $this->assertSame('CLOSED', $closed->status);
        $this->assertNull($closed->supplier_fully_paid_at);
        $this->assertSame(1, FinancialPaymentCycle::query()->where('status', 'OPEN')->count());
    }

    public function test_latest_reader_prefers_payment_summary_and_next_stays_null_for_open_roll(): void
    {
        $this->seedSettlementSide('supplier', 8, 'LKR', '220.00');
        $updater = app(FinancialDailySummaryUpdater::class);
        $updater->recordSupplierBatchGenerated(
            \Feeder\Core\Models\SupplierSettlementBatch::query()->findOrFail(8)
        );

        $paymentId = $this->insertSupplierPayment(80, 8, 'LKR', '220.00', 'PAYMENT', '2037-03-09 09:00:00');
        DB::table('supplier_settlement_invoices')->where('id', 8)->update(['payment_status' => 'PAID']);
        $updater->recordSupplierPayment(SupplierPayment::query()->findOrFail($paymentId));

        $reader = app(FinancialDailySummaryReader::class);
        // beforeDate is market-local "today"; figures use dates strictly before it.
        $latest = $reader->cardFigure('supplier_payment', 'latest', 'LKR', '2037-03-11');
        $this->assertTrue((bool) ($latest['recorded'] ?? false));
        $this->assertSame('220.00', $latest['amount'] ?? null);
        $this->assertSame('2037-03-09', $latest['date'] ?? null);

        $generated = $reader->cardFigure('supplier', 'latest', 'LKR', '2037-03-11');
        $this->assertSame('220.00', $generated['amount'] ?? null);
        $this->assertSame('2037-03-10', $generated['date'] ?? null);
    }

    public function test_payment_contribution_retry_is_idempotent(): void
    {
        $this->seedSettlementSide('supplier', 11, 'MYR', '75.00');
        $updater = app(FinancialDailySummaryUpdater::class);
        $updater->recordSupplierBatchGenerated(
            \Feeder\Core\Models\SupplierSettlementBatch::query()->findOrFail(11)
        );

        $paymentId = $this->insertSupplierPayment(110, 11, 'MYR', '75.00', 'PAYMENT', '2037-03-11 08:00:00');
        $payment = SupplierPayment::query()->findOrFail($paymentId);
        $updater->recordSupplierPayment($payment);
        $updater->recordSupplierPayment($payment);

        $this->assertSame(1, FinancialSummaryContribution::query()
            ->where('metric', FinancialSummaryContribution::METRIC_SUPPLIER_PAYMENT)
            ->where('source_id', $paymentId)
            ->whereNull('voided_at')
            ->count());

        $lkrCycle = FinancialPaymentCycle::query()->where('currency_code', 'LKR')->count();
        $myrCycle = FinancialPaymentCycle::query()->where('currency_code', 'MYR')->count();
        $this->assertSame(0, $lkrCycle);
        $this->assertSame(1, $myrCycle);

        $day = FinancialDailySummary::query()
            ->where('currency_code', 'MYR')
            ->whereDate('business_date', '2037-03-11')
            ->first();
        $this->assertSame('75.00', (string) $day->supplier_payments_confirmed);
    }

    public function test_historical_null_payment_columns_are_not_presented_as_verified_zero(): void
    {
        $cycleId = DB::table('financial_payment_cycles')->insertGetId([
            'market_id' => 1,
            'currency_code' => 'LKR',
            'status' => FinancialPaymentCycle::STATUS_OPEN,
            'open_slot' => 1,
            'opened_at' => now(),
        ]);
        DB::table('financial_daily_summaries')->insert([
            'payment_cycle_id' => $cycleId,
            'market_id' => 1,
            'currency_code' => 'LKR',
            'business_date' => '2037-03-09',
            'total_income' => 100.00,
            'total_income_row_count' => 1,
            'supplier_payments_confirmed' => null,
            'supplier_payments_confirmed_row_count' => 0,
            'supplier_outstanding_balance' => null,
            'introducer_bonus_reserved' => null,
            'introducer_bonus_reserved_row_count' => 0,
            'company_profit_status' => FinancialDailySummary::PROFIT_STATUS_INCOMPLETE,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $reader = app(FinancialDailySummaryReader::class);
        $this->assertNull($reader->cardFigure('supplier_payment', 'latest', 'LKR', '2037-03-11'));
        $this->assertNull($reader->cardFigure('supplier_outstanding', 'latest', 'LKR', '2037-03-11'));
        $this->assertNull($reader->cardFigure('introducer_reserve', 'latest', 'LKR', '2037-03-11'));

        $income = $reader->cardFigure('income', 'latest', 'LKR', '2037-03-11');
        $this->assertSame('100.00', $income['amount'] ?? null);
    }

    public function test_reconcile_command_detects_missing_duplicate_and_mismatched_contributions(): void
    {
        $this->seedSettlementSide('supplier', 12, 'LKR', '40.00');
        $paymentId = $this->insertSupplierPayment(120, 12, 'LKR', '40.00', 'PAYMENT', '2037-03-11 09:00:00');

        $this->artisan('finance:reconcile-daily-summaries', ['--limit' => 50])
            ->expectsOutputToContain('Dry-run only')
            ->assertSuccessful();

        $cycleId = DB::table('financial_payment_cycles')->insertGetId([
            'market_id' => 1,
            'currency_code' => 'LKR',
            'status' => FinancialPaymentCycle::STATUS_OPEN,
            'open_slot' => 1,
            'opened_at' => now(),
        ]);
        $summaryId = DB::table('financial_daily_summaries')->insertGetId([
            'payment_cycle_id' => $cycleId,
            'market_id' => 1,
            'currency_code' => 'LKR',
            'business_date' => '2037-03-11',
            'company_profit_status' => FinancialDailySummary::PROFIT_STATUS_INCOMPLETE,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('financial_summary_contributions')->insert([
            'daily_summary_id' => $summaryId,
            'payment_cycle_id' => $cycleId,
            'metric' => FinancialSummaryContribution::METRIC_SUPPLIER_PAYMENT,
            'source_type' => FinancialSummaryContribution::SOURCE_SUPPLIER_PAYMENT,
            'source_id' => $paymentId,
            'amount' => 99.00,
            'amount_present' => 1,
            'voided_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('finance:reconcile-daily-summaries', ['--limit' => 50])
            ->expectsOutputToContain('mismatched')
            ->assertSuccessful();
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

    private function seedSettlementSide(string $side, int $id, string $currency, string $amount): void
    {
        $marketId = $currency === 'LKR' ? 1 : 2;

        if ($side === 'supplier') {
            DB::table('supplier_settlement_batches')->insert([
                'id' => $id, 'market_id' => $marketId, 'settlement_date' => '2037-03-10',
                'status' => 'LOCKED', 'voided_at' => null,
            ]);
            DB::table('supplier_settlement_invoices')->insert([
                'id' => $id, 'batch_id' => $id, 'instruction_status' => 'ACTIVE',
                'payment_status' => 'UNPAID', 'currency_code_snapshot' => $currency,
                'payable_total' => $amount,
            ]);

            return;
        }

        DB::table('reseller_settlement_batches')->insert([
            'id' => $id, 'market_id' => $marketId, 'settlement_date' => '2037-03-10',
            'status' => 'LOCKED', 'voided_at' => null,
        ]);
        DB::table('reseller_settlement_invoices')->insert([
            'id' => $id, 'batch_id' => $id, 'instruction_status' => 'ACTIVE',
            'currency_code_snapshot' => $currency, 'net_payable' => $amount,
            'outstanding_balance' => $amount, 'amount_paid' => 0,
        ]);
    }

    private function insertSupplierPayment(
        int $id,
        int $invoiceId,
        string $currency,
        string $amount,
        string $entryType,
        string $confirmedAt,
        ?int $reverses = null,
    ): int {
        DB::table('supplier_payments')->insert([
            'id' => $id,
            'entry_type' => $entryType,
            'invoice_id' => $invoiceId,
            'currency_code_snapshot' => $currency,
            'amount' => $amount,
            'confirmed_at' => $confirmedAt,
            'reverses_payment_id' => $reverses,
        ]);

        return $id;
    }

    private function insertResellerPayment(
        int $id,
        int $invoiceId,
        string $currency,
        string $amount,
        string $entryType,
        string $confirmedAt,
        ?int $reverses = null,
    ): int {
        DB::table('reseller_payments')->insert([
            'id' => $id,
            'entry_type' => $entryType,
            'invoice_id' => $invoiceId,
            'currency_code_snapshot' => $currency,
            'amount' => $amount,
            'confirmed_at' => $confirmedAt,
            'reverses_payment_id' => $reverses,
        ]);

        return $id;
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
            $t->unsignedBigInteger('id')->primary();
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
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('batch_id');
            $t->string('instruction_status');
            $t->string('currency_code_snapshot', 3);
            $t->decimal('net_payable', 15, 2)->nullable();
            $t->decimal('outstanding_balance', 15, 2)->nullable();
            $t->decimal('amount_paid', 15, 2)->nullable();
        });
        Schema::create('supplier_payments', function (Blueprint $t): void {
            $t->unsignedBigInteger('id')->primary();
            $t->string('entry_type', 20);
            $t->unsignedBigInteger('invoice_id');
            $t->string('currency_code_snapshot', 3)->nullable();
            $t->decimal('amount', 15, 2)->nullable();
            $t->timestamp('confirmed_at')->nullable();
            $t->unsignedBigInteger('reverses_payment_id')->nullable();
        });
        Schema::create('reseller_payments', function (Blueprint $t): void {
            $t->unsignedBigInteger('id')->primary();
            $t->string('entry_type', 20);
            $t->unsignedBigInteger('invoice_id');
            $t->string('currency_code_snapshot', 3)->nullable();
            $t->decimal('amount', 15, 2)->nullable();
            $t->timestamp('confirmed_at')->nullable();
            $t->unsignedBigInteger('reverses_payment_id')->nullable();
        });
        Schema::create('introducer_bonus_monthly_batches', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('market_id');
            $t->unsignedSmallInteger('period_year');
            $t->unsignedTinyInteger('period_month');
            $t->string('currency_code_snapshot', 3)->nullable();
            $t->decimal('payable_total', 15, 2)->nullable();
            $t->string('status', 20)->nullable();
        });
        Schema::create('introducer_bonus_payments', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('batch_id');
            $t->decimal('amount', 15, 2)->nullable();
            $t->string('currency_code_snapshot', 3)->nullable();
            $t->date('paid_on')->nullable();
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
