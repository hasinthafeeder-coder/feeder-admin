<?php

namespace Tests\Feature\Settlement;

use App\Services\Reseller\ResellerApprovalService;
use App\Services\Settlement\ManualSettlement\ManualSettlementCollisionGuard;
use App\Services\Settlement\ManualSettlement\ManualSettlementCourierFileWriter;
use App\Services\Settlement\ManualSettlement\ManualSettlementEnvironmentGuard;
use App\Services\Settlement\ManualSettlement\ManualSettlementParticipantProvisioner;
use App\Services\Settlement\ManualSettlement\ManualSettlementScenarioCatalog;
use App\Services\Settlement\ManualSettlement\ManualSettlementTestDataCleaner;
use App\Services\Settlement\ManualSettlement\ManualSettlementTestDataGenerator;
use App\Services\Settlement\ManualSettlement\ManualSettlementWaybillFactory;
use App\Services\Settlement\SettlementDispatchedTestOrdersGenerator;
use App\Services\Supplier\SupplierApprovalService;
use Feeder\Core\Contracts\Courier\CourierBookingAdapter;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\Country;
use Feeder\Core\Models\Market;
use Feeder\Core\Services\Courier\ReceiptImport\FardarInvoiceParser;
use Feeder\Core\Services\Courier\ReceiptImport\RoyalExpressInvoiceParser;
use Feeder\Core\Services\Courier\ReceiptImport\TransExpressInvoiceParser;
use Feeder\Core\Services\Courier\SupplierCourierAccountService;
use Feeder\Core\Services\Courier\Testing\LocalTestCourierBookingAdapter;
use Feeder\Core\Services\GoodsReceivedNoteService;
use Feeder\Core\Services\IntroducerBonus\IntroducerBonusTargetExceptionService;
use Feeder\Core\Services\ProductService;
use Feeder\Core\Services\Referral\ReferralService;
use Feeder\Core\Services\ResellerSupplierAssignmentService;
use Feeder\Core\Services\SupplierOperationMarketService;
use Feeder\Core\Support\MoneyNormalizer;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\UsesIsolatedSqliteSettlementGenerationDatabase;
use Tests\TestCase;

/**
 * Isolated checks for the manual settlement harness.
 *
 * These tests never open or write the shared dropshipping database.
 */
class ManualSettlementTestHarnessTest extends TestCase
{
    use UsesIsolatedSqliteSettlementGenerationDatabase;

    private string $outputDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->outputDir = storage_path('framework/testing/manual-settlement-'.Str::lower(Str::random(8)));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->outputDir)) {
            File::deleteDirectory($this->outputDir);
        }

        parent::tearDown();
    }

    public function test_dry_run_prints_the_default_plan_without_writing(): void
    {
        $exit = Artisan::call('settlement:generate-manual-test-data', [
            '--scenario' => 'default',
            '--output-dir' => $this->outputDir,
        ]);

        $output = Artisan::output();
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Dry run', $output);
        $this->assertStringContainsString('Orders: 26', $output);
        $this->assertStringContainsString('do not test persisted courier remittance', $output);
        $this->assertDirectoryDoesNotExist($this->outputDir);
    }

    public function test_default_scenario_keeps_markets_separate_and_omits_the_thousand_order_mode(): void
    {
        $catalog = app(ManualSettlementScenarioCatalog::class);
        $orders = $catalog->orders(ManualSettlementScenarioCatalog::SCENARIO_DEFAULT);

        $this->assertCount(26, $orders);
        $this->assertCount(20, array_filter($orders, static fn (array $order): bool => $order['market'] === 'LK' && $order['currency'] === 'LKR'));
        $this->assertCount(6, array_filter($orders, static fn (array $order): bool => $order['market'] === 'MY' && $order['currency'] === 'MYR'));
        $this->assertSame(
            [],
            array_filter($orders, static fn (array $order): bool => $order['market'] === 'LK' && $order['currency'] !== 'LKR')
        );
        $this->assertCount(1001, $catalog->orders(ManualSettlementScenarioCatalog::SCENARIO_OWN_ORDER_TARGET));

        $exceptionKeys = array_column(array_filter(
            $catalog->participants(ManualSettlementScenarioCatalog::SCENARIO_DEFAULT),
            static fn (array $participant): bool => $participant['target_exception'] === true
        ), 'key');
        $this->assertSame(['lk_d', 'my_g'], array_values($exceptionKeys));
    }

    public function test_planned_status_paths_are_legal_and_do_not_confirm_delivery(): void
    {
        $catalog = app(ManualSettlementScenarioCatalog::class);

        foreach ($catalog->orders(ManualSettlementScenarioCatalog::SCENARIO_DEFAULT) as $order) {
            $this->assertNotSame(OrderStatus::DELIVERED->value, $order['intended_status']);
            $path = $catalog->transitionPath((string) $order['outcome']);
            $this->assertSame($order['intended_status'], $path[array_key_last($path)]->value);

            for ($index = 1, $count = count($path); $index < $count; $index++) {
                $this->assertTrue(
                    OrderStatus::canTransitionTo($path[$index - 1], $path[$index]),
                    $path[$index - 1]->value.' -> '.$path[$index]->value
                );
            }
        }
    }

    public function test_execute_requires_environment_and_confirmation_guards(): void
    {
        $guard = app(ManualSettlementEnvironmentGuard::class);

        $exit = Artisan::call('settlement:generate-manual-test-data', [
            '--execute' => true,
            '--run-id' => 'manual-run-1',
        ]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--confirm-test-data', Artisan::output());

        config(['app.env' => 'production']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('APP_ENV must be "local"');
        $guard->assertCanExecute('dropshipping');
    }

    public function test_testing_environment_and_non_mysql_driver_cannot_write(): void
    {
        $guard = app(ManualSettlementEnvironmentGuard::class);

        config([
            'app.env' => 'testing',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);

        try {
            $guard->assertCanExecute('dropshipping');
            $this->fail('Testing environment was allowed to write.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('APP_ENV must be "local"', $exception->getMessage());
        }

        config(['app.env' => 'local']);

        try {
            $guard->assertCanExecute('dropshipping');
            $this->fail('SQLite was allowed to write.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('MySQL', $exception->getMessage());
        }
    }

    public function test_non_localhost_host_is_refused_before_a_connection_is_required(): void
    {
        config([
            'app.env' => 'local',
            'database.default' => 'mysql',
            'database.connections.mysql.driver' => 'mysql',
            'database.connections.mysql.host' => '10.1.1.1',
            'database.connections.mysql.database' => 'dropshipping',
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not a localhost address');
        app(ManualSettlementEnvironmentGuard::class)->assertCanExecute('dropshipping');
    }

    public function test_database_flag_must_name_dropshipping(): void
    {
        config(['app.env' => 'local']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('--database=dropshipping');
        app(ManualSettlementEnvironmentGuard::class)->assertCanExecute('dropshipping_local');
    }

    public function test_run_id_and_tracking_collisions_are_rejected(): void
    {
        $guard = app(ManualSettlementEnvironmentGuard::class);

        $this->expectException(\InvalidArgumentException::class);
        $guard->assertRunId('SETTLETEST-run');
    }

    public function test_existing_order_and_waybill_collisions_are_rejected(): void
    {
        $this->setUpIsolatedSqliteSettlementGenerationDatabase();
        Schema::table('orders', function ($table): void {
            $table->string('legacy_order_number')->nullable();
        });
        Schema::table('shipments', function ($table): void {
            $table->string('external_booking_ref')->nullable();
        });

        DB::table('orders')->insert([
            'legacy_order_number' => 'MANSETTLE:manual-run-1',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('shipments')->insert([
            'tracking_number' => 'MSRAEXAMPLE00001',
        ]);

        $collision = app(ManualSettlementCollisionGuard::class);

        try {
            $collision->assertClear('manual-run-1', [], [], []);
            $this->fail('Duplicate run id was accepted.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('already exists', $exception->getMessage());
        }

        DB::table('orders')->delete();

        try {
            $collision->assertClear('manual-run-2', ['MSRAEXAMPLE00001'], [], []);
            $this->fail('Duplicate tracking number was accepted.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('MSRAEXAMPLE00001', $exception->getMessage());
        }
    }

    public function test_waybills_come_from_the_local_adapter_and_avoid_reserved_prefixes(): void
    {
        $tracking = app(ManualSettlementWaybillFactory::class)->trackingNumber('ROYAL', 'manual-run-1', 1);

        $this->assertStringStartsWith('MSRA', $tracking);
        $this->assertStringNotContainsString('STL', strtoupper($tracking));
        $this->assertTrue(is_a(LocalTestCourierBookingAdapter::class, CourierBookingAdapter::class, true));
    }

    public function test_courier_files_match_parsers_and_keep_problem_rows_separate(): void
    {
        $catalog = app(ManualSettlementScenarioCatalog::class);
        $assigned = app(ManualSettlementWaybillFactory::class)->assign(
            $catalog->orders(ManualSettlementScenarioCatalog::SCENARIO_DEFAULT),
            'manual-run-1',
        );

        foreach ($assigned['orders'] as &$order) {
            $order['order_number'] = 'MS-'.$order['sequence'];
            $order['order_id'] = $order['sequence'];
            $order['shipment_id'] = $order['sequence'];
        }
        unset($order);

        $written = app(ManualSettlementCourierFileWriter::class)->write(
            $this->outputDir,
            'manual-run-1',
            $assigned['orders'],
            $assigned['unknown_by_courier'],
        );

        $success = array_values(array_filter(
            $written['files'],
            static fn (array $file): bool => $file['role'] === 'success'
        ));
        $problems = array_values(array_filter(
            $written['files'],
            static fn (array $file): bool => $file['role'] === 'problem'
        ));

        $this->assertCount(3, $problems);
        $this->assertNotEmpty($success);

        foreach ($success as $file) {
            $this->assertCount(1, $file['currencies']);
            $this->assertFalse($file['financial_columns_persisted_by_parser']);
            $header = str_getcsv((string) file($file['csv_path'])[0]);
            $template = match ($file['courier']) {
                'ROYAL' => app(RoyalExpressInvoiceParser::class)->templateCsv(),
                'TRANSEXPRESS' => app(TransExpressInvoiceParser::class)->templateCsv(),
                'FARDAR' => app(FardarInvoiceParser::class)->templateCsv(),
                default => '',
            };
            $this->assertSame(str_getcsv((string) strtok($template, "\n")), $header);
            $this->assertContains($file['format_id'], [
                RoyalExpressInvoiceParser::FORMAT_ID,
                TransExpressInvoiceParser::FORMAT_ID,
                FardarInvoiceParser::FORMAT_ID,
            ]);
        }

        $successTrackings = [];
        foreach ($written['orders'] as $order) {
            if ($order['file_role'] === 'success') {
                $this->assertNotNull($order['filename']);
                $this->assertNotNull($order['row_number']);
                $this->assertSame('deliver', $order['outcome']);
                $successTrackings[] = $order['tracking_number'];
            }
        }

        foreach ($written['problem_rows'] as $row) {
            $this->assertNotContains($row['filename'], array_column($success, 'csv_path'));
            if ($row['kind'] !== 'duplicate' && $row['kind'] !== 'service_mismatch') {
                $this->assertNotContains($row['tracking_number'], $successTrackings);
            }
        }

        $assemble = new \ReflectionMethod(ManualSettlementTestDataGenerator::class, 'manifest');
        $assemble->setAccessible(true);
        $manifest = $assemble->invoke(
            app(ManualSettlementTestDataGenerator::class),
            'default',
            'manual-run-1',
            $written['orders'],
            [],
            $written['files'],
            $written['problem_rows'],
            ['Native parsers discard collected COD and courier charges.'],
            true,
        );

        $this->assertSame('manual-run-1', $manifest['run_id']);
        $this->assertTrue($manifest['complete']);
        $this->assertCount(26, $manifest['orders']);
        foreach ($manifest['orders'] as $order) {
            foreach ([
                'run_id',
                'scenario',
                'order_id',
                'order_number',
                'market',
                'currency',
                'courier',
                'shipment_id',
                'tracking_number',
                'filename',
                'row_number',
                'intended_status',
                'expected_settlement_eligibility',
            ] as $field) {
                $this->assertArrayHasKey($field, $order);
            }
        }
    }

    public function test_cleanup_dry_run_does_not_delete_and_reports_payment_protections(): void
    {
        $this->setUpIsolatedSqliteSettlementGenerationDatabase();
        Schema::table('orders', function ($table): void {
            $table->string('legacy_order_number')->nullable();
            $table->unsignedBigInteger('reseller_id')->nullable();
        });

        $now = now();
        DB::table('users')->insert([
            'id' => 1,
            'uuid' => 'USER000001',
            'email' => 'mansettle.cleanup1.actor@example.invalid',
            'phone' => '0709300001',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('orders')->insert([
            'id' => 50,
            'order_number' => 'MS-50',
            'status' => 'DISPATCHED',
            'legacy_order_number' => 'MANSETTLE:cleanup-run-1',
            'supplier_id' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('orders')->insert([
            'id' => 100,
            'order_number' => 'FD-100',
            'status' => 'DELIVERED',
            'legacy_order_number' => 'SETTLETEST:run-20261014-111351',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('supplier_settlement_batches')->insert([
            'id' => 1,
            'uuid' => 'BATCH00001',
            'batch_number' => 'SSB-PROTECTED',
            'market_id' => 1,
            'market_code_snapshot' => 'LK',
            'timezone_snapshot' => 'Asia/Colombo',
            'settlement_date' => '2026-10-14',
            'kind' => 'DAILY',
            'sequence' => 1,
            'status' => 'LOCKED',
            'generation_source' => 'MANUAL',
            'generated_by' => 1,
            'generated_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('supplier_settlement_invoices')->insert([
            'id' => 9,
            'uuid' => 'INV0000009',
            'invoice_number' => 'SSI-PROTECTED',
            'batch_id' => 1,
            'supplier_company_id' => 1,
            'supplier_company_name_snapshot' => 'Existing supplier',
            'currency_id' => 1,
            'currency_code_snapshot' => 'LKR',
            'payable_total' => 50000,
            'payment_status' => 'PAID',
            'instruction_status' => 'PAID',
            'issued_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('supplier_settlement_invoice_lines')->insert([
            'uuid' => 'LINE000009',
            'invoice_id' => 9,
            'settlement_date' => '2026-10-14',
            'order_id' => 50,
            'order_item_id' => 1,
            'order_number_snapshot' => 'MS-50',
            'order_status_snapshot' => 'DELIVERED',
            'supplier_user_id' => 1,
            'shipment_id' => 1,
            'tracking_number_snapshot' => 'MSRA00001',
            'courier_service_id' => 1,
            'courier_receipt_import_id' => 1,
            'courier_receipt_import_row_id' => 1,
            'product_id' => 1,
            'product_variant_id' => 1,
            'product_name_snapshot' => 'Existing',
            'variant_name_snapshot' => 'Existing',
            'quantity' => 1,
            'unit_cost' => 500,
            'line_payable' => 500,
            'currency_id' => 1,
            'currency_code_snapshot' => 'LKR',
            'line_payment_status' => 'PAID',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $manifestPath = $this->outputDir.DIRECTORY_SEPARATOR.'manifest.json';
        File::ensureDirectoryExists($this->outputDir);
        File::put($manifestPath, json_encode([
            'run_id' => 'cleanup-run-1',
            'marker' => 'MANSETTLE:cleanup-run-1',
            'orders' => [[
                'order_id' => 50,
                'scenario' => 'protected',
            ], [
                'order_id' => 100,
                'scenario' => 'existing-fardar',
            ]],
            'entities' => [
                'users' => [[
                    'id' => 1,
                    'key' => 'actor',
                    'email' => 'mansettle.cleanup1.actor@example.invalid',
                ]],
                'products' => [],
                'companies' => [],
            ],
        ], JSON_THROW_ON_ERROR));

        $before = DB::table('orders')->count();
        $exit = Artisan::call('settlement:cleanup-manual-test-data', [
            '--run-id' => 'cleanup-run-1',
            '--manifest' => $manifestPath,
        ]);
        $output = Artisan::output();

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('Dry run', $output);
        $this->assertStringContainsString('protected', strtolower($output));
        $this->assertSame($before, DB::table('orders')->count());
        $this->assertSame(1, DB::table('supplier_settlement_batches')->where('id', 1)->count());
        $this->assertSame('SETTLETEST:run-20261014-111351', DB::table('orders')->where('id', 100)->value('legacy_order_number'));
        $this->assertSame('PAID', DB::table('supplier_settlement_invoices')->where('id', 9)->value('payment_status'));
    }

    public function test_cleanup_execute_is_refused_outside_local_dropshipping_and_deletes_nothing(): void
    {
        $this->setUpIsolatedSqliteSettlementGenerationDatabase();
        Schema::table('orders', function ($table): void {
            $table->string('legacy_order_number')->nullable();
        });

        $now = now();
        DB::table('orders')->insert([
            'id' => 70,
            'order_number' => 'MS-70',
            'status' => 'DISPATCHED',
            'legacy_order_number' => 'MANSETTLE:cleanup-run-2',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $manifestPath = $this->outputDir.DIRECTORY_SEPARATOR.'manifest.json';
        File::ensureDirectoryExists($this->outputDir);
        File::put($manifestPath, json_encode([
            'run_id' => 'cleanup-run-2',
            'marker' => 'MANSETTLE:cleanup-run-2',
            'orders' => [['order_id' => 70, 'scenario' => 'clean']],
            'entities' => ['users' => [], 'products' => [], 'companies' => []],
        ], JSON_THROW_ON_ERROR));

        $exit = Artisan::call('settlement:cleanup-manual-test-data', [
            '--run-id' => 'cleanup-run-2',
            '--manifest' => $manifestPath,
            '--execute' => true,
            '--confirm-test-data' => true,
            '--database' => 'dropshipping',
        ]);

        $this->assertSame(1, $exit);
        $this->assertSame(1, DB::table('orders')->where('id', 70)->count());
    }

    public function test_clean_manifest_dry_run_lists_the_order_without_deleting_it(): void
    {
        $this->setUpIsolatedSqliteSettlementGenerationDatabase();
        Schema::table('orders', function ($table): void {
            $table->string('legacy_order_number')->nullable();
        });

        $now = now();
        DB::table('orders')->insert([
            'id' => 80,
            'order_number' => 'MS-80',
            'status' => 'DISPATCHED',
            'legacy_order_number' => 'MANSETTLE:cleanup-run-3',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $manifestPath = $this->outputDir.DIRECTORY_SEPARATOR.'manifest.json';
        File::ensureDirectoryExists($this->outputDir);
        File::put($manifestPath, json_encode([
            'run_id' => 'cleanup-run-3',
            'marker' => 'MANSETTLE:cleanup-run-3',
            'orders' => [['order_id' => 80, 'scenario' => 'clean']],
            'entities' => ['users' => [], 'products' => [], 'companies' => []],
        ], JSON_THROW_ON_ERROR));

        $plan = app(ManualSettlementTestDataCleaner::class)->inspect($manifestPath, 'cleanup-run-3');

        $this->assertFalse($plan['blocked']);
        $this->assertSame([80], $plan['deletable_order_ids']);
        $this->assertSame(1, DB::table('orders')->where('id', 80)->count());
    }

    public function test_supplier_payable_formula_is_unchanged_and_existing_generator_still_refuses_dropshipping(): void
    {
        $this->assertSame('502.00', app(MoneyNormalizer::class)->multiply('125.50', 4));

        config([
            'app.env' => 'local',
            'database.default' => 'mysql',
            'database.connections.mysql.database' => 'dropshipping',
            'database.connections.mysql.host' => '127.0.0.1',
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('shared dropshipping database');
        app(SettlementDispatchedTestOrdersGenerator::class)->assertSafeToRun();
    }

    public function test_preview_reports_a_duplicate_run_without_writing(): void
    {
        $this->setUpIsolatedSqliteSettlementGenerationDatabase();
        Schema::table('orders', function ($table): void {
            $table->string('legacy_order_number')->nullable();
        });
        DB::table('orders')->insert([
            'legacy_order_number' => 'MANSETTLE:manual-run-9',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $preview = app(ManualSettlementTestDataGenerator::class)->preview('default', 'manual-run-9');

        $this->assertTrue($preview['dry_run']);
        $this->assertNotEmpty($preview['collision_check']['failures']);
        $this->assertDirectoryDoesNotExist($this->outputDir);
    }

    public function test_supplier_operation_market_is_stored_before_approval_reloads_the_company(): void
    {
        $this->setUpIsolatedSqliteSettlementGenerationDatabase();
        Schema::table('companies', function (Blueprint $table): void {
            $table->unsignedBigInteger('operation_market_id')->nullable();
            $table->string('status')->nullable();
        });
        Schema::table('markets', function (Blueprint $table): void {
            $table->unsignedBigInteger('country_id')->nullable();
        });
        Schema::dropIfExists('portals');
        Schema::dropIfExists('countries');
        Schema::create('portals', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
        });
        Schema::create('countries', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        $portalId = DB::table('portals')->insertGetId(['code' => PortalCode::SUPPLIER->value]);
        $countryId = DB::table('countries')->insertGetId([
            'uuid' => 'country-lk1',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $marketId = DB::table('markets')->insertGetId([
            'code' => 'lk',
            'country_id' => $countryId,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $companyId = DB::table('companies')->insertGetId([
            'uuid' => 'cmpmarket1',
            'name' => 'MANSETTLE:market-run lk_s1',
            'portal_id' => $portalId,
            'operation_market_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $unsavedCompanyId = DB::table('companies')->insertGetId([
            'uuid' => 'cmpmarket2',
            'name' => 'MANSETTLE:market-run lk_s2',
            'portal_id' => $portalId,
            'operation_market_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $country = Country::query()->findOrFail($countryId);
        $unsaved = Company::query()->findOrFail($unsavedCompanyId);
        app(SupplierOperationMarketService::class)->assignOnRegistration($unsaved, (string) $country->uuid);

        $this->assertSame($marketId, (int) $unsaved->operation_market_id);
        $this->assertNull(DB::table('companies')->where('id', $unsavedCompanyId)->value('operation_market_id'));

        $stored = app(ManualSettlementParticipantProvisioner::class)->persistSupplierOperationMarket(
            Company::query()->findOrFail($companyId),
            (string) $country->uuid,
            (int) Market::query()->findOrFail($marketId)->id,
        );

        $this->assertSame($marketId, (int) $stored->operation_market_id);
        $this->assertSame($marketId, (int) DB::table('companies')->where('id', $companyId)->value('operation_market_id'));

        Company::query()->findOrFail($companyId)->update(['status' => 'ACTIVE']);

        $this->assertSame($marketId, (int) DB::table('companies')->where('id', $companyId)->value('operation_market_id'));
    }

    public function test_generation_failure_records_created_ids_for_cleanup(): void
    {
        $this->setUpIsolatedSqliteSettlementGenerationDatabase();
        $this->app->bind(ManualSettlementParticipantProvisioner::class, function ($app): ManualSettlementParticipantProvisioner {
            return new class($app->make(ManualSettlementScenarioCatalog::class), $app->make(ResellerApprovalService::class), $app->make(SupplierApprovalService::class), $app->make(SupplierOperationMarketService::class), $app->make(ReferralService::class), $app->make(IntroducerBonusTargetExceptionService::class), $app->make(ResellerSupplierAssignmentService::class), $app->make(ProductService::class), $app->make(GoodsReceivedNoteService::class), $app->make(SupplierCourierAccountService::class)) extends ManualSettlementParticipantProvisioner
            {
                public function provision(string $scenario, string $runId, array $orders, ?callable $checkpoint = null): array
                {
                    $snapshot = [
                        'admin' => (object) [
                            'id' => 11,
                            'email' => 'mansettle.partialrun1.actor@example.invalid',
                            'phone' => '0709300001',
                        ],
                        'users' => [
                            'lk_s1' => (object) [
                                'id' => 12,
                                'email' => 'mansettle.partialrun1.lk_s1@example.invalid',
                                'phone' => '0709300010',
                            ],
                        ],
                        'companies' => [
                            'lk_s1' => (object) [
                                'id' => 21,
                                'name' => 'MANSETTLE:partial-run-1 lk_s1',
                            ],
                        ],
                        'relationships' => [],
                        'assignments' => [],
                        'products' => [],
                        'variants' => [],
                        'goods_received_notes' => [],
                        'courier_accounts' => [],
                    ];
                    if ($checkpoint !== null) {
                        $checkpoint($snapshot);
                    }

                    throw new \RuntimeException('The selected supplier does not have an operation market configured.');
                }
            };
        });

        $generator = app(ManualSettlementTestDataGenerator::class);
        $method = new \ReflectionMethod($generator, 'generateFromPlan');
        $method->setAccessible(true);

        try {
            $method->invoke($generator, 'default', 'partial-run-1', $this->outputDir, [
                'orders' => [],
                'unknown_by_courier' => [],
                'tracking_numbers' => [],
            ]);
            $this->fail('Generation was expected to stop.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('operation market configured', $exception->getMessage());
        }

        $manifestPath = $this->outputDir.DIRECTORY_SEPARATOR.'partial-run-1'.DIRECTORY_SEPARATOR.'manifest.json';
        $manifest = json_decode((string) file_get_contents($manifestPath), true);

        $this->assertFalse($manifest['complete']);
        $this->assertSame(12, $manifest['entities']['users'][1]['id']);
        $this->assertSame(21, $manifest['entities']['companies'][0]['id']);
        $this->assertSame([], $manifest['orders']);
        $this->assertNotSame('dropshipping', $manifest['database']['live_database']);
        $this->assertStringContainsString('operation market configured', implode(' ', $manifest['limitations']));

        Schema::table('orders', function (Blueprint $table): void {
            $table->string('legacy_order_number')->nullable();
        });

        $plan = app(ManualSettlementTestDataCleaner::class)->inspect($manifestPath, 'partial-run-1');

        $this->assertFalse($plan['blocked']);
        $this->assertSame([], $plan['deletable_order_ids']);
        $this->assertSame([11, 12], array_map(static fn (array $user): int => (int) $user['id'], $plan['would_delete_users']));
    }

    public function test_partial_run_cleanup_deletes_marked_users_and_leaves_protected_rows(): void
    {
        $this->setUpIsolatedSqliteSettlementGenerationDatabase();
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('legacy_order_number')->nullable();
        });

        $now = now();
        DB::table('companies')->insert([
            [
                'id' => 21,
                'uuid' => 'cmppurge21',
                'name' => 'MANSETTLE:partial-purge-1 lk_s1',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 99,
                'uuid' => 'cmpreal099',
                'name' => 'Existing Supplier',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
        DB::table('users')->insert([
            [
                'id' => 12,
                'uuid' => 'userpurge1',
                'company_id' => 21,
                'email' => 'mansettle.partialpurge1.lk_s1@example.invalid',
                'phone' => '0709300010',
                'status' => 'ACTIVE',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 99,
                'uuid' => 'userreal99',
                'company_id' => 99,
                'email' => 'existing.supplier@example.invalid',
                'phone' => '0709000099',
                'status' => 'ACTIVE',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
        DB::table('orders')->insert([
            'id' => 100,
            'supplier_id' => 99,
            'order_number' => 'SETTLETEST-100',
            'status' => 'DELIVERED',
            'legacy_order_number' => 'SETTLETEST:run-20261014-111351',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('supplier_settlement_batches')->insert([
            'id' => 1,
            'uuid' => 'batchprot1',
            'batch_number' => 'LK-20261014-1',
            'market_id' => 1,
            'market_code_snapshot' => 'LK',
            'timezone_snapshot' => 'Asia/Colombo',
            'settlement_date' => '2026-10-14',
            'kind' => 'DAILY',
            'sequence' => 1,
            'status' => 'LOCKED',
            'generation_source' => 'MANUAL',
            'generated_by' => 99,
            'generated_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $manifestPath = $this->outputDir.DIRECTORY_SEPARATOR.'manifest.json';
        File::ensureDirectoryExists($this->outputDir);
        File::put($manifestPath, json_encode([
            'run_id' => 'partial-purge-1',
            'marker' => 'MANSETTLE:partial-purge-1',
            'orders' => [],
            'entities' => [
                'users' => [
                    [
                        'id' => 12,
                        'key' => 'lk_s1',
                        'role' => 'supplier',
                        'email' => 'mansettle.partialpurge1.lk_s1@example.invalid',
                        'phone' => '0709300010',
                    ],
                    [
                        'id' => 99,
                        'key' => 'existing',
                        'role' => 'supplier',
                        'email' => 'existing.supplier@example.invalid',
                        'phone' => '0709000099',
                    ],
                ],
                'companies' => [
                    ['id' => 21, 'key' => 'lk_s1', 'name' => 'MANSETTLE:partial-purge-1 lk_s1'],
                    ['id' => 99, 'key' => 'existing', 'name' => 'Existing Supplier'],
                ],
                'products' => [],
            ],
        ], JSON_THROW_ON_ERROR));

        $cleaner = app(ManualSettlementTestDataCleaner::class);
        $plan = $cleaner->inspect($manifestPath, 'partial-purge-1');

        $this->assertFalse($plan['blocked']);
        $this->assertSame([], $plan['deletable_order_ids']);
        $this->assertSame([12], array_map(static fn (array $user): int => (int) $user['id'], $plan['would_delete_users']));
        $this->assertSame(1, DB::table('users')->where('id', 12)->count());
        $this->assertSame(1, DB::table('supplier_settlement_batches')->where('id', 1)->count());

        $purge = new \ReflectionMethod($cleaner, 'purge');
        $purge->setAccessible(true);
        $purge->invoke($cleaner, $plan);

        $this->assertSame(0, DB::table('users')->where('id', 12)->count());
        $this->assertSame(0, DB::table('companies')->where('id', 21)->count());
        $this->assertSame(1, DB::table('users')->where('id', 99)->count());
        $this->assertSame(1, DB::table('companies')->where('id', 99)->count());
        $this->assertSame('SETTLETEST:run-20261014-111351', DB::table('orders')->where('id', 100)->value('legacy_order_number'));
        $this->assertSame(1, DB::table('supplier_settlement_batches')->where('id', 1)->where('status', 'LOCKED')->count());
    }
}
