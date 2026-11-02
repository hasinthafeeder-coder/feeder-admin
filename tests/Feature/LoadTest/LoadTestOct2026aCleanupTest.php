<?php

namespace Tests\Feature\LoadTest;

use App\Services\LoadTest\LoadTestEnvironmentGuard;
use App\Services\LoadTest\LoadTestOct2026aDataCleaner;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Isolated guards for the LOADTEST:oct2026a cleanup command.
 *
 * Uses a disposable MySQL schema so the shared dropshipping database is untouched.
 */
class LoadTestOct2026aCleanupTest extends TestCase
{
    private const SCRATCH_DATABASE = 'feeder_loadtest_oct2026a_cleanup_test';

    protected function setUp(): void
    {
        parent::setUp();

        $server = new \PDO('mysql:host=127.0.0.1;port=3306', 'root', 'admin');
        $server->exec('DROP DATABASE IF EXISTS '.self::SCRATCH_DATABASE);
        $server->exec('CREATE DATABASE '.self::SCRATCH_DATABASE);

        config([
            'app.env' => 'testing',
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

        $this->assertSame(self::SCRATCH_DATABASE, DB::connection()->getDatabaseName());
        $this->createSchema();
    }

    protected function tearDown(): void
    {
        DB::purge('mysql');
        (new \PDO('mysql:host=127.0.0.1;port=3306', 'root', 'admin'))
            ->exec('DROP DATABASE IF EXISTS '.self::SCRATCH_DATABASE);
        parent::tearDown();
    }

    public function test_dry_run_reports_counts_without_deleting(): void
    {
        $this->seedScopedGraph();

        $beforeOrders = DB::table('orders')->count();
        $exit = Artisan::call('loadtest:cleanup-oct2026a');
        $output = Artisan::output();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Dry run', $output);
        $this->assertStringContainsString('orders: 2', $output);
        $this->assertStringContainsString('supplier_settlement_batches: 1', $output);
        $this->assertStringContainsString('Protected supplier batch id 1', $output);
        $this->assertSame($beforeOrders, DB::table('orders')->count());
        $this->assertSame(1, DB::table('supplier_settlement_batches')->where('id', 1)->count());
        $this->assertSame(1, DB::table('supplier_payments')->where('id', 1)->count());
        $this->assertSame(1, DB::table('orders')->where('legacy_order_number', 'SETTLETEST:run-1')->count());
        $this->assertSame(1, DB::table('orders')->where('legacy_order_number', 'ORD-2026-1')->count());
    }

    public function test_execute_is_refused_outside_local_dropshipping_and_deletes_nothing(): void
    {
        $this->seedScopedGraph();

        $exit = Artisan::call('loadtest:cleanup-oct2026a', [
            '--execute' => true,
            '--confirm-test-data' => true,
            '--database' => 'dropshipping',
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('APP_ENV', Artisan::output());
        $this->assertSame(2, DB::table('orders')->where('legacy_order_number', 'like', 'LOADTEST:oct2026a:%')->count());
        $this->assertSame(1, DB::table('supplier_settlement_batches')->where('id', 1)->count());
        $this->assertSame(1, DB::table('supplier_payments')->where('id', 1)->count());
    }

    public function test_execute_without_confirmation_flags_deletes_nothing(): void
    {
        $this->seedScopedGraph();

        $exit = Artisan::call('loadtest:cleanup-oct2026a', [
            '--execute' => true,
            '--database' => 'dropshipping',
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--confirm-test-data', Artisan::output());
        $this->assertSame(2, DB::table('orders')->where('legacy_order_number', 'like', 'LOADTEST:oct2026a:%')->count());
    }

    public function test_protected_batch_and_payment_are_never_in_deletable_sets(): void
    {
        $this->seedScopedGraph();

        $plan = app(LoadTestOct2026aDataCleaner::class)->inspect();

        $this->assertFalse($plan['blocked']);
        $this->assertNotContains(1, $plan['supplier']['batch_ids']);
        $this->assertNotContains(1, $plan['supplier']['invoice_ids']);
        $this->assertNotContains(1, $plan['supplier']['payment_ids']);
        $this->assertContains(86, $plan['supplier']['batch_ids']);
        $this->assertContains(46, $plan['supplier']['payment_ids']);
        $this->assertSame(1, DB::table('supplier_settlement_batches')->where('id', 1)->count());
        $this->assertSame(1, DB::table('supplier_payments')->where('id', 1)->count());
    }

    public function test_ambiguous_mixed_invoice_blocks_cleanup(): void
    {
        $this->seedScopedGraph();

        DB::table('supplier_settlement_invoice_lines')->insert([
            'id' => 3,
            'invoice_id' => 86,
            'order_id' => 200,
        ]);

        $plan = app(LoadTestOct2026aDataCleaner::class)->inspect();

        $this->assertTrue($plan['blocked']);
        $this->assertSame([], $plan['order_ids']);
        $this->assertNotEmpty($plan['protections']);
        $this->assertSame(2, DB::table('orders')->where('legacy_order_number', 'like', 'LOADTEST:oct2026a:%')->count());
        $this->assertSame(1, DB::table('orders')->where('id', 200)->count());
    }

    public function test_cleanup_scopes_only_loadtest_oct2026a_and_preserves_others(): void
    {
        $this->seedScopedGraph();

        $plan = app(LoadTestOct2026aDataCleaner::class)->inspect();

        $this->assertFalse($plan['blocked']);
        $this->assertSame([100, 101], $plan['order_ids']);
        $this->assertSame(2, $plan['counts']['orders']);
        $this->assertSame(1, $plan['counts']['supplier_settlement_batches']);
        $this->assertSame(1, $plan['counts']['users']);
        $this->assertStringContainsString('SETTLETEST', implode(' ', array_column($plan['exclusions'], 'reason')));
        $this->assertStringContainsString('ORD-2026', implode(' ', array_column($plan['exclusions'], 'reason')));
        $this->assertSame(1, DB::table('orders')->where('legacy_order_number', 'SETTLETEST:run-1')->count());
        $this->assertSame(1, DB::table('orders')->where('legacy_order_number', 'ORD-2026-1')->count());
        $this->assertSame(1, DB::table('orders')->whereNull('legacy_order_number')->count());
        $this->assertSame(1, DB::table('users')->where('email', 'supplier01@feeder.local')->count());
    }

    public function test_environment_guard_refuses_non_local_before_writes(): void
    {
        $guard = new LoadTestEnvironmentGuard;

        try {
            $guard->assertCanExecute('other');
            $this->fail('A non-target database flag was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('--database=dropshipping', $exception->getMessage());
        }

        try {
            $guard->assertCanExecute('dropshipping');
            $this->fail('The testing environment was accepted for writes.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('APP_ENV', $exception->getMessage());
        }
    }

    private function createSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('email')->nullable();
        });

        Schema::create('companies', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->string('name')->nullable();
        });

        Schema::create('orders', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->unsignedBigInteger('reseller_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('legacy_order_number')->nullable();
        });

        Schema::create('order_items', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->unsignedBigInteger('order_id')->nullable();
        });

        Schema::create('supplier_settlement_batches', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->string('status')->nullable();
            $table->date('settlement_date')->nullable();
        });

        Schema::create('supplier_settlement_invoices', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->unsignedBigInteger('batch_id')->nullable();
            $table->string('payment_status')->nullable();
            $table->unsignedBigInteger('effective_payment_id')->nullable();
        });

        Schema::create('supplier_settlement_invoice_lines', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
        });

        Schema::create('supplier_payments', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->unsignedBigInteger('bank_export_line_id')->nullable();
        });

        Schema::create('reseller_settlement_batches', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->string('status')->nullable();
        });

        Schema::create('reseller_settlement_invoices', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->unsignedBigInteger('batch_id')->nullable();
            $table->string('payment_status')->nullable();
            $table->unsignedBigInteger('effective_payment_id')->nullable();
        });

        Schema::create('reseller_settlement_invoice_lines', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
        });

        Schema::create('reseller_payments', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->unsignedBigInteger('invoice_id')->nullable();
        });

        Schema::create('courier_receipt_imports', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->string('original_filename')->nullable();
            $table->string('status')->nullable();
        });

        Schema::create('courier_receipt_import_rows', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->unsignedBigInteger('courier_receipt_import_id')->nullable();
            $table->unsignedBigInteger('matched_order_id')->nullable();
        });

        Schema::create('courier_remittance_applications', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('courier_receipt_import_id')->nullable();
        });

        Schema::create('financial_payment_cycles', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->string('status')->nullable();
            $table->unsignedBigInteger('supplier_batch_id')->nullable();
            $table->unsignedBigInteger('reseller_batch_id')->nullable();
        });

        Schema::create('financial_daily_summaries', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->unsignedBigInteger('payment_cycle_id')->nullable();
        });

        Schema::create('financial_summary_contributions', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->unsignedBigInteger('daily_summary_id')->nullable();
            $table->unsignedBigInteger('payment_cycle_id')->nullable();
            $table->string('source_type')->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
        });
    }

    private function seedScopedGraph(): void
    {
        DB::table('companies')->insert([
            ['id' => 10, 'name' => 'LOADTEST oct2026a lk_filler'],
            ['id' => 11, 'name' => 'Shared Supplier Co'],
        ]);

        DB::table('users')->insert([
            ['id' => 50, 'company_id' => 10, 'email' => 'loadtest.oct2026a.lk_filler@example.test'],
            ['id' => 35, 'company_id' => 11, 'email' => 'supplier01@feeder.local'],
        ]);

        DB::table('orders')->insert([
            ['id' => 100, 'supplier_id' => 35, 'reseller_id' => 50, 'customer_id' => null, 'legacy_order_number' => 'LOADTEST:oct2026a:00001'],
            ['id' => 101, 'supplier_id' => 35, 'reseller_id' => 50, 'customer_id' => null, 'legacy_order_number' => 'LOADTEST:oct2026a:00002'],
            ['id' => 200, 'supplier_id' => 35, 'reseller_id' => null, 'customer_id' => null, 'legacy_order_number' => 'SETTLETEST:run-1'],
            ['id' => 300, 'supplier_id' => 35, 'reseller_id' => null, 'customer_id' => null, 'legacy_order_number' => 'ORD-2026-1'],
            ['id' => 400, 'supplier_id' => 35, 'reseller_id' => null, 'customer_id' => null, 'legacy_order_number' => null],
        ]);

        DB::table('order_items')->insert([
            ['id' => 1, 'order_id' => 100],
            ['id' => 2, 'order_id' => 101],
            ['id' => 3, 'order_id' => 200],
        ]);

        DB::table('supplier_settlement_batches')->insert([
            ['id' => 1, 'status' => 'LOCKED', 'settlement_date' => '2026-10-14'],
            ['id' => 86, 'status' => 'LOCKED', 'settlement_date' => '2026-10-25'],
        ]);

        DB::table('supplier_settlement_invoices')->insert([
            ['id' => 1, 'batch_id' => 1, 'payment_status' => 'PAID', 'effective_payment_id' => 1],
            ['id' => 86, 'batch_id' => 86, 'payment_status' => 'PAID', 'effective_payment_id' => 46],
        ]);

        DB::table('supplier_settlement_invoice_lines')->insert([
            ['id' => 1, 'invoice_id' => 1, 'order_id' => 200],
            ['id' => 2, 'invoice_id' => 86, 'order_id' => 100],
        ]);

        DB::table('supplier_payments')->insert([
            ['id' => 1, 'invoice_id' => 1, 'bank_export_line_id' => null],
            ['id' => 46, 'invoice_id' => 86, 'bank_export_line_id' => null],
        ]);

        DB::table('reseller_settlement_batches')->insert([
            ['id' => 53, 'status' => 'LOCKED'],
        ]);

        DB::table('reseller_settlement_invoices')->insert([
            ['id' => 20, 'batch_id' => 53, 'payment_status' => 'PAID', 'effective_payment_id' => 70],
        ]);

        DB::table('reseller_settlement_invoice_lines')->insert([
            ['id' => 1, 'invoice_id' => 20, 'order_id' => 101],
        ]);

        DB::table('reseller_payments')->insert([
            ['id' => 70, 'invoice_id' => 20],
        ]);

        DB::table('courier_receipt_imports')->insert([
            ['id' => 999, 'original_filename' => 'fardar-lk-lkr-delivered.csv', 'status' => 'CONFIRMED'],
        ]);

        DB::table('courier_receipt_import_rows')->insert([
            ['id' => 1, 'courier_receipt_import_id' => 999, 'matched_order_id' => 100],
        ]);

        DB::table('courier_remittance_applications')->insert([
            ['id' => 1, 'order_id' => 100, 'courier_receipt_import_id' => 999],
        ]);

        DB::table('financial_payment_cycles')->insert([
            ['id' => 1, 'status' => 'CLOSED', 'supplier_batch_id' => 86, 'reseller_batch_id' => 53],
            ['id' => 4, 'status' => 'OPEN', 'supplier_batch_id' => null, 'reseller_batch_id' => null],
        ]);

        DB::table('financial_daily_summaries')->insert([
            ['id' => 1, 'payment_cycle_id' => 1],
        ]);

        DB::table('financial_summary_contributions')->insert([
            ['id' => 1, 'daily_summary_id' => 1, 'payment_cycle_id' => 1, 'source_type' => 'courier_remittance_application', 'source_id' => 1, 'order_id' => 100],
            ['id' => 2, 'daily_summary_id' => 1, 'payment_cycle_id' => 1, 'source_type' => 'supplier_settlement_invoice', 'source_id' => 86, 'order_id' => null],
        ]);
    }
}
