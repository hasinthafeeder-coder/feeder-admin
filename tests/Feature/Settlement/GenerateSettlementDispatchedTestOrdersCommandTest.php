<?php

namespace Tests\Feature\Settlement;

use App\Services\Settlement\SettlementDispatchedTestOrdersGenerator;
use Feeder\Core\Contracts\Courier\CourierBookingAdapter;
use Feeder\Core\Models\Courier;
use Feeder\Core\Models\CourierCity;
use Feeder\Core\Models\CourierService;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\Shipment;
use Feeder\Core\Services\Courier\CourierBookingAdapterResolver;
use Feeder\Core\Services\Courier\Curfox\RoyalBookingAdapter;
use Feeder\Core\Services\Courier\Fardar\FardarBookingAdapter;
use Feeder\Core\Services\Courier\ReceiptImport\FardarInvoiceParser;
use Feeder\Core\Services\Courier\ReceiptImport\RoyalExpressInvoiceParser;
use Feeder\Core\Services\Courier\ReceiptImport\TransExpressInvoiceParser;
use Feeder\Core\Services\Courier\Testing\LocalTestCourierBookingAdapter;
use Feeder\Core\Services\Courier\TransExpress\TransExpressBookingAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Isolated-database safety and format tests for settlement DISPATCHED fixtures.
 *
 * Never targets the shared dropshipping database.
 */
class GenerateSettlementDispatchedTestOrdersCommandTest extends TestCase
{
    private string $outputDir;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.env' => 'testing',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array',
        ]);

        $this->outputDir = storage_path('app/testing/settlement-dispatched-phpunit-'.Str::lower(Str::random(8)));
        File::ensureDirectoryExists($this->outputDir);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->outputDir)) {
            File::deleteDirectory($this->outputDir);
        }

        parent::tearDown();
    }

    public function test_command_refuses_without_confirm_flag(): void
    {
        $exit = Artisan::call('settlement:generate-dispatched-test-orders', [
            '--count' => 3,
            '--output-dir' => $this->outputDir,
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--confirm-test-data', Artisan::output());
    }

    public function test_generator_refuses_shared_dropshipping_database(): void
    {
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

    public function test_generator_refuses_non_local_environment(): void
    {
        config([
            'app.env' => 'production',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('APP_ENV must be "local" or "testing"');

        app(SettlementDispatchedTestOrdersGenerator::class)->assertSafeToRun();
    }

    public function test_generator_allows_isolated_sqlite_memory_database(): void
    {
        config([
            'app.env' => 'testing',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);

        app(SettlementDispatchedTestOrdersGenerator::class)->assertSafeToRun();
        $this->assertTrue(true);
    }

    public function test_local_test_adapter_returns_synthetic_tracking_without_http(): void
    {
        Http::fake();

        $adapter = new LocalTestCourierBookingAdapter('run-unit-1');
        $order = new Order(['id' => 1]);
        $courier = new Courier(['code' => 'ROYAL']);
        $service = new CourierService(['id' => 1]);
        $city = new CourierCity(['id' => 1]);

        $result = $adapter->book($order, $courier, $service, $city, null, 1.0, 350.0);

        $this->assertStringStartsWith('STLRA', $result['tracking_number']);
        $this->assertStringContainsString(LocalTestCourierBookingAdapter::MARKER, (string) $result['external_booking_ref']);
        $this->assertSame([], Http::recorded()->all());
    }

    public function test_resolver_override_prevents_production_adapter_resolution_for_registered_codes(): void
    {
        $resolver = app(CourierBookingAdapterResolver::class);
        $local = new LocalTestCourierBookingAdapter('run-override-1');

        foreach (['ROYAL', 'TRANSEXPRESS', 'FARDAR'] as $code) {
            $resolver->register($code, $local);
        }

        $royal = new Courier(['code' => 'ROYAL']);
        $tx = new Courier(['code' => 'TRANSEXPRESS']);
        $fardar = new Courier(['code' => 'FARDAR']);

        $this->assertInstanceOf(LocalTestCourierBookingAdapter::class, $resolver->resolve($royal));
        $this->assertInstanceOf(LocalTestCourierBookingAdapter::class, $resolver->resolve($tx));
        $this->assertInstanceOf(LocalTestCourierBookingAdapter::class, $resolver->resolve($fardar));
        $this->assertNotInstanceOf(RoyalBookingAdapter::class, $resolver->resolve($royal));
        $this->assertNotInstanceOf(TransExpressBookingAdapter::class, $resolver->resolve($tx));
        $this->assertNotInstanceOf(FardarBookingAdapter::class, $resolver->resolve($fardar));
    }

    public function test_native_invoice_headers_match_registered_parsers(): void
    {
        $generator = app(SettlementDispatchedTestOrdersGenerator::class);
        $method = new \ReflectionMethod($generator, 'headersFor');
        $method->setAccessible(true);

        $royalHeaders = $method->invoke($generator, 'ROYAL');
        $txHeaders = $method->invoke($generator, 'TRANSEXPRESS');
        $fardarHeaders = $method->invoke($generator, 'FARDAR');

        $this->assertSame(
            explode("\n", trim(app(RoyalExpressInvoiceParser::class)->templateCsv()))[0],
            implode(',', $royalHeaders)
        );
        $this->assertSame(
            explode("\n", trim(app(TransExpressInvoiceParser::class)->templateCsv()))[0],
            implode(',', $txHeaders)
        );
        $this->assertSame(
            explode("\n", trim(app(FardarInvoiceParser::class)->templateCsv()))[0],
            implode(',', $fardarHeaders)
        );
    }

    public function test_written_invoice_files_parse_as_delivered_eligible_rows(): void
    {
        $generator = app(SettlementDispatchedTestOrdersGenerator::class);

        $writeInvoice = new \ReflectionMethod($generator, 'writeInvoiceFile');
        $writeInvoice->setAccessible(true);
        $invoiceRow = new \ReflectionMethod($generator, 'invoiceDataRow');
        $invoiceRow->setAccessible(true);
        $headersFor = new \ReflectionMethod($generator, 'headersFor');
        $headersFor->setAccessible(true);
        $deliveredStatus = new \ReflectionMethod($generator, 'deliveredStatus');
        $deliveredStatus->setAccessible(true);

        $timestamp = now()->format('Ymd_His');
        $runId = 'parse-check-1';

        foreach (['ROYAL', 'TRANSEXPRESS', 'FARDAR'] as $code) {
            $matrix = [$headersFor->invoke($generator, $code)];
            $matrix[] = $invoiceRow->invoke(
                $generator,
                $code,
                'STLTEST'.$code.'00001',
                'ORD-'.$code.'-1',
                $deliveredStatus->invoke($generator, $code),
                1,
                '2200.00',
                '700.00',
            );

            $path = $writeInvoice->invoke($generator, $this->outputDir, $code, $timestamp, $runId, $matrix);
            $this->assertFileExists($path);

            $parser = match ($code) {
                'ROYAL' => app(RoyalExpressInvoiceParser::class),
                'TRANSEXPRESS' => app(TransExpressInvoiceParser::class),
                'FARDAR' => app(FardarInvoiceParser::class),
            };

            $parsed = $parser->parse(new UploadedFile($path, basename($path), null, null, true));
            $this->assertCount(1, $parsed['rows']);
            $this->assertTrue($parsed['rows'][0]['eligible_for_matching']);
            $this->assertSame('STLTEST'.$code.'00001', $parsed['rows'][0]['tracking_number']);
            $this->assertSame('', $parsed['rows'][0]['order_number']);
        }
    }

    public function test_invoice_data_row_maps_cod_and_delivery_charge_for_each_courier_format(): void
    {
        $generator = app(SettlementDispatchedTestOrdersGenerator::class);
        $invoiceRow = new \ReflectionMethod($generator, 'invoiceDataRow');
        $invoiceRow->setAccessible(true);
        $headersFor = new \ReflectionMethod($generator, 'headersFor');
        $headersFor->setAccessible(true);
        $deliveredStatus = new \ReflectionMethod($generator, 'deliveredStatus');
        $deliveredStatus->setAccessible(true);

        $cases = [
            'ROYAL' => [
                'cod' => '2200.00',
                'charge' => '700.00',
                'cod_headers' => ['COD', 'Collected COD'],
                'charge_header' => 'Delivery Charge',
            ],
            'TRANSEXPRESS' => [
                'cod' => '2150.00',
                'charge' => '650.00',
                'cod_headers' => ['Collected COD'],
                'charge_header' => 'Delivery Charge',
            ],
            'FARDAR' => [
                'cod' => '2100.00',
                'charge' => '600.00',
                'cod_headers' => ['Amount'],
                'charge_header' => 'Delivery Fee',
            ],
        ];

        foreach ($cases as $code => $case) {
            $headers = $headersFor->invoke($generator, $code);
            $row = $invoiceRow->invoke(
                $generator,
                $code,
                'STL'.$code.'00001',
                'ORD-'.$code,
                $deliveredStatus->invoke($generator, $code),
                1,
                $case['cod'],
                $case['charge'],
            );

            $this->assertCount(count($headers), $row, $code.' column count');
            $indexed = array_combine($headers, $row);
            $this->assertIsArray($indexed);

            foreach ($case['cod_headers'] as $header) {
                $this->assertSame($case['cod'], $indexed[$header], $code.' '.$header);
            }

            $this->assertSame($case['charge'], $indexed[$case['charge_header']], $code.' delivery charge');
            $this->assertNotSame('99.00', $indexed[$case['cod_headers'][0]]);
            $this->assertNotSame('1.00', $indexed[$case['charge_header']]);
        }
    }

    public function test_resolve_invoice_delivery_charge_prefers_shipment_snapshot(): void
    {
        $generator = app(SettlementDispatchedTestOrdersGenerator::class);
        $method = new \ReflectionMethod($generator, 'resolveInvoiceDeliveryCharge');
        $method->setAccessible(true);

        $order = new Order([
            'customer_payable_amount' => '2200.00',
            'courier_fee_amount' => '111.00',
        ]);
        $shipment = new Shipment([
            'courier_fee_snapshot' => '700.00',
        ]);

        $this->assertSame('700.00', $method->invoke($generator, $order, $shipment));

        $shipmentWithoutSnapshot = new Shipment([
            'courier_fee_snapshot' => null,
        ]);
        $this->assertSame('111.00', $method->invoke($generator, $order, $shipmentWithoutSnapshot));
    }

    public function test_regenerate_invoices_command_refuses_without_confirm_flag(): void
    {
        $exit = Artisan::call('settlement:regenerate-dispatched-test-invoices', [
            '--run-id' => 'run-unit-missing',
            '--output-dir' => $this->outputDir,
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--confirm-regenerate', Artisan::output());
    }

    public function test_production_booking_adapter_classes_remain_configured(): void
    {
        $map = (array) config('feeder.courier_booking_adapters', []);

        $this->assertSame(RoyalBookingAdapter::class, $map['ROYAL'] ?? null);
        $this->assertSame(TransExpressBookingAdapter::class, $map['TRANSEXPRESS'] ?? null);
        $this->assertSame(FardarBookingAdapter::class, $map['FARDAR'] ?? null);
        $this->assertTrue(is_a(LocalTestCourierBookingAdapter::class, CourierBookingAdapter::class, true));
    }
}
