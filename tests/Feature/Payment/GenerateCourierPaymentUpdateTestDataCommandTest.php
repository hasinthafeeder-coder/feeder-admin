<?php

namespace Tests\Feature\Payment;

use App\Services\Payment\CourierPaymentUpdateTestDataGenerator;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Models\Courier;
use Feeder\Core\Models\CourierCity;
use Feeder\Core\Models\CourierService;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\OrderItem;
use Feeder\Core\Models\Shipment;
use Feeder\Core\Services\Courier\ReceiptImport\FardarInvoiceParser;
use Feeder\Core\Services\Courier\ReceiptImport\RoyalExpressInvoiceParser;
use Feeder\Core\Services\Courier\ReceiptImport\TransExpressInvoiceParser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\SetsUpMarketData;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

class GenerateCourierPaymentUpdateTestDataCommandTest extends TestCase
{
    use SetsUpMarketData;
    use UsesMysqlTestDatabase;

    private string $outputDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpMysqlTestDatabase();
        $this->seedMarketLookups();
        config(['cache.default' => 'array', 'app.env' => 'testing']);

        $this->outputDir = storage_path('app/testing/courier-update-phpunit-'.Str::lower(Str::random(8)));
        File::ensureDirectoryExists($this->outputDir);

        $this->seedCourierServices();
    }

    protected function tearDown(): void
    {
        if (is_dir($this->outputDir)) {
            File::deleteDirectory($this->outputDir);
        }

        $this->tearDownMysqlTestDatabase();

        parent::tearDown();
    }

    public function test_command_refuses_without_confirm_flag(): void
    {
        $before = Order::query()->where('order_number', 'like', 'COURIERTEST-%')->count();

        $exit = Artisan::call('courier-payment:generate-local-test-data', [
            '--per-courier' => 7,
            '--output-dir' => $this->outputDir,
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--confirm-local-test-data', Artisan::output());
        $this->assertSame(
            $before,
            Order::query()->where('order_number', 'like', 'COURIERTEST-%')->count()
        );
    }

    public function test_generator_refuses_non_local_environment(): void
    {
        config(['app.env' => 'production']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('APP_ENV must be "local" or "testing"');

        app(CourierPaymentUpdateTestDataGenerator::class)->assertSafeToRun();
    }

    public function test_generator_refuses_production_like_database_name(): void
    {
        config([
            'app.env' => 'local',
            'database.connections.mysql.database' => 'feeder_production',
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('production/staging');

        app(CourierPaymentUpdateTestDataGenerator::class)->assertSafeToRun();
    }

    public function test_generate_is_repeat_safe_and_produces_parseable_invoices(): void
    {
        $this->purgeCourierTestOrdersInsideTestTransaction();

        $perCourier = 7;

        $first = app(CourierPaymentUpdateTestDataGenerator::class)->generate($perCourier, $this->outputDir);

        $this->assertTrue($first['validation']['ok'], implode("\n", $first['validation']['failures']));
        $this->assertSame($perCourier * 3, $first['orders_created']);
        $this->assertSame(0, $first['orders_reused']);
        $this->assertSame(
            $perCourier * 3,
            Order::query()->where('order_number', 'like', 'COURIERTEST-%')->count()
        );

        foreach (['ROYAL', 'TRANSEXPRESS', 'FARDAR'] as $code) {
            $this->assertSame($perCourier, $first['couriers'][$code]['orders']);
            $this->assertFileExists($first['couriers'][$code]['invoice_path']);
        }

        $this->assertFileExists($first['manifest_path']);
        $this->assertFileExists($first['validation_path']);

        $royalParsed = app(RoyalExpressInvoiceParser::class)->parse(new UploadedFile(
            $first['couriers']['ROYAL']['invoice_path'],
            'royal.xlsx',
            null,
            null,
            true
        ));
        $this->assertFalse($royalParsed['file_has_cod_amounts']);
        $this->assertFalse($royalParsed['file_has_delivery_charges']);
        $this->assertNotEmpty($royalParsed['rows']);

        $txParsed = app(TransExpressInvoiceParser::class)->parse(new UploadedFile(
            $first['couriers']['TRANSEXPRESS']['invoice_path'],
            'tx.xlsx',
            null,
            null,
            true
        ));
        $this->assertNotEmpty($txParsed['rows']);

        $fardarParsed = app(FardarInvoiceParser::class)->parse(new UploadedFile(
            $first['couriers']['FARDAR']['invoice_path'],
            'fardar.csv',
            null,
            null,
            true
        ));
        $this->assertNotEmpty($fardarParsed['rows']);

        foreach (Order::query()->where('order_number', 'like', 'COURIERTEST-%')->get() as $order) {
            $this->assertSame(OrderStatus::DISPATCHED, $order->status);
            $this->assertSame('COURIERTEST Customer', $order->customer_name_snapshot);
        }

        $second = app(CourierPaymentUpdateTestDataGenerator::class)->generate($perCourier, $this->outputDir);

        $this->assertTrue($second['validation']['ok'], implode("\n", $second['validation']['failures']));
        $this->assertSame(0, $second['orders_created']);
        $this->assertSame($perCourier * 3, $second['orders_reused']);
        $this->assertSame(
            $perCourier * 3,
            Order::query()->where('order_number', 'like', 'COURIERTEST-%')->count()
        );
    }

    public function test_command_succeeds_with_confirm_flag_in_testing(): void
    {
        $this->purgeCourierTestOrdersInsideTestTransaction();

        $exit = Artisan::call('courier-payment:generate-local-test-data', [
            '--per-courier' => 7,
            '--output-dir' => $this->outputDir,
            '--confirm-local-test-data' => true,
        ]);
        $output = Artisan::output();

        $this->assertSame(0, $exit, $output);
        $this->assertTrue(
            str_contains($output, 'Validation: PASS') || str_contains($output, 'Courier Payment Update local test data ready.'),
            $output
        );
        $this->assertSame(21, Order::query()->where('order_number', 'like', 'COURIERTEST-%')->count());
    }

    /**
     * Test-transaction-only cleanup so shared local MySQL leftovers do not break assertions.
     * Rolled back in tearDown — does not permanently delete developer fixtures.
     */
    private function purgeCourierTestOrdersInsideTestTransaction(): void
    {
        $orderIds = Order::query()
            ->where('order_number', 'like', 'COURIERTEST-%')
            ->pluck('id');

        if ($orderIds->isEmpty()) {
            return;
        }

        Shipment::query()->whereIn('order_id', $orderIds)->delete();
        OrderItem::query()->whereIn('order_id', $orderIds)->delete();
        // OrderStatusHistory blocks Eloquent deletes; use the query builder.
        DB::table('order_status_histories')->whereIn('order_id', $orderIds)->delete();
        Order::query()->whereIn('id', $orderIds)->delete();
    }

    private function seedCourierServices(): void
    {
        foreach ([
            ['ROYAL', 'Royal Express'],
            ['TRANSEXPRESS', 'TransExpress'],
            ['FARDAR', 'Fardar Express Domestic'],
        ] as [$code, $name]) {
            $courier = Courier::query()->firstOrCreate(
                ['code' => $code],
                ['name' => $name, 'is_active' => true]
            );
            $courier->forceFill(['name' => $name, 'is_active' => true])->save();

            CourierService::query()->firstOrCreate(
                [
                    'courier_id' => $courier->id,
                    'code' => 'STANDARD',
                ],
                [
                    'name' => 'Standard Delivery',
                    'external_service_id' => strtolower($code).'-standard',
                    'is_active' => true,
                ]
            );

            $existingCity = CourierCity::query()
                ->where('courier_id', $courier->id)
                ->where('is_active', true)
                ->orderBy('id')
                ->first();

            if ($existingCity === null) {
                CourierCity::query()->create([
                    'courier_id' => $courier->id,
                    'external_id' => 'couriertest-city-'.$code,
                    'name' => 'COURIERTEST City '.$code,
                    'city_name' => 'Colombo',
                    'district_name' => 'Colombo',
                    'is_active' => true,
                ]);
            }
        }
    }
}
