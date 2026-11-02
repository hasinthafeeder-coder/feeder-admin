<?php

namespace Tests\Feature\Finance;

use App\Services\Finance\CourierRemittanceApplicationRecoveryService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Isolated recovery planning/execution for missing courier remittance applications.
 * Never targets the live shared dropshipping data set for writes in these tests.
 */
class CourierRemittanceApplicationRecoveryTest extends TestCase
{
    private const SCRATCH_DATABASE = 'feeder_remittance_recovery_test';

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
        $this->seedEvidence();
    }

    protected function tearDown(): void
    {
        DB::purge('mysql');
        (new \PDO('mysql:host=127.0.0.1;port=3306', 'root', 'admin'))->exec('DROP DATABASE IF EXISTS '.self::SCRATCH_DATABASE);

        parent::tearDown();
    }

    public function test_dry_run_reports_reconcilable_candidates_without_writing(): void
    {
        $plan = app(CourierRemittanceApplicationRecoveryService::class)->plan(999);

        $this->assertSame(self::SCRATCH_DATABASE, $plan['database']);
        $this->assertSame(2, $plan['source_rows']);
        $this->assertSame(1, $plan['candidate_count']);
        $this->assertSame(1, $plan['skipped_count']);
        $this->assertSame(0, $plan['blocked_count']);
        $this->assertFalse($plan['writes']);
        $this->assertSame('3042.50', $plan['totals_by_currency']['LKR']['net']);
        $this->assertSame(0, DB::table('courier_remittance_applications')->where('order_id', 200)->count());
    }

    public function test_isolated_execute_inserts_missing_application_and_is_idempotent(): void
    {
        $service = app(CourierRemittanceApplicationRecoveryService::class);

        $first = $service->execute(999);
        $this->assertTrue($first['writes']);
        $this->assertSame(1, $first['inserted_count']);
        $this->assertSame(1, DB::table('courier_remittance_applications')->where('order_id', 200)->count());
        $this->assertSame(2, $first['application_totals']['rows']);
        $this->assertSame($first['import_totals']['net'], $first['application_totals']['net']);

        $row = DB::table('courier_remittance_applications')->where('order_id', 200)->first();
        $this->assertSame('aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee', $row->uuid);
        $this->assertSame('3042.50', (string) $row->net_remittance_amount);

        $second = $service->execute(999);
        $this->assertSame(0, $second['inserted_count']);
        $this->assertSame(2, $second['skipped_count']);
        $this->assertSame(2, DB::table('courier_remittance_applications')->where('courier_receipt_import_id', 999)->count());
    }

    public function test_ordinary_shared_database_execution_remains_blocked_without_one_time_authorization(): void
    {
        $service = app(CourierRemittanceApplicationRecoveryService::class);
        config(['database.connections.mysql.database' => CourierRemittanceApplicationRecoveryService::SHARED_DATABASE]);

        $this->assertTrue($service->isSharedDatabase());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('exact one-time authorization');
        $service->execute(999);
    }

    public function test_one_time_authorization_cannot_be_reused_for_another_import(): void
    {
        $service = app(CourierRemittanceApplicationRecoveryService::class);
        config(['database.connections.mysql.database' => CourierRemittanceApplicationRecoveryService::SHARED_DATABASE]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('accepts only import 999');
        $service->execute(
            998,
            CourierRemittanceApplicationRecoveryService::ONE_TIME_SHARED_AUTHORIZATION
        );
    }

    public function test_one_time_authorization_with_wrong_phrase_is_rejected(): void
    {
        $service = app(CourierRemittanceApplicationRecoveryService::class);
        config(['database.connections.mysql.database' => CourierRemittanceApplicationRecoveryService::SHARED_DATABASE]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('exact one-time authorization');
        $service->execute(999, 'APPROVE-IMPORT-999-CRA-RECOVERY-TWICE');
    }

    public function test_invalid_reconciliation_aborts_supervised_path_without_writes(): void
    {
        $service = app(CourierRemittanceApplicationRecoveryService::class);
        config(['database.connections.mysql.database' => CourierRemittanceApplicationRecoveryService::SHARED_DATABASE]);

        $before = DB::table('courier_remittance_applications')->count();

        try {
            $service->execute(
                999,
                CourierRemittanceApplicationRecoveryService::ONE_TIME_SHARED_AUTHORIZATION
            );
            $this->fail('Expected supervised recovery to abort on fingerprint mismatch.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('expected 1857 applied rows', $exception->getMessage());
        }

        $this->assertSame($before, DB::table('courier_remittance_applications')->count());
        $this->assertSame(0, DB::table('courier_remittance_applications')->where('order_id', 200)->count());
    }

    public function test_blocked_candidate_aborts_isolated_execute_without_partial_writes(): void
    {
        DB::table('courier_receipt_import_rows')->where('id', 2)->update([
            'net_remittance_amount' => 1.00,
        ]);

        $before = DB::table('courier_remittance_applications')->count();
        $service = app(CourierRemittanceApplicationRecoveryService::class);

        try {
            $service->execute(999);
            $this->fail('Expected blocked reconciliation to abort.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('blocked by 1 validation failure', $exception->getMessage());
        }

        $this->assertSame($before, DB::table('courier_remittance_applications')->count());
    }

    public function test_settlement_claim_conflict_aborts_supervised_fingerprint_check(): void
    {
        DB::table('reseller_settlement_invoice_lines')->insert([
            'invoice_id' => null,
            'earning_obligation_id' => null,
            'order_id' => 200,
        ]);

        $plan = app(CourierRemittanceApplicationRecoveryService::class)->plan(999);
        $plan['import_id'] = 999;
        $plan['source_rows'] = CourierRemittanceApplicationRecoveryService::ONE_TIME_EXPECTED_SOURCE_ROWS;
        $plan['candidate_count'] = CourierRemittanceApplicationRecoveryService::ONE_TIME_EXPECTED_SOURCE_ROWS;
        $plan['skipped_count'] = 0;
        $plan['blocked_count'] = 0;
        $plan['settlement_claimed_count'] = 1;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('settlement claims are present');
        app(CourierRemittanceApplicationRecoveryService::class)->assertOneTimeImport999Reconciliation($plan);
    }

    public function test_blocks_amount_mismatch_and_flags_existing_settlement_claims_on_plan(): void
    {
        DB::table('reseller_settlement_invoice_lines')->insert([
            'invoice_id' => null,
            'earning_obligation_id' => null,
            'order_id' => 200,
        ]);

        $claimed = app(CourierRemittanceApplicationRecoveryService::class)->plan(999);
        $this->assertSame(1, $claimed['candidate_count']);
        $this->assertSame(1, $claimed['settlement_claimed_count']);
        $this->assertTrue($claimed['candidates'][0]['settlement_claimed']);

        DB::table('courier_receipt_import_rows')->where('id', 2)->update([
            'net_remittance_amount' => 1.00,
        ]);

        $blocked = app(CourierRemittanceApplicationRecoveryService::class)->plan(999);
        $this->assertSame(1, $blocked['blocked_count']);
        $this->assertStringContainsString('do not reconcile', $blocked['blocked'][0]['reason']);
    }

    public function test_one_time_authorization_is_rejected_on_non_shared_databases(): void
    {
        $service = app(CourierRemittanceApplicationRecoveryService::class);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('only valid on the shared dropshipping database');
        $service->execute(
            999,
            CourierRemittanceApplicationRecoveryService::ONE_TIME_SHARED_AUTHORIZATION
        );
    }

    private function seedEvidence(): void
    {
        DB::table('users')->insert(['id' => 1, 'email' => 'admin@example.test']);
        DB::table('orders')->insert([
            ['id' => 100, 'status' => 'DELIVERED'],
            ['id' => 200, 'status' => 'DELIVERED'],
        ]);
        DB::table('shipments')->insert([
            ['id' => 100, 'order_id' => 100, 'courier_service_id' => 7, 'tracking_number' => 'TRK-100'],
            ['id' => 200, 'order_id' => 200, 'courier_service_id' => 7, 'tracking_number' => 'TRK-200'],
        ]);
        DB::table('courier_receipt_imports')->insert([
            'id' => 999,
            'courier_service_id' => 7,
            'status' => 'CONFIRMED',
            'confirmed_at' => '2026-10-28 07:57:31',
        ]);
        DB::table('courier_receipt_import_rows')->insert([
            [
                'id' => 1,
                'courier_receipt_import_id' => 999,
                'normalized_tracking_number' => 'TRK-100',
                'gross_remittance_amount' => 1100.00,
                'courier_charge_amount' => 100.00,
                'net_remittance_amount' => 1000.00,
                'remittance_currency' => 'LKR',
                'remittance_business_date' => '2026-10-20',
                'matched_order_id' => 100,
                'matched_shipment_id' => 100,
                'message' => 'Applied. Order transitioned DISPATCHED → DELIVERED by remittance 11111111-2222-3333-4444-555555555555.',
                'applied_at' => '2026-10-28 07:57:31',
                'applied_by' => 1,
            ],
            [
                'id' => 2,
                'courier_receipt_import_id' => 999,
                'normalized_tracking_number' => 'TRK-200',
                'gross_remittance_amount' => 4242.50,
                'courier_charge_amount' => 1200.00,
                'net_remittance_amount' => 3042.50,
                'remittance_currency' => 'LKR',
                'remittance_business_date' => '2026-10-23',
                'matched_order_id' => 200,
                'matched_shipment_id' => 200,
                'message' => 'Applied. Order transitioned DISPATCHED → DELIVERED by remittance aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee.',
                'applied_at' => '2026-10-28 07:57:31',
                'applied_by' => 1,
            ],
        ]);
        DB::table('courier_remittance_applications')->insert([
            'uuid' => '11111111-2222-3333-4444-555555555555',
            'courier_receipt_import_id' => 999,
            'courier_receipt_import_row_id' => 1,
            'order_id' => 100,
            'shipment_id' => 100,
            'courier_service_id' => 7,
            'normalized_tracking_number' => 'TRK-100',
            'gross_remittance_amount' => 1100.00,
            'courier_charge_amount' => 100.00,
            'net_remittance_amount' => 1000.00,
            'currency_code' => 'LKR',
            'business_date' => '2026-10-20',
            'order_status_before' => 'DISPATCHED',
            'order_status_after' => 'DELIVERED',
            'order_status_history_id' => null,
            'applied_by' => 1,
            'applied_at' => '2026-10-28 07:57:31',
            'created_at' => '2026-10-28 07:57:31',
            'updated_at' => '2026-10-28 07:57:31',
        ]);
        DB::table('order_status_histories')->insert([
            'id' => 1,
            'order_id' => 200,
            'to_status' => 'DELIVERED',
        ]);
    }

    private function createTables(): void
    {
        Schema::create('users', function (Blueprint $t): void {
            $t->unsignedBigInteger('id')->primary();
            $t->string('email');
        });
        Schema::create('orders', function (Blueprint $t): void {
            $t->unsignedBigInteger('id')->primary();
            $t->string('status');
        });
        Schema::create('shipments', function (Blueprint $t): void {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('order_id');
            $t->unsignedBigInteger('courier_service_id');
            $t->string('tracking_number');
        });
        Schema::create('courier_receipt_imports', function (Blueprint $t): void {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('courier_service_id');
            $t->string('status');
            $t->timestamp('confirmed_at')->nullable();
        });
        Schema::create('courier_receipt_import_rows', function (Blueprint $t): void {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('courier_receipt_import_id');
            $t->string('normalized_tracking_number');
            $t->decimal('gross_remittance_amount', 15, 2)->nullable();
            $t->decimal('courier_charge_amount', 15, 2)->nullable();
            $t->decimal('net_remittance_amount', 15, 2)->nullable();
            $t->char('remittance_currency', 3)->nullable();
            $t->date('remittance_business_date')->nullable();
            $t->unsignedBigInteger('matched_order_id')->nullable();
            $t->unsignedBigInteger('matched_shipment_id')->nullable();
            $t->string('message')->nullable();
            $t->timestamp('applied_at')->nullable();
            $t->unsignedBigInteger('applied_by')->nullable();
        });
        Schema::create('courier_remittance_applications', function (Blueprint $t): void {
            $t->id();
            $t->uuid('uuid');
            $t->unsignedBigInteger('courier_receipt_import_id');
            $t->unsignedBigInteger('courier_receipt_import_row_id');
            $t->unsignedBigInteger('order_id');
            $t->unsignedBigInteger('shipment_id');
            $t->unsignedBigInteger('courier_service_id');
            $t->string('normalized_tracking_number', 191);
            $t->decimal('gross_remittance_amount', 15, 2)->nullable();
            $t->decimal('courier_charge_amount', 15, 2)->nullable();
            $t->decimal('net_remittance_amount', 15, 2)->nullable();
            $t->char('currency_code', 3)->nullable();
            $t->date('business_date')->nullable();
            $t->string('order_status_before', 30);
            $t->string('order_status_after', 30);
            $t->unsignedBigInteger('order_status_history_id')->nullable();
            $t->unsignedBigInteger('applied_by');
            $t->timestamp('applied_at');
            $t->timestamps();
            $t->unique('uuid', 'cra_uuid_unique');
            $t->unique('courier_receipt_import_row_id', 'cra_row_unique');
            $t->unique('order_id', 'cra_order_unique');
            $t->unique(['courier_service_id', 'normalized_tracking_number'], 'cra_service_tracking_unique');
        });
        Schema::create('order_status_histories', function (Blueprint $t): void {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('order_id');
            $t->string('to_status');
        });
        Schema::create('reseller_settlement_invoice_lines', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('invoice_id')->nullable();
            $t->unsignedBigInteger('earning_obligation_id')->nullable();
            $t->unsignedBigInteger('order_id')->nullable();
        });
        Schema::create('reseller_settlement_invoices', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('batch_id')->nullable();
            $t->string('instruction_status')->nullable();
        });
        Schema::create('reseller_settlement_batches', function (Blueprint $t): void {
            $t->id();
            $t->timestamp('voided_at')->nullable();
        });
    }
}
