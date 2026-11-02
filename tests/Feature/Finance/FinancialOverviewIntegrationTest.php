<?php

namespace Tests\Feature\Finance;

use App\Services\Finance\AdminFinancialOverviewService;
use App\Services\Finance\FinancialOverviewBonusService;
use App\Services\Finance\FinancialOverviewMetricReader;
use App\Services\Finance\FinancialOverviewPeriod;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Feeder\Core\Services\IntroducerBonus\IntroducerBonusMonthlySettlementService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * Runs against a throw-away MySQL schema created and dropped per test, so it never
 * touches the shared `dropshipping` database. Minimal tables are built by hand.
 */
class FinancialOverviewIntegrationTest extends TestCase
{
    private const SCRATCH_DATABASE = 'feeder_overview_integration_test';

    protected function setUp(): void
    {
        parent::setUp();

        putenv('FEEDER_FINANCE_NEXT_PAYMENT_ZERO_METRICS');
        unset($_ENV['FEEDER_FINANCE_NEXT_PAYMENT_ZERO_METRICS'], $_SERVER['FEEDER_FINANCE_NEXT_PAYMENT_ZERO_METRICS']);
        config(['app.env' => 'testing']);

        // A throw-away MySQL schema keeps the shared `dropshipping` database untouched.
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

        // 2037-03-10 20:00 UTC is already 11 March in Colombo and Kuala Lumpur.
        Carbon::setTestNow('2037-03-10 20:00:00');
        CarbonImmutable::setTestNow('2037-03-10 20:00:00');

        $this->createTables();
        $this->seedMarkets();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        Mockery::close();

        DB::purge('mysql');
        (new \PDO('mysql:host=127.0.0.1;port=3306', 'root', 'admin'))->exec('DROP DATABASE IF EXISTS '.self::SCRATCH_DATABASE);

        parent::tearDown();
    }

    public function test_latest_mode_uses_last_completed_business_day_and_keeps_currencies_apart(): void
    {
        $this->seedLedger();
        $cards = $this->service()->overviewCards()['modes']['latest'];

        // 11 March is the market-local today, so it is excluded; 10 March is the latest day.
        // Income is COD gross (net + courier on seeded remittances), not net remittance.
        $this->assertSame(275.0, $this->amount($cards['income'], 'LKR'));
        $this->assertSame('2037-03-10', $cards['income']['currencies']['LKR']['date']);
        $this->assertSame(8.0, $this->amount($cards['income'], 'MYR'));
        $this->assertSame(25.0, $this->amount($cards['courier'], 'LKR'));
        $this->assertSame(1.0, $this->amount($cards['courier'], 'MYR'));
        $this->assertSame(5.0, $this->amount($cards['service_charge'], 'LKR'));
        $this->assertNull($this->amount($cards['service_charge'], 'MYR'));
    }

    public function test_next_mode_excludes_earnings_already_claimed_by_a_settlement(): void
    {
        $this->seedLedger();
        $cards = $this->service()->overviewCards()['modes']['next'];

        // Income/courier: applied remittances not claimed by an active invoice line
        // (orders 1, 2, 4 LKR; order 5 MYR). Order 3 is claimed. Service charge still
        // needs an unclaimed earning.
        $this->assertSame(1428.0, $this->amount($cards['income'], 'LKR'));
        $this->assertSame(129.0, $this->amount($cards['courier'], 'LKR'));
        $this->assertSame(3.0, $this->amount($cards['service_charge'], 'LKR'));
        $this->assertSame(8.0, $this->amount($cards['income'], 'MYR'));
        $this->assertSame(1.0, $this->amount($cards['courier'], 'MYR'));
    }

    public function test_next_mode_ignores_voided_settlement_claims(): void
    {
        $this->seedLedger();

        DB::table('reseller_settlement_invoices')->insert([
            'id' => 999,
            'batch_id' => 1,
            'instruction_status' => 'VOIDED',
            'currency_code_snapshot' => 'LKR',
            'net_payable' => 999,
            'outstanding_balance' => 0,
        ]);
        DB::table('reseller_settlement_invoice_lines')->insert([
            'id' => 999,
            'invoice_id' => 999,
            'earning_obligation_id' => 1,
            'order_id' => 2,
        ]);

        $cards = $this->service()->overviewCards()['modes']['next'];

        $this->assertSame(1428.0, $this->amount($cards['income'], 'LKR'));
        $this->assertSame(129.0, $this->amount($cards['courier'], 'LKR'));
        $this->assertSame(3.0, $this->amount($cards['service_charge'], 'LKR'));
    }

    public function test_next_payment_cutoff_requires_both_latest_batches_to_be_settled(): void
    {
        $this->seedLedger();

        DB::table('supplier_settlement_batches')->update(['status' => 'SETTLED']);
        DB::table('reseller_settlement_batches')->update(['status' => 'OPEN']);
        $this->assertNull($this->completedSettlementCutoff());

        DB::table('supplier_settlement_batches')->update(['status' => 'OPEN']);
        DB::table('reseller_settlement_batches')->update(['status' => 'SETTLED']);
        $this->assertNull($this->completedSettlementCutoff());

        DB::table('supplier_settlement_batches')->update(['status' => 'SETTLED']);
        DB::table('reseller_settlement_batches')->update(['status' => 'SETTLED']);
        $this->assertSame('2037-03-08', $this->completedSettlementCutoff());

        DB::table('supplier_settlement_batches')->update(['status' => 'OPEN']);
        DB::table('reseller_settlement_batches')->update(['status' => 'OPEN']);
        $this->assertNull($this->completedSettlementCutoff());
    }

    public function test_next_payment_cutoff_advances_for_locked_fully_paid_batches_but_not_locked_alone(): void
    {
        DB::table('supplier_settlement_batches')->insert([
            'id' => 10,
            'settlement_date' => '2037-03-07',
            'status' => 'LOCKED',
            'closed_at' => null,
            'voided_at' => null,
        ]);
        DB::table('reseller_settlement_batches')->insert([
            'id' => 10,
            'settlement_date' => '2037-03-07',
            'status' => 'LOCKED',
            'closed_at' => null,
            'voided_at' => null,
        ]);
        DB::table('supplier_settlement_invoices')->insert([
            'batch_id' => 10,
            'instruction_status' => 'ACTIVE',
            'payment_status' => 'UNPAID',
            'currency_code_snapshot' => 'LKR',
            'payable_total' => 10,
        ]);
        DB::table('reseller_settlement_invoices')->insert([
            'batch_id' => 10,
            'instruction_status' => 'ACTIVE',
            'currency_code_snapshot' => 'LKR',
            'net_payable' => 10,
            'outstanding_balance' => 10,
        ]);
        $this->assertNull($this->completedSettlementCutoff());

        DB::table('supplier_settlement_invoices')->where('batch_id', 10)->update(['payment_status' => 'PAID']);
        DB::table('reseller_settlement_invoices')->where('batch_id', 10)->update(['outstanding_balance' => 0]);
        $this->assertSame('2037-03-07', $this->completedSettlementCutoff());
    }

    public function test_next_payment_cutoff_skips_empty_shells_and_blocks_on_partial_reseller_payment(): void
    {
        DB::table('supplier_settlement_batches')->insert([
            ['id' => 20, 'settlement_date' => '2037-03-06', 'status' => 'LOCKED', 'closed_at' => null, 'voided_at' => null],
            ['id' => 21, 'settlement_date' => '2037-03-09', 'status' => 'OPEN', 'closed_at' => null, 'voided_at' => null],
        ]);
        DB::table('reseller_settlement_batches')->insert([
            ['id' => 20, 'settlement_date' => '2037-03-06', 'status' => 'LOCKED', 'closed_at' => null, 'voided_at' => null],
            ['id' => 21, 'settlement_date' => '2037-03-09', 'status' => 'OPEN', 'closed_at' => null, 'voided_at' => null],
        ]);
        DB::table('supplier_settlement_invoices')->insert([
            'batch_id' => 20,
            'instruction_status' => 'ACTIVE',
            'payment_status' => 'PAID',
            'currency_code_snapshot' => 'LKR',
            'payable_total' => 5,
        ]);
        DB::table('reseller_settlement_invoices')->insert([
            [
                'batch_id' => 20,
                'instruction_status' => 'ACTIVE',
                'currency_code_snapshot' => 'LKR',
                'net_payable' => 5,
                'outstanding_balance' => 0,
            ],
            [
                'batch_id' => 20,
                'instruction_status' => 'VOIDED',
                'currency_code_snapshot' => 'LKR',
                'net_payable' => 999,
                'outstanding_balance' => 999,
            ],
        ]);

        // Empty OPEN shells on 2037-03-09 are ignored; paid LOCKED batches on 2037-03-06 qualify.
        $this->assertSame('2037-03-06', $this->completedSettlementCutoff());

        DB::table('reseller_settlement_invoices')->insert([
            'batch_id' => 21,
            'instruction_status' => 'ACTIVE',
            'currency_code_snapshot' => 'LKR',
            'net_payable' => 40,
            'outstanding_balance' => 15,
        ]);
        DB::table('supplier_settlement_invoices')->insert([
            'batch_id' => 21,
            'instruction_status' => 'ACTIVE',
            'payment_status' => 'PAID',
            'currency_code_snapshot' => 'MYR',
            'payable_total' => 1,
        ]);
        $this->assertNull($this->completedSettlementCutoff());
    }

    public function test_overview_cards_do_not_lock_open_payment_cycles(): void
    {
        Schema::create('financial_payment_cycles', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('market_id')->nullable();
            $t->string('currency_code', 3);
            $t->string('status', 16);
            $t->unsignedTinyInteger('open_slot')->nullable();
            $t->timestamp('opened_at')->nullable();
            $t->timestamps();
        });
        DB::table('financial_payment_cycles')->insert([
            'market_id' => 1,
            'currency_code' => 'LKR',
            'status' => 'OPEN',
            'open_slot' => 1,
            'opened_at' => '2037-03-10 12:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->seedLedger();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->service()->overviewCards();
        $forUpdate = collect(DB::getQueryLog())->filter(
            static fn (array $query): bool => str_contains(strtoupper($query['query']), 'FOR UPDATE')
        );
        DB::disableQueryLog();

        $this->assertCount(0, $forUpdate);
        $this->assertSame('OPEN', DB::table('financial_payment_cycles')->value('status'));
    }

    public function test_next_mode_excludes_orders_claimed_only_via_invoice_line_order_id(): void
    {
        $this->seedLedger();

        // Claim order 2 by line.order_id without linking the earning obligation id.
        DB::table('reseller_settlement_invoices')->insert([
            'id' => 50,
            'batch_id' => 1,
            'instruction_status' => 'ACTIVE',
            'currency_code_snapshot' => 'LKR',
            'net_payable' => 200,
            'outstanding_balance' => 200,
        ]);
        DB::table('reseller_settlement_invoice_lines')->insert([
            'id' => 50,
            'invoice_id' => 50,
            'earning_obligation_id' => null,
            'order_id' => 2,
        ]);

        $cards = $this->service()->overviewCards()['modes']['next'];

        // Order 2 claimed; orders 1 and 4 remain unclaimed remittances.
        $this->assertSame(1208.0, $this->amount($cards['income'], 'LKR'));
        $this->assertSame(109.0, $this->amount($cards['courier'], 'LKR'));
        $this->assertSame(0.0, $this->amount($cards['service_charge'], 'LKR'));
    }

    public function test_next_mode_resets_to_zero_after_completed_cycle_and_keeps_currencies_separate(): void
    {
        $this->seedLedger();

        $cards = $this->service()->overviewCards()['modes']['next'];
        $this->assertSame(1428.0, $this->amount($cards['income'], 'LKR'));
        $this->assertSame(129.0, $this->amount($cards['courier'], 'LKR'));
        $this->assertSame(3.0, $this->amount($cards['service_charge'], 'LKR'));
        $this->assertSame(15.0, (float) ($cards['fine_return']['currencies']['LKR']['return']['amount'] ?? 0));

        DB::table('courier_remittance_applications')->delete();
        DB::table('reseller_earning_obligations')->delete();
        DB::table('reseller_debt_obligations')->delete();

        $zero = $this->service()->overviewCards()['modes']['next'];
        $this->assertSame('0.00', (string) ($zero['income']['currencies']['LKR']['amount'] ?? '0.00'));
        $this->assertSame('0.00', (string) ($zero['courier']['currencies']['LKR']['amount'] ?? '0.00'));
        $this->assertSame('0.00', (string) ($zero['service_charge']['currencies']['LKR']['amount'] ?? '0.00'));
        $this->assertSame('0.00', (string) ($zero['fine_return']['currencies']['LKR']['combined'] ?? '0.00'));

        DB::table('courier_remittance_applications')->insert([
            'order_id' => 99,
            'business_date' => '2037-03-10',
            'currency_code' => 'MYR',
            'gross_remittance_amount' => 10,
            'net_remittance_amount' => 8,
            'courier_charge_amount' => 2,
        ]);
        DB::table('reseller_earning_obligations')->insert([
            ['id' => 99, 'order_id' => 99, 'business_date' => '2037-03-10', 'currency_code_snapshot' => 'MYR', 'cod_amount_snapshot' => 8, 'service_charge_snapshot' => 4],
        ]);
        DB::table('reseller_debt_obligations')->insert([
            ['id' => 99, 'obligation_type' => 'RETURN_FINE', 'order_id' => 99, 'fine_condition' => 'BASE', 'effective_date' => '2037-03-10', 'currency_code_snapshot' => 'MYR', 'original_amount' => 25, 'outstanding_amount' => 25],
        ]);

        $mixed = $this->service()->overviewCards()['modes']['next'];
        $this->assertSame('0.00', (string) ($mixed['income']['currencies']['LKR']['amount'] ?? '0.00'));
        $this->assertSame(10.0, $this->amount($mixed['income'], 'MYR'));
        $this->assertSame(2.0, $this->amount($mixed['courier'], 'MYR'));
        $this->assertSame(4.0, $this->amount($mixed['service_charge'], 'MYR'));
        $this->assertSame(25.0, (float) ($mixed['fine_return']['currencies']['MYR']['return']['amount'] ?? 0));
    }

    public function test_next_payment_zero_override_disables_only_in_local_or_testing_and_only_for_targeted_metrics(): void
    {
        $this->seedLedger();

        $this->setNextPaymentZeroOverride(true, 'testing');
        $enabled = $this->service()->overviewCards()['modes']['next'];

        $this->assertSame('0.00', (string) ($enabled['courier']['currencies']['LKR']['amount'] ?? '0.00'));
        $this->assertSame('0.00', (string) ($enabled['service_charge']['currencies']['LKR']['amount'] ?? '0.00'));
        $this->assertSame('0.00', (string) ($enabled['fine_return']['currencies']['LKR']['fine']['amount'] ?? '0.00'));
        $this->assertSame('0.00', (string) ($enabled['fine_return']['currencies']['LKR']['return']['amount'] ?? '0.00'));
        $this->assertSame(1428.0, $this->amount($enabled['income'], 'LKR'));

        $this->setNextPaymentZeroOverride(true, 'production');
        $production = $this->service()->overviewCards()['modes']['next'];
        $this->assertSame(129.0, $this->amount($production['courier'], 'LKR'));
        $this->assertSame(3.0, $this->amount($production['service_charge'], 'LKR'));
        $this->assertSame(15.0, (float) ($production['fine_return']['currencies']['LKR']['return']['amount'] ?? 0));

        $this->setNextPaymentZeroOverride(false, 'testing');
        $disabled = $this->service()->overviewCards()['modes']['next'];
        $this->assertSame(129.0, $this->amount($disabled['courier'], 'LKR'));
        $this->assertSame(3.0, $this->amount($disabled['service_charge'], 'LKR'));
        $this->assertSame(15.0, (float) ($disabled['fine_return']['currencies']['LKR']['return']['amount'] ?? 0));
    }

    public function test_modes_return_different_values_from_different_events(): void
    {
        $this->seedLedger();
        $cards = $this->service()->overviewCards()['modes'];

        $this->assertNotEquals($cards['latest']['income']['currencies']['LKR']['amount'], $cards['next']['income']['currencies']['LKR']['amount']);
        $this->assertNotEquals($cards['latest']['supplier']['currencies']['LKR']['amount'], $cards['next']['supplier']['currencies']['LKR']['amount']);
    }

    public function test_fine_and_return_charges_are_separate_and_not_double_counted(): void
    {
        $this->seedLedger();
        $modes = $this->service()->overviewCards()['modes'];

        $latest = $modes['latest']['fine_return']['currencies']['LKR'];
        $this->assertSame(100.0, (float) $latest['fine']['amount']);
        $this->assertSame(15.0, (float) $latest['return']['amount']);
        $this->assertSame(115.0, (float) $latest['combined']);

        $next = $modes['next']['fine_return']['currencies']['LKR'];
        $this->assertSame('0.00', (string) ($next['fine']['amount'] ?? '0.00'));
        $this->assertSame(15.0, (float) $next['return']['amount']);
        $this->assertSame(15.0, (float) $next['combined']);

        $myr = $modes['latest']['fine_return']['currencies']['MYR'];
        $this->assertNull($myr['combined']);
    }

    public function test_supplier_and_reseller_use_latest_batch_and_outstanding_invoices(): void
    {
        $this->seedLedger();
        $modes = $this->service()->overviewCards()['modes'];

        $this->assertSame(60.0, $this->amount($modes['latest']['supplier'], 'LKR'));
        $this->assertSame('2037-03-06', $modes['latest']['supplier']['currencies']['LKR']['date']);
        $this->assertSame(70.0, $this->amount($modes['next']['supplier'], 'LKR'));
        $this->assertSame(20.0, $this->amount($modes['latest']['reseller'], 'LKR'));
        $this->assertSame('2037-03-09', $modes['latest']['reseller']['currencies']['LKR']['date']);
        $this->assertSame(80.0, $this->amount($modes['next']['reseller'], 'LKR'));
        $this->assertNull($this->amount($modes['latest']['supplier'], 'MYR'));
        $this->assertNull($this->amount($modes['latest']['reseller'], 'MYR'));
    }

    public function test_unpaid_generated_batches_are_not_treated_as_paid_on_latest_cards(): void
    {
        DB::table('supplier_settlement_batches')->insert([
            'id' => 10,
            'settlement_date' => '2037-03-09',
            'status' => 'LOCKED',
            'closed_at' => null,
            'voided_at' => null,
        ]);
        DB::table('supplier_settlement_invoices')->insert([
            'id' => 10,
            'batch_id' => 10,
            'instruction_status' => 'ACTIVE',
            'payment_status' => 'UNPAID',
            'currency_code_snapshot' => 'LKR',
            'payable_total' => 450.00,
        ]);
        DB::table('reseller_settlement_batches')->insert([
            'id' => 10,
            'settlement_date' => '2037-03-09',
            'status' => 'LOCKED',
            'closed_at' => null,
            'voided_at' => null,
        ]);
        DB::table('reseller_settlement_invoices')->insert([
            'id' => 10,
            'batch_id' => 10,
            'instruction_status' => 'ACTIVE',
            'currency_code_snapshot' => 'LKR',
            'net_payable' => 320.00,
            'outstanding_balance' => 320.00,
        ]);

        $modes = $this->service()->overviewCards()['modes'];

        $this->assertFalse($modes['latest']['supplier']['currencies']['LKR']['recorded']);
        $this->assertNull($modes['latest']['supplier']['currencies']['LKR']['amount']);
        $this->assertNull($modes['latest']['supplier']['currencies']['LKR']['date']);
        $this->assertFalse($modes['latest']['reseller']['currencies']['LKR']['recorded']);
        $this->assertNull($modes['latest']['reseller']['currencies']['LKR']['amount']);
        $this->assertNull($modes['latest']['reseller']['currencies']['LKR']['date']);

        $this->assertSame(450.0, $this->amount($modes['next']['supplier'], 'LKR'));
        $this->assertSame(320.0, $this->amount($modes['next']['reseller'], 'LKR'));

        // Persisted daily summaries holding generated batch totals must not be shown as paid on Latest cards.
        Schema::create('financial_payment_cycles', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('market_id')->nullable();
            $t->string('currency_code', 3);
            $t->string('status', 16);
            $t->unsignedTinyInteger('open_slot')->nullable();
            $t->timestamp('opened_at')->nullable();
            $t->timestamps();
        });
        Schema::create('financial_daily_summaries', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('payment_cycle_id');
            $t->unsignedBigInteger('market_id')->nullable();
            $t->string('currency_code', 3);
            $t->date('business_date');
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
            $t->timestamps();
        });
        $cycleId = (int) DB::table('financial_payment_cycles')->insertGetId([
            'market_id' => 1,
            'currency_code' => 'LKR',
            'status' => 'OPEN',
            'open_slot' => 1,
            'opened_at' => '2037-03-09 12:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('financial_daily_summaries')->insert([
            'payment_cycle_id' => $cycleId,
            'market_id' => 1,
            'currency_code' => 'LKR',
            'business_date' => '2037-03-09',
            'supplier_settlement_total' => 450.00,
            'supplier_settlement_row_count' => 1,
            'reseller_settlement_total' => 320.00,
            'reseller_settlement_row_count' => 1,
            'company_profit_status' => 'incomplete',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $withSummaries = $this->service()->overviewCards()['modes'];
        $this->assertFalse($withSummaries['latest']['supplier']['currencies']['LKR']['recorded']);
        $this->assertNull($withSummaries['latest']['supplier']['currencies']['LKR']['amount']);
        $this->assertFalse($withSummaries['latest']['reseller']['currencies']['LKR']['recorded']);
        $this->assertNull($withSummaries['latest']['reseller']['currencies']['LKR']['amount']);
    }

    public function test_partial_reseller_payments_and_confirmation_dates_do_not_mix_generated_and_outstanding(): void
    {
        DB::table('reseller_settlement_batches')->insert([
            'id' => 30,
            'settlement_date' => '2037-03-05',
            'status' => 'LOCKED',
            'closed_at' => null,
            'voided_at' => null,
        ]);
        DB::table('reseller_settlement_invoices')->insert([
            'id' => 30,
            'batch_id' => 30,
            'instruction_status' => 'ACTIVE',
            'currency_code_snapshot' => 'LKR',
            'net_payable' => 250.00,
            'outstanding_balance' => 155.00,
        ]);
        DB::table('reseller_payments')->insert([
            [
                'id' => 301,
                'invoice_id' => 30,
                'entry_type' => 'PAYMENT',
                'currency_code_snapshot' => 'LKR',
                'amount' => 40.00,
                'confirmed_at' => '2037-03-07 09:30:00',
                'reverses_payment_id' => null,
            ],
            [
                'id' => 302,
                'invoice_id' => 30,
                'entry_type' => 'PAYMENT',
                'currency_code_snapshot' => 'LKR',
                'amount' => 30.00,
                'confirmed_at' => '2037-03-09 10:00:00',
                'reverses_payment_id' => null,
            ],
            [
                'id' => 303,
                'invoice_id' => 30,
                'entry_type' => 'PAYMENT',
                'currency_code_snapshot' => 'LKR',
                'amount' => 25.00,
                'confirmed_at' => '2037-03-09 15:45:00',
                'reverses_payment_id' => null,
            ],
        ]);

        $modes = $this->service()->overviewCards()['modes'];

        // Latest shows the confirmed payments on the latest confirmation date (30 + 25 = 55 on 2037-03-09),
        // never the generated 250.00 on 2037-03-05 and never the 155.00 outstanding balance.
        $this->assertSame(55.0, $this->amount($modes['latest']['reseller'], 'LKR'));
        $this->assertSame('2037-03-09', $modes['latest']['reseller']['currencies']['LKR']['date']);
        $this->assertSame(2, $modes['latest']['reseller']['currencies']['LKR']['row_count']);
        $this->assertSame(155.0, $this->amount($modes['next']['reseller'], 'LKR'));
    }

    public function test_supplier_and_reseller_reversals_and_repayments_are_handled_without_double_counting(): void
    {
        DB::table('supplier_settlement_batches')->insert([
            ['id' => 40, 'settlement_date' => '2037-03-04', 'status' => 'LOCKED', 'closed_at' => null, 'voided_at' => null],
            ['id' => 41, 'settlement_date' => '2037-03-07', 'status' => 'LOCKED', 'closed_at' => null, 'voided_at' => null],
        ]);
        DB::table('supplier_settlement_invoices')->insert([
            [
                'id' => 40,
                'batch_id' => 40,
                'instruction_status' => 'ACTIVE',
                'payment_status' => 'PAID',
                'currency_code_snapshot' => 'LKR',
                'payable_total' => 90.00,
            ],
            [
                'id' => 41,
                'batch_id' => 41,
                'instruction_status' => 'ACTIVE',
                'payment_status' => 'UNPAID',
                'currency_code_snapshot' => 'LKR',
                'payable_total' => 140.00,
            ],
        ]);

        // Invoice 40 paid on 2037-03-05 (90.00).
        // Invoice 41 paid on 2037-03-08 (140.00), then reversed on 2037-03-09 (140.00).
        DB::table('supplier_payments')->insert([
            [
                'id' => 401,
                'invoice_id' => 40,
                'entry_type' => 'PAYMENT',
                'currency_code_snapshot' => 'LKR',
                'amount' => 90.00,
                'confirmed_at' => '2037-03-05 11:00:00',
                'reverses_payment_id' => null,
            ],
            [
                'id' => 402,
                'invoice_id' => 41,
                'entry_type' => 'PAYMENT',
                'currency_code_snapshot' => 'LKR',
                'amount' => 140.00,
                'confirmed_at' => '2037-03-08 11:00:00',
                'reverses_payment_id' => null,
            ],
            [
                'id' => 403,
                'invoice_id' => 41,
                'entry_type' => 'REVERSAL',
                'currency_code_snapshot' => 'LKR',
                'amount' => 140.00,
                'confirmed_at' => '2037-03-09 09:00:00',
                'reverses_payment_id' => 402,
            ],
        ]);

        // Reseller partial reversal on latest payment date.
        DB::table('reseller_settlement_batches')->insert([
            'id' => 40,
            'settlement_date' => '2037-03-07',
            'status' => 'LOCKED',
            'closed_at' => null,
            'voided_at' => null,
        ]);
        DB::table('reseller_settlement_invoices')->insert([
            'id' => 40,
            'batch_id' => 40,
            'instruction_status' => 'ACTIVE',
            'currency_code_snapshot' => 'LKR',
            'net_payable' => 200.00,
            'outstanding_balance' => 125.00,
        ]);
        DB::table('reseller_payments')->insert([
            [
                'id' => 411,
                'invoice_id' => 40,
                'entry_type' => 'PAYMENT',
                'currency_code_snapshot' => 'LKR',
                'amount' => 100.00,
                'confirmed_at' => '2037-03-08 14:00:00',
                'reverses_payment_id' => null,
            ],
            [
                'id' => 412,
                'invoice_id' => 40,
                'entry_type' => 'REVERSAL',
                'currency_code_snapshot' => 'LKR',
                'amount' => 25.00,
                'confirmed_at' => '2037-03-09 10:00:00',
                'reverses_payment_id' => 411,
            ],
        ]);

        $modes = $this->service()->overviewCards()['modes'];

        // Reversed payment 402 does not remain as 140.00 and does not appear as -140.00 on 2037-03-09;
        // Latest Supplier falls back to the unreversed 90.00 payment on 2037-03-05.
        $this->assertSame(90.0, $this->amount($modes['latest']['supplier'], 'LKR'));
        $this->assertSame('2037-03-05', $modes['latest']['supplier']['currencies']['LKR']['date']);
        $this->assertSame(140.0, $this->amount($modes['next']['supplier'], 'LKR'));

        // Partial reversal nets 100.00 - 25.00 = 75.00 on the payment confirmation date 2037-03-08.
        $this->assertSame(75.0, $this->amount($modes['latest']['reseller'], 'LKR'));
        $this->assertSame('2037-03-08', $modes['latest']['reseller']['currencies']['LKR']['date']);
        $this->assertSame(125.0, $this->amount($modes['next']['reseller'], 'LKR'));

        // Repaying supplier invoice 41 on 2037-03-10 counts 140.00 once (never 280.00).
        DB::table('supplier_settlement_invoices')->where('id', 41)->update(['payment_status' => 'PAID']);
        DB::table('supplier_payments')->insert([
            'id' => 404,
            'invoice_id' => 41,
            'entry_type' => 'PAYMENT',
            'currency_code_snapshot' => 'LKR',
            'amount' => 140.00,
            'confirmed_at' => '2037-03-10 16:00:00',
            'reverses_payment_id' => null,
        ]);

        $repaid = $this->service()->overviewCards()['modes'];
        $this->assertSame(140.0, $this->amount($repaid['latest']['supplier'], 'LKR'));
        $this->assertSame('2037-03-10', $repaid['latest']['supplier']['currencies']['LKR']['date']);
        $this->assertSame(1, $repaid['latest']['supplier']['currencies']['LKR']['row_count']);
    }

    public function test_supplier_and_reseller_payment_cards_keep_lkr_and_myr_separate(): void
    {
        DB::table('supplier_settlement_batches')->insert([
            ['id' => 60, 'settlement_date' => '2037-03-05', 'status' => 'LOCKED', 'closed_at' => null, 'voided_at' => null],
            ['id' => 61, 'settlement_date' => '2037-03-06', 'status' => 'LOCKED', 'closed_at' => null, 'voided_at' => null],
        ]);
        DB::table('supplier_settlement_invoices')->insert([
            ['id' => 60, 'batch_id' => 60, 'instruction_status' => 'ACTIVE', 'payment_status' => 'PAID', 'currency_code_snapshot' => 'LKR', 'payable_total' => 500.00],
            ['id' => 61, 'batch_id' => 61, 'instruction_status' => 'ACTIVE', 'payment_status' => 'PAID', 'currency_code_snapshot' => 'MYR', 'payable_total' => 42.50],
            ['id' => 62, 'batch_id' => 61, 'instruction_status' => 'ACTIVE', 'payment_status' => 'UNPAID', 'currency_code_snapshot' => 'MYR', 'payable_total' => 18.00],
        ]);
        DB::table('supplier_payments')->insert([
            ['id' => 601, 'invoice_id' => 60, 'entry_type' => 'PAYMENT', 'currency_code_snapshot' => 'LKR', 'amount' => 500.00, 'confirmed_at' => '2037-03-07 10:00:00', 'reverses_payment_id' => null],
            ['id' => 602, 'invoice_id' => 61, 'entry_type' => 'PAYMENT', 'currency_code_snapshot' => 'MYR', 'amount' => 42.50, 'confirmed_at' => '2037-03-09 14:00:00', 'reverses_payment_id' => null],
        ]);

        DB::table('reseller_settlement_batches')->insert([
            ['id' => 60, 'settlement_date' => '2037-03-05', 'status' => 'LOCKED', 'closed_at' => null, 'voided_at' => null],
            ['id' => 61, 'settlement_date' => '2037-03-06', 'status' => 'LOCKED', 'closed_at' => null, 'voided_at' => null],
        ]);
        DB::table('reseller_settlement_invoices')->insert([
            ['id' => 60, 'batch_id' => 60, 'instruction_status' => 'ACTIVE', 'currency_code_snapshot' => 'LKR', 'net_payable' => 310.00, 'outstanding_balance' => 110.00],
            ['id' => 61, 'batch_id' => 61, 'instruction_status' => 'ACTIVE', 'currency_code_snapshot' => 'MYR', 'net_payable' => 27.75, 'outstanding_balance' => 0.00],
        ]);
        DB::table('reseller_payments')->insert([
            ['id' => 611, 'invoice_id' => 60, 'entry_type' => 'PAYMENT', 'currency_code_snapshot' => 'LKR', 'amount' => 200.00, 'confirmed_at' => '2037-03-08 11:00:00', 'reverses_payment_id' => null],
            ['id' => 612, 'invoice_id' => 61, 'entry_type' => 'PAYMENT', 'currency_code_snapshot' => 'MYR', 'amount' => 27.75, 'confirmed_at' => '2037-03-10 08:00:00', 'reverses_payment_id' => null],
        ]);

        $modes = $this->service()->overviewCards()['modes'];

        $this->assertSame(500.0, $this->amount($modes['latest']['supplier'], 'LKR'));
        $this->assertSame('2037-03-07', $modes['latest']['supplier']['currencies']['LKR']['date']);
        $this->assertSame(42.5, $this->amount($modes['latest']['supplier'], 'MYR'));
        $this->assertSame('2037-03-09', $modes['latest']['supplier']['currencies']['MYR']['date']);
        $this->assertNull($this->amount($modes['next']['supplier'], 'LKR'));
        $this->assertSame(18.0, $this->amount($modes['next']['supplier'], 'MYR'));

        $this->assertSame(200.0, $this->amount($modes['latest']['reseller'], 'LKR'));
        $this->assertSame('2037-03-08', $modes['latest']['reseller']['currencies']['LKR']['date']);
        $this->assertSame(27.75, $this->amount($modes['latest']['reseller'], 'MYR'));
        $this->assertSame('2037-03-10', $modes['latest']['reseller']['currencies']['MYR']['date']);
        $this->assertSame(110.0, $this->amount($modes['next']['reseller'], 'LKR'));
        $this->assertNull($this->amount($modes['next']['reseller'], 'MYR'));
    }

    public function test_stored_zero_is_not_confused_with_missing(): void
    {
        DB::table('courier_remittance_applications')->insert([
            'order_id' => 1, 'business_date' => '2037-03-09', 'currency_code' => 'LKR',
            'gross_remittance_amount' => 0, 'net_remittance_amount' => 0, 'courier_charge_amount' => null,
        ]);
        $cards = $this->service()->overviewCards()['modes']['latest'];

        $this->assertSame(0.0, $this->amount($cards['income'], 'LKR'));
        $this->assertNull($this->amount($cards['courier'], 'LKR'));
        $this->assertSame(1, $cards['courier']['currencies']['LKR']['omitted_count']);
    }

    public function test_profit_is_calculated_from_persisted_settlement_and_earning_totals(): void
    {
        $this->seedLedger();
        $profit = $this->service()->overviewCards()['profit'];

        $this->assertTrue($profit['available']);
        $this->assertSame(140.0, $this->profitAmount($profit, 'LKR', 'latest'));
        // Next: income 1428 − courier 129 − supplier 70 − reseller 80 = 1149
        $this->assertSame(1149.0, $this->profitAmount($profit, 'LKR', 'next'));
    }

    public function test_profit_uses_gross_income_and_deducts_courier_once_for_cod_orders(): void
    {
        $this->seedLedger();

        DB::table('courier_remittance_applications')->insert([
            'order_id' => 99,
            'business_date' => '2037-03-10',
            'currency_code' => 'LKR',
            'gross_remittance_amount' => 1150,
            'net_remittance_amount' => 1000,
            'courier_charge_amount' => 150,
        ]);
        DB::table('reseller_earning_obligations')->insert([
            'id' => 99,
            'order_id' => 99,
            'business_date' => '2037-03-10',
            'currency_code_snapshot' => 'LKR',
            'cod_amount_snapshot' => 1500,
            'service_charge_snapshot' => 50,
        ]);
        DB::table('supplier_settlement_invoices')->insert([
            'id' => 99,
            'batch_id' => 2,
            'instruction_status' => 'GENERATED',
            'payment_status' => 'UNPAID',
            'currency_code_snapshot' => 'LKR',
            'payable_total' => 400,
        ]);
        DB::table('reseller_settlement_invoices')->insert([
            'id' => 99,
            'batch_id' => 1,
            'instruction_status' => 'GENERATED',
            'currency_code_snapshot' => 'LKR',
            'net_payable' => 300,
            'outstanding_balance' => 300,
        ]);

        $profit = $this->service()->overviewCards()['profit'];

        // gross(275 seed + 1150) − courier(25 + 150) − supplier(430) − reseller(380) = 440
        $this->assertSame(440.0, $this->profitAmount($profit, 'LKR', 'latest'));
        $this->assertNotSame(1000.0, $this->profitAmount($profit, 'LKR', 'latest'));
        $this->assertNotSame(590.0, $this->profitAmount($profit, 'LKR', 'latest'));
    }

    public function test_live_income_uses_approved_bank_transfer_not_gross_plus_transfer_or_net(): void
    {
        DB::table('order_payment_submissions')->insert([
            'order_id' => 77,
            'method' => 'BANK_TRANSFER',
            'review_status' => 'APPROVED',
            'amount' => 1500,
        ]);
        DB::table('courier_remittance_applications')->insert([
            'order_id' => 77,
            'business_date' => '2037-03-10',
            'currency_code' => 'LKR',
            'gross_remittance_amount' => 0,
            'net_remittance_amount' => -50,
            'courier_charge_amount' => 50,
        ]);
        DB::table('reseller_earning_obligations')->insert([
            'id' => 77,
            'order_id' => 77,
            'business_date' => '2037-03-10',
            'currency_code_snapshot' => 'LKR',
            'cod_amount_snapshot' => 700,
            'service_charge_snapshot' => 5,
        ]);

        $cards = $this->service()->overviewCards()['modes'];

        $this->assertSame(1500.0, $this->amount($cards['latest']['income'], 'LKR'));
        $this->assertSame(1500.0, $this->amount($cards['next']['income'], 'LKR'));
        $this->assertSame(50.0, $this->amount($cards['latest']['courier'], 'LKR'));
        $this->assertNotSame(0.0, $this->amount($cards['latest']['income'], 'LKR'));
        $this->assertNotSame(-50.0, $this->amount($cards['latest']['income'], 'LKR'));
        $this->assertNotSame(1550.0, $this->amount($cards['latest']['income'], 'LKR'));
    }

    public function test_live_income_does_not_invent_or_duplicate_outlier_bank_transfer_with_remittance_gross(): void
    {
        // Mirrors the local LKR 100000 approved-BT pattern: use the stored approved
        // amount once, never gross+transfer, and never invent a different figure.
        DB::table('order_payment_submissions')->insert([
            'order_id' => 13461,
            'method' => 'BANK_TRANSFER',
            'review_status' => 'APPROVED',
            'amount' => 100000,
        ]);
        DB::table('courier_remittance_applications')->insert([
            'order_id' => 13461,
            'business_date' => '2037-03-10',
            'currency_code' => 'LKR',
            'gross_remittance_amount' => 0,
            'net_remittance_amount' => -700,
            'courier_charge_amount' => 700,
        ]);
        DB::table('reseller_earning_obligations')->insert([
            'id' => 13461,
            'order_id' => 13461,
            'business_date' => '2037-03-10',
            'currency_code_snapshot' => 'LKR',
            'cod_amount_snapshot' => 700,
            'service_charge_snapshot' => 10,
        ]);

        $income = $this->amount($this->service()->overviewCards()['modes']['next']['income'], 'LKR');

        $this->assertSame(100000.0, $income);
        $this->assertNotSame(100700.0, $income);
        $this->assertNotSame(-700.0, $income);
        $this->assertNotSame(0.0, $income);
    }

    public function test_live_profit_deducts_courier_once_when_income_is_gross(): void
    {
        DB::table('courier_remittance_applications')->insert([
            'order_id' => 88,
            'business_date' => '2037-03-10',
            'currency_code' => 'LKR',
            'gross_remittance_amount' => 1000,
            'net_remittance_amount' => 900,
            'courier_charge_amount' => 100,
        ]);
        DB::table('reseller_earning_obligations')->insert([
            'id' => 88,
            'order_id' => 88,
            'business_date' => '2037-03-10',
            'currency_code_snapshot' => 'LKR',
            'cod_amount_snapshot' => 1000,
            'service_charge_snapshot' => 10,
        ]);
        DB::table('supplier_settlement_batches')->insert([
            'id' => 5, 'settlement_date' => '2037-03-08', 'status' => 'OPEN', 'closed_at' => null, 'voided_at' => null,
        ]);
        DB::table('reseller_settlement_batches')->insert([
            'id' => 5, 'settlement_date' => '2037-03-08', 'status' => 'OPEN', 'closed_at' => null, 'voided_at' => null,
        ]);
        DB::table('supplier_settlement_invoices')->insert([
            'batch_id' => 5, 'instruction_status' => 'GENERATED', 'payment_status' => 'UNPAID',
            'currency_code_snapshot' => 'LKR', 'payable_total' => 200,
        ]);
        DB::table('reseller_settlement_invoices')->insert([
            'batch_id' => 5, 'instruction_status' => 'GENERATED', 'currency_code_snapshot' => 'LKR',
            'net_payable' => 300, 'outstanding_balance' => 300,
        ]);

        $profit = $this->profitAmount($this->service()->overviewCards()['profit'], 'LKR', 'next');

        // 1000 − 100 − 200 − 300 = 400 (not net 900 − settlements = 400 coincidence check via courier)
        $this->assertSame(400.0, $profit);
        $this->assertNotSame(500.0, $profit);
        $this->assertNotSame(900.0, $profit);
    }

    public function test_profit_excludes_settled_supplier_and_reseller_obligations_from_pending_totals(): void
    {
        $this->seedLedger();

        $before = $this->service()->overviewCards()['profit'];
        $this->assertSame(1149.0, $this->profitAmount($before, 'LKR', 'next'));

        DB::table('supplier_settlement_invoices')->where('id', 2)->update(['payment_status' => 'PAID']);
        DB::table('reseller_settlement_invoices')->where('id', 1)->update(['outstanding_balance' => 0]);

        $after = $this->service()->overviewCards()['profit'];

        // Same income/courier; supplier+reseller pending reduced by 80 → 1229
        $this->assertSame(1229.0, $this->profitAmount($after, 'LKR', 'next'));
    }

    public function test_profit_keeps_lkr_and_myr_totals_separate(): void
    {
        $this->seedLedger();

        DB::table('courier_remittance_applications')->insert([
            'order_id' => 98,
            'business_date' => '2037-03-10',
            'currency_code' => 'MYR',
            'gross_remittance_amount' => 400,
            'net_remittance_amount' => 300,
            'courier_charge_amount' => 100,
        ]);
        DB::table('reseller_earning_obligations')->insert([
            'id' => 98,
            'order_id' => 98,
            'business_date' => '2037-03-10',
            'currency_code_snapshot' => 'MYR',
            'cod_amount_snapshot' => 300,
            'service_charge_snapshot' => 25,
        ]);
        DB::table('supplier_settlement_invoices')->insert([
            'id' => 98,
            'batch_id' => 2,
            'instruction_status' => 'GENERATED',
            'payment_status' => 'UNPAID',
            'currency_code_snapshot' => 'MYR',
            'payable_total' => 50,
        ]);
        DB::table('reseller_settlement_invoices')->insert([
            'id' => 98,
            'batch_id' => 1,
            'instruction_status' => 'GENERATED',
            'currency_code_snapshot' => 'MYR',
            'net_payable' => 150,
            'outstanding_balance' => 150,
        ]);

        $profit = $this->service()->overviewCards()['profit'];

        $this->assertSame(140.0, $this->profitAmount($profit, 'LKR', 'latest'));
        $this->assertSame(100.0, $this->profitAmount($profit, 'MYR', 'latest'));
    }

    public function test_voided_settlement_rows_are_excluded_from_profit_totals(): void
    {
        $this->seedLedger();

        DB::table('supplier_settlement_invoices')->insert([
            'id' => 100,
            'batch_id' => 2,
            'instruction_status' => 'VOIDED',
            'payment_status' => 'UNPAID',
            'currency_code_snapshot' => 'LKR',
            'payable_total' => 999,
        ]);
        DB::table('reseller_settlement_invoices')->insert([
            'id' => 100,
            'batch_id' => 1,
            'instruction_status' => 'VOIDED',
            'currency_code_snapshot' => 'LKR',
            'net_payable' => 999,
            'outstanding_balance' => 999,
        ]);

        $profit = $this->service()->overviewCards()['profit'];

        $this->assertSame(140.0, $this->profitAmount($profit, 'LKR', 'latest'));
        $this->assertSame(1149.0, $this->profitAmount($profit, 'LKR', 'next'));
    }

    public function test_missing_tables_make_a_metric_unavailable_not_zero(): void
    {
        Schema::drop('reseller_debt_obligations');
        $reader = app(FinancialOverviewMetricReader::class);

        $this->assertFalse($reader->isAvailable(FinancialOverviewMetricReader::FINE, 'latest'));
        $this->assertFalse($this->service()->overviewCards()['modes']['latest']['fine_return']['available']);
    }

    public function test_daily_figures_use_each_sources_own_date_and_currency(): void
    {
        $this->seedLedger();
        $reader = app(FinancialOverviewMetricReader::class);
        $period = new FinancialOverviewPeriod(null, null);

        $income = $reader->dailyFigures('income', 'latest', $period, ['2037-03-09', '2037-03-10']);
        $this->assertSame('110.00', $income['2037-03-09']['LKR']['amount']);
        $this->assertSame('275.00', $income['2037-03-10']['LKR']['amount']);
        $this->assertSame('8.00', $income['2037-03-10']['MYR']['amount']);
        $this->assertArrayNotHasKey('MYR', $income['2037-03-09']);

        $supplier = $reader->dailyFigures('supplier', 'latest', $period, ['2037-03-05', '2037-03-08']);
        $this->assertSame('100.00', $supplier['2037-03-05']['LKR']['amount']);
        $this->assertSame('30.00', $supplier['2037-03-08']['LKR']['amount']);
    }

    public function test_daily_report_is_paginated_on_the_server(): void
    {
        foreach (range(1, 16) as $day) {
            DB::table('courier_remittance_applications')->insert([
                'order_id' => 100 + $day, 'business_date' => sprintf('2036-01-%02d', $day), 'currency_code' => 'LKR',
                'gross_remittance_amount' => $day, 'net_remittance_amount' => max(0, $day - 1), 'courier_charge_amount' => 1,
            ]);
        }

        $first = $this->service()->dailyReport(new FinancialOverviewPeriod('2036-01-01', '2036-01-31'), 1);
        $second = $this->service()->dailyReport(new FinancialOverviewPeriod('2036-01-01', '2036-01-31'), 2);

        $this->assertCount(15, $first['rows']);
        $this->assertCount(1, $second['rows']);
        $this->assertSame('2036-01-16', $first['rows'][0]['date']);
        $this->assertSame('2036-01-01', $second['rows'][0]['date']);
        $this->assertSame('1.00', $second['rows'][0]['metrics']['income']['latest']['currencies']['LKR']['amount']);
        $this->assertSame('1.00', $second['rows'][0]['metrics']['courier']['latest']['currencies']['LKR']['amount']);
    }

    public function test_bonus_preview_uses_existing_service_and_ten_order_threshold(): void
    {
        config(['feeder.introducer_bonus.monthly_own_order_target' => 10]);

        $this->assertSame(10, app(IntroducerBonusMonthlySettlementService::class)->ownOrderTarget());

        $settlement = Mockery::mock(IntroducerBonusMonthlySettlementService::class);
        $settlement->shouldReceive('ownOrderTarget')->andReturn(10);
        $settlement->shouldReceive('preview')->andReturn([
            'eligible_introducers' => [
                ['introducer_user_id' => 5, 'team_order_count' => 2, 'amount' => '12.50', 'lines' => [['order_id' => 1], ['order_id' => 2]]],
            ],
        ], ['eligible_introducers' => []]);

        $bonus = (new FinancialOverviewBonusService($settlement, app(\Feeder\Core\Support\MarketBusinessDateResolver::class)))->summarize();

        $this->assertSame(10, $bonus['own_order_target']);
        $lkr = $bonus['currencies']['LKR'];
        $this->assertTrue($lkr['available']);
        $this->assertSame(1, $lkr['introducer_count']);
        $this->assertSame(2, $lkr['order_count']);
        $this->assertSame(12.5, (float) $lkr['amount']);
        $this->assertArrayHasKey('MYR', $bonus['currencies']);
    }

    public function test_company_bonus_does_not_depend_on_the_display_mode(): void
    {
        $service = $this->service();
        $cards = $service->overviewCards();

        $this->assertArrayNotHasKey('bonus', $cards['modes']['latest']);
        $this->assertArrayNotHasKey('bonus', $cards['modes']['next']);
        $this->assertArrayNotHasKey('bonus', $cards);

        $source = file_get_contents(base_path('app/Services/Finance/FinancialOverviewBonusService.php'));
        $this->assertStringNotContainsString('1000', $source);
        $this->assertStringNotContainsString('MODE_', $source);
    }

    public function test_views_compile_and_render_card_and_daily_figures(): void
    {
        $this->seedLedger();
        $source = file_get_contents(resource_path('views/pages/finance/overview.blade.php'));
        token_get_all(\Illuminate\Support\Facades\Blade::compileString($source), TOKEN_PARSE);

        $cards = $this->service()->overviewCards()['modes'];
        $fine = view('pages.finance.partials.fine-return-figures', ['blocked' => false, 'currencies' => $cards['latest']['fine_return']['currencies']])->render();
        $this->assertStringContainsString('Fine charges', $fine);
        $this->assertStringContainsString('Return charges', $fine);
        $this->assertStringContainsString('115.00', $fine);

        $income = view('pages.finance.partials.today-figures', ['kind' => 'amount', 'blocked' => false, 'currencies' => $cards['latest']['income']['currencies']])->render();
        $this->assertStringContainsString('275.00', $income);
        $this->assertStringContainsString('10 Mar 2037', $income);

        $row = $this->service()->dailyReport(new FinancialOverviewPeriod('2037-03-01', '2037-03-31'), 1)['rows'][0];
        $cell = view('pages.finance.partials.metric-cell', ['row' => $row, 'metric' => 'income'])->render();
        $this->assertStringContainsString('data-field="income"', $cell);
        // Newest seeded day (2037-03-11) has the unclaimed order-4 remittance.
        $this->assertStringContainsString('1,098.00', $cell);
    }

    public function test_company_profit_card_is_labeled_profit_and_not_remaining_amount(): void
    {
        $this->seedLedger();
        $overview = $this->service()->overviewCards();
        $this->assertTrue($overview['profit']['available']);
        $this->assertSame(1149.0, $this->profitAmount($overview['profit'], 'LKR', 'next'));

        $source = file_get_contents(resource_path('views/pages/finance/overview.blade.php'));
        $this->assertStringContainsString('Company Profit', $source);
        $this->assertStringContainsString('income − courier − settlements', $source);
        $this->assertStringContainsString('This is not Company Remaining Amount', $source);
        $this->assertStringContainsString("\$cards['profit']", $source);
        $this->assertStringContainsString("\$profitCard['modes']['latest']['currencies']", $source);
    }

    public function test_file_remittance_business_date_differs_from_earning_confirmation_business_date_on_latest_cards(): void
    {
        DB::table('courier_remittance_applications')->insert([
            'order_id' => 501,
            'business_date' => '2037-03-01',
            'currency_code' => 'LKR',
            'gross_remittance_amount' => 88,
            'net_remittance_amount' => 80,
            'courier_charge_amount' => 8,
        ]);
        DB::table('reseller_earning_obligations')->insert([
            'id' => 501,
            'order_id' => 501,
            'business_date' => '2037-03-10',
            'currency_code_snapshot' => 'LKR',
            'cod_amount_snapshot' => 80,
            'service_charge_snapshot' => 6,
        ]);

        $cards = $this->service()->overviewCards()['modes']['latest'];

        $this->assertSame(88.0, $this->amount($cards['income'], 'LKR'));
        $this->assertSame('2037-03-01', $cards['income']['currencies']['LKR']['date']);
        $this->assertSame(8.0, $this->amount($cards['courier'], 'LKR'));
        $this->assertSame('2037-03-01', $cards['courier']['currencies']['LKR']['date']);
        $this->assertSame(6.0, $this->amount($cards['service_charge'], 'LKR'));
        $this->assertSame('2037-03-10', $cards['service_charge']['currencies']['LKR']['date']);
    }

    public function test_income_and_courier_cards_use_confirmed_remittance_applications_for_latest_and_next(): void
    {
        $this->seedLedger();

        $latest = $this->service()->overviewCards()['modes']['latest'];
        $next = $this->service()->overviewCards()['modes']['next'];

        $this->assertSame(275.0, $this->amount($latest['income'], 'LKR'));
        $this->assertSame(25.0, $this->amount($latest['courier'], 'LKR'));
        $this->assertSame(1428.0, $this->amount($next['income'], 'LKR'));
        $this->assertSame(129.0, $this->amount($next['courier'], 'LKR'));
        $this->assertSame(70.0, $this->amount($next['supplier'], 'LKR'));
        $this->assertSame(80.0, $this->amount($next['reseller'], 'LKR'));

        DB::table('supplier_settlement_invoices')->where('payment_status', 'UNPAID')->update(['payment_status' => 'PAID']);
        DB::table('reseller_settlement_invoices')->where('outstanding_balance', '>', 0)->update(['outstanding_balance' => 0]);

        $paid = $this->service()->overviewCards()['modes']['next'];
        $this->assertSame('0.00', (string) ($paid['supplier']['currencies']['LKR']['amount'] ?? '0.00'));
        $this->assertSame('0.00', (string) ($paid['reseller']['currencies']['LKR']['amount'] ?? '0.00'));
    }

    private function service(): AdminFinancialOverviewService
    {
        return app(AdminFinancialOverviewService::class);
    }

    private function completedSettlementCutoff(): ?string
    {
        // Fresh reader: cutoff is memoized per MetricReader instance for one overview pass.
        $reader = app(FinancialOverviewMetricReader::class);
        $method = new \ReflectionMethod($reader, 'latestCompletedSettlementDate');
        $method->setAccessible(true);

        return $method->invoke($reader);
    }

    private function amount(array $card, string $code): ?float
    {
        $amount = $card['currencies'][$code]['amount'] ?? null;

        return $amount === null ? null : (float) $amount;
    }

    private function profitAmount(array $profit, string $code, string $mode): ?float
    {
        $amount = $profit['modes'][$mode]['currencies'][$code]['amount'] ?? null;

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

    private function seedLedger(): void
    {
        $remit = function (int $order, string $date, string $cur, float|int $net, float|int $courier): void {
            DB::table('courier_remittance_applications')->insert([
                'order_id' => $order,
                'business_date' => $date,
                'currency_code' => $cur,
                'gross_remittance_amount' => (float) $net + (float) $courier,
                'net_remittance_amount' => $net,
                'courier_charge_amount' => $courier,
            ]);
        };
        $remit(1, '2037-03-09', 'LKR', 100, 10);
        $remit(2, '2037-03-10', 'LKR', 200, 20);
        $remit(3, '2037-03-10', 'LKR', 50, 5);
        $remit(4, '2037-03-11', 'LKR', 999, 99);
        $remit(5, '2037-03-10', 'MYR', 7, 1);

        DB::table('reseller_earning_obligations')->insert([
            ['id' => 1, 'order_id' => 2, 'business_date' => '2037-03-10', 'currency_code_snapshot' => 'LKR', 'cod_amount_snapshot' => 200, 'service_charge_snapshot' => 3],
            ['id' => 2, 'order_id' => 3, 'business_date' => '2037-03-10', 'currency_code_snapshot' => 'LKR', 'cod_amount_snapshot' => 50, 'service_charge_snapshot' => 2],
        ]);
        DB::table('reseller_settlement_invoice_lines')->insert(['earning_obligation_id' => 2]);

        $debt = fn (int $order, ?string $condition, $original, $outstanding) => DB::table('reseller_debt_obligations')->insert([            'obligation_type' => 'RETURN_FINE', 'order_id' => $order, 'fine_condition' => $condition,
            'effective_date' => '2037-03-10', 'currency_code_snapshot' => 'LKR',
            'original_amount' => $original, 'outstanding_amount' => $outstanding,
        ]);
        $debt(2, 'BASE', 15, 15);
        $debt(3, 'AFTER_HOURS', 100, 0);
        $debt(6, null, 50, 50);

        DB::table('supplier_settlement_batches')->insert([
            ['id' => 1, 'settlement_date' => '2037-03-05', 'status' => 'CLOSED', 'closed_at' => '2037-03-05 12:00:00', 'voided_at' => null],
            ['id' => 2, 'settlement_date' => '2037-03-08', 'status' => 'CLOSED', 'closed_at' => '2037-03-08 12:00:00', 'voided_at' => null],
        ]);
        $supplier = fn (int $batch, string $instruction, string $payment, $total, string $cur = 'LKR') => DB::table('supplier_settlement_invoices')->insert([
            'batch_id' => $batch, 'instruction_status' => $instruction, 'payment_status' => $payment,
            'currency_code_snapshot' => $cur, 'payable_total' => $total,
        ]);
        $supplier(1, 'GENERATED', 'UNPAID', 40);
        $supplier(1, 'GENERATED', 'PAID', 60);
        $supplier(1, 'VOIDED', 'UNPAID', 1000);
        $supplier(2, 'GENERATED', 'UNPAID', 30);
        DB::table('supplier_payments')->insert([
            'id' => 1,
            'invoice_id' => 2,
            'entry_type' => 'PAYMENT',
            'currency_code_snapshot' => 'LKR',
            'amount' => 60,
            'confirmed_at' => '2037-03-06 12:00:00',
            'reverses_payment_id' => null,
        ]);

        DB::table('reseller_settlement_batches')->insert(['id' => 1, 'settlement_date' => '2037-03-08', 'status' => 'CLOSED', 'closed_at' => '2037-03-08 12:00:00', 'voided_at' => null]);
        $reseller = fn (string $instruction, $net, $outstanding) => DB::table('reseller_settlement_invoices')->insert([
            'batch_id' => 1, 'instruction_status' => $instruction, 'currency_code_snapshot' => 'LKR',
            'net_payable' => $net, 'outstanding_balance' => $outstanding,
        ]);
        $reseller('GENERATED', 80, 80);
        $reseller('GENERATED', 20, 0);
        $reseller('VOIDED', 500, 500);
        DB::table('reseller_payments')->insert([
            'id' => 1,
            'invoice_id' => 2,
            'entry_type' => 'PAYMENT',
            'currency_code_snapshot' => 'LKR',
            'amount' => 20,
            'confirmed_at' => '2037-03-09 12:00:00',
            'reverses_payment_id' => null,
        ]);
    }

    private function setNextPaymentZeroOverride(bool $enabled, string $env): void
    {
        $value = $enabled ? 'true' : 'false';
        putenv('FEEDER_FINANCE_NEXT_PAYMENT_ZERO_METRICS='.$value);
        $_ENV['FEEDER_FINANCE_NEXT_PAYMENT_ZERO_METRICS'] = $value;
        $_SERVER['FEEDER_FINANCE_NEXT_PAYMENT_ZERO_METRICS'] = $value;
        config(['app.env' => $env]);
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
        Schema::create('introducer_bonus_monthly_batches', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('market_id');
            $t->string('status');
            $t->unsignedSmallInteger('period_year');
            $t->unsignedTinyInteger('period_month');
        });
        Schema::create('order_payment_submissions', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('order_id');
            $t->string('method');
            $t->string('review_status');
            $t->decimal('amount', 14, 2)->nullable();
        });
        Schema::create('courier_remittance_applications', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('order_id')->unique();
            $t->date('business_date');
            $t->string('currency_code');
            $t->decimal('gross_remittance_amount', 14, 2)->nullable();
            $t->decimal('net_remittance_amount', 14, 2)->nullable();
            $t->decimal('courier_charge_amount', 14, 2)->nullable();
        });
        Schema::create('reseller_earning_obligations', function (Blueprint $t): void {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('order_id')->unique();
            $t->date('business_date');
            $t->string('currency_code_snapshot');
            $t->decimal('cod_amount_snapshot', 14, 2)->nullable();
            $t->decimal('service_charge_snapshot', 14, 2)->nullable();
        });
        Schema::create('reseller_settlement_invoice_lines', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('invoice_id')->nullable();
            $t->unsignedBigInteger('earning_obligation_id')->unique()->nullable();
            $t->unsignedBigInteger('order_id')->nullable();
        });
        Schema::create('reseller_debt_obligations', function (Blueprint $t): void {
            $t->id();
            $t->string('obligation_type');
            $t->unsignedBigInteger('order_id');
            $t->string('fine_condition')->nullable();
            $t->date('effective_date');
            $t->string('currency_code_snapshot');
            $t->decimal('original_amount', 14, 2)->nullable();
            $t->decimal('outstanding_amount', 14, 2)->nullable();
            $t->unique(['obligation_type', 'order_id']);
        });
        foreach (['supplier', 'reseller'] as $kind) {
            Schema::create($kind.'_settlement_batches', function (Blueprint $t): void {
                $t->unsignedBigInteger('id')->primary();
                $t->date('settlement_date');
                $t->string('status')->nullable();
                $t->timestamp('closed_at')->nullable();
                $t->timestamp('voided_at')->nullable();
            });
        }
        Schema::create('supplier_settlement_invoices', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('batch_id');
            $t->string('instruction_status');
            $t->string('payment_status');
            $t->string('currency_code_snapshot');
            $t->decimal('payable_total', 14, 2)->nullable();
        });
        Schema::create('reseller_settlement_invoices', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('batch_id');
            $t->string('instruction_status');
            $t->string('currency_code_snapshot');
            $t->decimal('net_payable', 14, 2)->nullable();
            $t->decimal('outstanding_balance', 14, 2)->nullable();
        });
        Schema::create('supplier_payments', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('invoice_id')->nullable();
            $t->string('entry_type', 20);
            $t->string('currency_code_snapshot', 3)->nullable();
            $t->decimal('amount', 15, 2)->nullable();
            $t->timestamp('confirmed_at')->nullable();
            $t->unsignedBigInteger('reverses_payment_id')->nullable();
        });
        Schema::create('reseller_payments', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('invoice_id')->nullable();
            $t->string('entry_type', 20);
            $t->string('currency_code_snapshot', 3)->nullable();
            $t->decimal('amount', 15, 2)->nullable();
            $t->timestamp('confirmed_at')->nullable();
            $t->unsignedBigInteger('reverses_payment_id')->nullable();
        });
    }
}
