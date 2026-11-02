<?php

namespace Tests\Feature\Finance;

use App\Services\Finance\FinancialDailySummaryBackfillService;
use Feeder\Core\Models\FinancialDailySummary;
use Feeder\Core\Models\FinancialSummaryContribution;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Isolated financial daily summary backfill from courier remittance applications.
 * Uses a scratch MySQL schema only — never writes the shared dropshipping database.
 */
class FinancialDailySummaryBackfillTest extends TestCase
{
    private const SCRATCH_DATABASE = 'feeder_financial_summary_backfill_test';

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
        $this->seedBase();
    }

    protected function tearDown(): void
    {
        DB::purge('mysql');
        (new \PDO('mysql:host=127.0.0.1;port=3306', 'root', 'admin'))
            ->exec('DROP DATABASE IF EXISTS '.self::SCRATCH_DATABASE);
        parent::tearDown();
    }

    public function test_dry_run_reports_expected_totals_without_writing(): void
    {
        $this->seedOrder(10, 1, 'LKR');
        $this->seedOrder(11, 1, 'LKR');
        $this->insertRemittance(999, 10, '2037-03-10', 'LKR', '1100.00', '100.00', '1000.00');
        $this->insertRemittance(999, 11, '2037-03-11', 'LKR', '500.00', '50.00', '450.00');

        $beforeContributions = DB::table('financial_summary_contributions')->count();
        $beforeSummaries = DB::table('financial_daily_summaries')->count();
        $beforeCycles = DB::table('financial_payment_cycles')->count();

        $exit = Artisan::call('finance:backfill-daily-summaries', [
            '--import-id' => 999,
        ]);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Dry run. No financial summary contributions were written.', $output);
        $this->assertStringContainsString('2037-03-10', $output);
        $this->assertStringContainsString('2037-03-11', $output);
        $this->assertStringContainsString('1100.00', $output);
        $this->assertStringContainsString('500.00', $output);

        $plan = app(FinancialDailySummaryBackfillService::class)->plan(999);
        $this->assertFalse($plan['writes']);
        $this->assertSame(2, $plan['application_count']);
        $this->assertSame(2, $plan['candidate_count']);
        $this->assertSame(0, $plan['already_complete_count']);
        $this->assertSame('1600.00', $plan['contribution_totals']['expected_income']);
        $this->assertSame('150.00', $plan['contribution_totals']['expected_courier']);
        $this->assertSame('0.00', $plan['contribution_totals']['existing_income']);
        $this->assertSame('0.00', $plan['contribution_totals']['existing_courier']);

        $this->assertSame($beforeContributions, DB::table('financial_summary_contributions')->count());
        $this->assertSame($beforeSummaries, DB::table('financial_daily_summaries')->count());
        $this->assertSame($beforeCycles, DB::table('financial_payment_cycles')->count());
    }

    public function test_import_filter_excludes_other_imports(): void
    {
        $this->seedOrder(20, 1, 'LKR');
        $this->seedOrder(21, 1, 'LKR');
        $this->insertRemittance(999, 20, '2037-03-10', 'LKR', '200.00', '20.00', '180.00');
        $this->insertRemittance(998, 21, '2037-03-10', 'LKR', '900.00', '90.00', '810.00');

        $plan = app(FinancialDailySummaryBackfillService::class)->plan(999);

        $this->assertSame(1, $plan['application_count']);
        $this->assertSame('200.00', $plan['contribution_totals']['expected_income']);
        $this->assertSame('20.00', $plan['contribution_totals']['expected_courier']);
        $this->assertSame(1, count($plan['expected_by_date_currency']));
    }

    public function test_execute_writes_correct_date_currency_totals_via_updater(): void
    {
        $this->seedOrder(30, 1, 'LKR');
        $this->seedOrder(31, 1, 'LKR');
        $this->seedOrder(32, 2, 'MYR');
        $a1 = $this->insertRemittance(999, 30, '2037-03-10', 'LKR', '1100.00', '100.00', '1000.00');
        $a2 = $this->insertRemittance(999, 31, '2037-03-10', 'LKR', '400.00', '40.00', '360.00');
        $a3 = $this->insertRemittance(999, 32, '2037-03-10', 'MYR', '50.00', '5.00', '45.00');

        $exit = Artisan::call('finance:backfill-daily-summaries', [
            '--import-id' => 999,
            '--execute' => true,
            '--confirm-backfill' => true,
            '--authorize-import-999' => FinancialDailySummaryBackfillService::AUTHORIZATION,
        ]);

        $this->assertSame(0, $exit);
        $this->assertSame(6, FinancialSummaryContribution::query()->whereNull('voided_at')->count());
        $this->assertSame(2, FinancialDailySummary::query()->count());

        $lkr = FinancialDailySummary::query()->where('currency_code', 'LKR')->first();
        $myr = FinancialDailySummary::query()->where('currency_code', 'MYR')->first();
        $this->assertNotNull($lkr);
        $this->assertNotNull($myr);
        $this->assertSame('1500.00', (string) $lkr->total_income);
        $this->assertSame('140.00', (string) $lkr->courier_charges);
        $this->assertSame('50.00', (string) $myr->total_income);
        $this->assertSame('5.00', (string) $myr->courier_charges);

        foreach ([$a1, $a2, $a3] as $applicationId) {
            $this->assertTrue(
                FinancialSummaryContribution::query()
                    ->where('source_type', FinancialSummaryContribution::SOURCE_COURIER_REMITTANCE)
                    ->where('source_id', $applicationId)
                    ->where('metric', FinancialSummaryContribution::METRIC_INCOME)
                    ->whereNull('voided_at')
                    ->exists()
            );
            $this->assertTrue(
                FinancialSummaryContribution::query()
                    ->where('source_type', FinancialSummaryContribution::SOURCE_COURIER_REMITTANCE)
                    ->where('source_id', $applicationId)
                    ->where('metric', FinancialSummaryContribution::METRIC_COURIER)
                    ->whereNull('voided_at')
                    ->exists()
            );
        }
    }

    public function test_execute_refuses_non_999_import_and_wrong_authorization(): void
    {
        $this->seedOrder(40, 1, 'LKR');
        $this->insertRemittance(998, 40, '2037-03-10', 'LKR', '100.00', '10.00', '90.00');

        $service = app(FinancialDailySummaryBackfillService::class);

        try {
            $service->execute(998, FinancialDailySummaryBackfillService::AUTHORIZATION);
            $this->fail('Expected non-999 execute to be refused.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('accepts only import 999', $exception->getMessage());
        }

        $this->seedOrder(41, 1, 'LKR');
        $this->insertRemittance(999, 41, '2037-03-10', 'LKR', '100.00', '10.00', '90.00');

        try {
            $service->execute(999, 'WRONG-PHRASE');
            $this->fail('Expected wrong authorization to be refused.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('exact authorization phrase', $exception->getMessage());
        }

        $this->assertSame(0, DB::table('financial_summary_contributions')->count());
    }

    public function test_failure_rolls_back_partial_writes(): void
    {
        $this->seedOrder(50, 1, 'LKR');
        $this->insertRemittance(999, 50, '2037-03-10', 'LKR', '300.00', '30.00', '270.00');

        // Second CRA points at a missing market so openCycle() fails after the first write.
        DB::table('orders')->insert([
            'id' => 51,
            'market_id' => 99999,
            'currency_id' => 1,
            'customer_payable_amount' => 200,
            'reseller_id' => 1,
        ]);
        $this->insertRemittance(999, 51, '2037-03-10', 'LKR', '200.00', '20.00', '180.00');

        $before = DB::table('financial_summary_contributions')->count();
        $service = app(FinancialDailySummaryBackfillService::class);

        try {
            $service->execute(999, FinancialDailySummaryBackfillService::AUTHORIZATION);
            $this->fail('Expected backfill to abort on missing market.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('rolled back', $exception->getMessage());
        }

        $this->assertSame($before, DB::table('financial_summary_contributions')->count());
        $this->assertSame(0, DB::table('financial_daily_summaries')->count());
        $this->assertSame(0, DB::table('financial_payment_cycles')->count());
    }

    public function test_rerun_is_idempotent_and_does_not_touch_unrelated_sources(): void
    {
        $this->seedOrder(60, 1, 'LKR');
        $applicationId = $this->insertRemittance(999, 60, '2037-03-10', 'LKR', '800.00', '80.00', '720.00');

        // Pre-existing unrelated earning contribution on a manually created summary path
        // is represented as a non-courier source row created after the first backfill.
        $service = app(FinancialDailySummaryBackfillService::class);
        $first = $service->execute(999, FinancialDailySummaryBackfillService::AUTHORIZATION);
        $this->assertSame(1, $first['processed_count']);

        $summary = FinancialDailySummary::query()->firstOrFail();
        DB::table('financial_summary_contributions')->insert([
            'daily_summary_id' => $summary->id,
            'payment_cycle_id' => $summary->payment_cycle_id,
            'metric' => FinancialSummaryContribution::METRIC_SERVICE_CHARGE,
            'source_type' => FinancialSummaryContribution::SOURCE_EARNING,
            'source_id' => 777,
            'order_id' => 60,
            'amount' => 12.00,
            'amount_present' => 1,
            'meta' => null,
            'voided_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $second = $service->execute(999, FinancialDailySummaryBackfillService::AUTHORIZATION);
        $this->assertSame(1, $second['processed_count']);
        $this->assertSame(0, $second['missing_income_count']);
        $this->assertSame(0, $second['missing_courier_count']);

        $this->assertSame(1, FinancialSummaryContribution::query()
            ->where('source_type', FinancialSummaryContribution::SOURCE_COURIER_REMITTANCE)
            ->where('source_id', $applicationId)
            ->where('metric', FinancialSummaryContribution::METRIC_INCOME)
            ->whereNull('voided_at')
            ->count());
        $this->assertSame(1, FinancialSummaryContribution::query()
            ->where('source_type', FinancialSummaryContribution::SOURCE_COURIER_REMITTANCE)
            ->where('source_id', $applicationId)
            ->where('metric', FinancialSummaryContribution::METRIC_COURIER)
            ->whereNull('voided_at')
            ->count());
        $this->assertSame(1, FinancialSummaryContribution::query()
            ->where('source_type', FinancialSummaryContribution::SOURCE_EARNING)
            ->where('source_id', 777)
            ->whereNull('voided_at')
            ->count());

        $summary->refresh();
        $this->assertSame('800.00', (string) $summary->total_income);
        $this->assertSame('80.00', (string) $summary->courier_charges);
        $this->assertSame('12.00', (string) $summary->service_charge);
    }

    public function test_command_requires_confirm_flag_for_execute(): void
    {
        $this->seedOrder(70, 1, 'LKR');
        $this->insertRemittance(999, 70, '2037-03-10', 'LKR', '100.00', '10.00', '90.00');

        $exit = Artisan::call('finance:backfill-daily-summaries', [
            '--import-id' => 999,
            '--execute' => true,
            '--authorize-import-999' => FinancialDailySummaryBackfillService::AUTHORIZATION,
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Pass --execute and --confirm-backfill together', Artisan::output());
        $this->assertSame(0, DB::table('financial_summary_contributions')->count());
    }

    public function test_shared_database_fingerprint_rejects_mismatched_population(): void
    {
        $this->seedOrder(80, 1, 'LKR');
        $this->insertRemittance(999, 80, '2037-03-10', 'LKR', '100.00', '10.00', '90.00');

        $service = app(FinancialDailySummaryBackfillService::class);
        config(['database.connections.mysql.database' => FinancialDailySummaryBackfillService::SHARED_DATABASE]);

        $this->assertTrue($service->isSharedDatabase());

        $plan = $service->plan(999);
        try {
            $service->assertSharedImport999Fingerprint($plan);
            $this->fail('Expected fingerprint mismatch to abort.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('expected 1857 courier remittance applications', $exception->getMessage());
        }

        $this->assertSame(0, DB::table('financial_summary_contributions')->count());
    }

    private function seedBase(): void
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
        int $importId,
        int $orderId,
        string $date,
        string $currency,
        string $gross,
        string $charge,
        string $net,
    ): int {
        return (int) DB::table('courier_remittance_applications')->insertGetId([
            'uuid' => sprintf('aaaaaaaa-bbbb-cccc-dddd-%012d', $orderId),
            'order_id' => $orderId,
            'courier_receipt_import_id' => $importId,
            'business_date' => $date,
            'currency_code' => $currency,
            'gross_remittance_amount' => $gross,
            'courier_charge_amount' => $charge,
            'net_remittance_amount' => $net,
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
            $t->uuid('uuid')->nullable();
            $t->unsignedBigInteger('order_id')->unique();
            $t->unsignedBigInteger('courier_receipt_import_id')->nullable();
            $t->date('business_date')->nullable();
            $t->string('currency_code', 3)->nullable();
            $t->decimal('gross_remittance_amount', 15, 2)->nullable();
            $t->decimal('courier_charge_amount', 15, 2)->nullable();
            $t->decimal('net_remittance_amount', 15, 2)->nullable();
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
