<?php

namespace Tests\Feature\Payment;

use App\Models\User;
use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Courier;
use Feeder\Core\Models\CourierReceiptImport;
use Feeder\Core\Models\CourierService;
use Feeder\Core\Support\SimpleXlsxWriter;
use Feeder\Core\Services\Courier\ReceiptImport\CourierReceiptInvoiceFileSummaryBuilder;
use Feeder\Core\Services\Courier\ReceiptImport\CourierReceiptInvoiceParserResolver;
use Feeder\Core\Services\Courier\ReceiptImport\FardarInvoiceParser;
use Feeder\Core\Services\Courier\ReceiptImport\RoyalExpressInvoiceParser;
use Feeder\Core\Services\Courier\ReceiptImport\TransExpressInvoiceParser;
use Feeder\Core\Services\UuidService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

class CourierReceiptInvoiceFileSummaryTest extends TestCase
{
    use UsesMysqlTestDatabase;

    /** @var list<string> */
    private array $allowedPermissions = [];

    private ?CourierService $royalService = null;

    private ?CourierService $transService = null;

    private ?CourierService $fardarService = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpMysqlTestDatabase();
        config(['cache.default' => 'array']);
        $this->allowPermissions(['orders.view']);
        [$this->royalService, $this->transService, $this->fardarService] = $this->seedCourierServices();
    }

    protected function tearDown(): void
    {
        $this->tearDownMysqlTestDatabase();

        parent::tearDown();
    }

    public function test_royal_express_file_summary_counts_delivered_skipped_invalid_and_duplicate_rows(): void
    {
        $parser = $this->app->make(RoyalExpressInvoiceParser::class);
        $builder = $this->app->make(CourierReceiptInvoiceFileSummaryBuilder::class);

        $csv = $this->royalCsv([
            ['RA05351900', '1193770', '', '', '', '1000', '1000', '250', '', '', '', 'DELIVERED'],
            ['RA05351872', '1193398', '', '', '', '500', '0', '250', '', '', '', 'RETURNED TO MERCHANT'],
            ['', '1193399', '', '', '', '', '', '', '', '', '', 'DELIVERED'],
            ['RA05351900', '1193400', '', '', '', '', '', '', '', '', '', 'DELIVERED'],
            ['', '', '', '', '', '', '', '', '', '', '', ''],
        ]);

        $summary = $builder->fromParsed($parser->parse($this->upload($csv, 'royal-summary.csv')));

        $this->assertSame(4, $summary['total_data_rows']);
        $this->assertSame(3, $summary['delivered_eligible_rows']);
        $this->assertSame(1, $summary['non_delivered_skipped_rows']);
        $this->assertSame(1, $summary['invalid_tracking_rows']);
        $this->assertSame(1, $summary['duplicate_tracking_rows']);
        $this->assertTrue($summary['cod_total_available']);
        $this->assertTrue($summary['delivery_charge_total_available']);
        $this->assertSame('1000.00', $summary['cod_total']);
        $this->assertSame('250.00', $summary['delivery_charge_total']);
        $this->assertTrue($summary['financials_available']);
    }

    public function test_file_summary_excludes_non_zero_returned_cod_and_charges_from_remittance_totals(): void
    {
        $parser = $this->app->make(RoyalExpressInvoiceParser::class);
        $builder = $this->app->make(CourierReceiptInvoiceFileSummaryBuilder::class);

        $csv = $this->royalCsv([
            ['RA-DEL-1', '1', '', '', '', '1000', '1000', '250', '', '', '', 'DELIVERED'],
            ['RA-RET-1', '2', '', '', '', '900', '900', '60', '', '', '', 'RETURNED TO MERCHANT'],
        ]);

        $summary = $builder->fromParsed($parser->parse($this->upload($csv, 'royal-return-cod.csv')));

        $this->assertSame(2, $summary['total_data_rows']);
        $this->assertSame(1, $summary['delivered_eligible_rows']);
        $this->assertSame(1, $summary['non_delivered_skipped_rows']);
        $this->assertSame('1000.00', $summary['cod_total']);
        $this->assertSame('250.00', $summary['delivery_charge_total']);

        $returnsOnly = $builder->fromParsed($parser->parse($this->upload($this->royalCsv([
            ['RA-RET-ONLY', '9', '', '', '', '2100', '2100', '600', '', '', '', 'RETURNED TO MERCHANT'],
        ]), 'royal-returns-only.csv')));

        $this->assertSame(0, $returnsOnly['delivered_eligible_rows']);
        $this->assertSame(1, $returnsOnly['non_delivered_skipped_rows']);
        $this->assertTrue($returnsOnly['cod_total_available']);
        $this->assertSame('0.00', $returnsOnly['cod_total']);
        $this->assertSame('0.00', $returnsOnly['delivery_charge_total']);
    }

    public function test_transexpress_file_summary_counts_delivered_versus_non_delivered(): void
    {
        $parser = $this->app->make(TransExpressInvoiceParser::class);
        $builder = $this->app->make(CourierReceiptInvoiceFileSummaryBuilder::class);

        $csv = $this->transCsv([
            ['2026-10-05', 'BG440118', '1214011', 'INV-1', '', '', '900', '150', '', '', '', 'Delivered'],
            ['2026-10-05', 'BG440119', '1214012', 'INV-2', '', '', '0', '0', '', '', '', 'Returned'],
            ['2026-10-05', 'BG440120', '1214013', 'INV-3', '', '', '100', '50', '', '', '', 'Delivered'],
        ]);

        $summary = $builder->fromParsed($parser->parse($this->upload($csv, 'tx-summary.csv')));

        $this->assertSame(3, $summary['total_data_rows']);
        $this->assertSame(2, $summary['delivered_eligible_rows']);
        $this->assertSame(1, $summary['non_delivered_skipped_rows']);
        $this->assertSame(0, $summary['invalid_tracking_rows']);
        $this->assertSame(0, $summary['duplicate_tracking_rows']);
        $this->assertTrue($summary['financials_available']);
        $this->assertSame('1000.00', $summary['cod_total']);
        $this->assertSame('200.00', $summary['delivery_charge_total']);
    }

    public function test_fardar_file_summary_counts_delivered_versus_non_delivered(): void
    {
        $parser = $this->app->make(FardarInvoiceParser::class);
        $builder = $this->app->make(CourierReceiptInvoiceFileSummaryBuilder::class);

        $csv = $this->fardarCsv([
            ['API4746450', '939667', '1', 'Client', '', '', 'Desc', 'Agent', 'Delivered', '1440', '425.00', '0', '0.00'],
            ['API4746451', '939668', '1', 'Client', '', '', 'Desc', 'Agent', 'Returned', '0', '0.00', '0', '0.00'],
            ['API4746450', '939669', '1', 'Client', '', '', 'Desc', 'Agent', 'Delivered', '500', '100.00', '0', '0.00'],
        ]);

        $summary = $builder->fromParsed($parser->parse($this->upload($csv, 'fardar-summary.csv')));

        $this->assertSame(3, $summary['total_data_rows']);
        $this->assertSame(2, $summary['delivered_eligible_rows']);
        $this->assertSame(1, $summary['non_delivered_skipped_rows']);
        $this->assertSame(0, $summary['invalid_tracking_rows']);
        $this->assertSame(1, $summary['duplicate_tracking_rows']);
        $this->assertTrue($summary['cod_total_available']);
        $this->assertTrue($summary['delivery_charge_total_available']);
        $this->assertSame('1940.00', $summary['cod_total']);
        $this->assertSame('525.00', $summary['delivery_charge_total']);
    }

    public function test_empty_and_malformed_files_raise_validation_errors_for_each_courier(): void
    {
        $resolver = $this->app->make(CourierReceiptInvoiceParserResolver::class);

        foreach ([
            ['ROYAL', "Waybill Number,Status\n", 'no data rows'],
            ['ROYAL', "Order Number,Status\n1193770,DELIVERED\n", 'Waybill Number'],
            ['TRANSEXPRESS', "Waybill ID,Order Status\n", 'no data rows'],
            ['TRANSEXPRESS', "Order No,Order Status\n1214011,Delivered\n", 'Waybill ID'],
            ['FARDAR', "Waybill ID,Delivery Status\n", 'no data rows'],
            ['FARDAR', "Order ID,Delivery Status\n939667,Delivered\n", 'Waybill ID'],
        ] as [$code, $csv, $expectedFragment]) {
            $parser = $resolver->forCourierCode($code);
            $this->assertNotNull($parser);

            try {
                $parser->parse($this->upload($csv, strtolower($code).'-bad.csv'));
                $this->fail('Expected ValidationException for '.$code.' malformed/empty file.');
            } catch (ValidationException $exception) {
                $this->assertStringContainsStringIgnoringCase(
                    $expectedFragment,
                    $exception->errors()['file'][0] ?? ''
                );
            }
        }

        try {
            $this->app->make(RoyalExpressInvoiceParser::class)
                ->parse($this->upload('', 'empty.csv'));
            $this->fail('Expected ValidationException for completely empty file.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors()['file'][0] ?? null);
        }
    }

    public function test_preview_response_includes_collected_cod_and_courier_charge_totals(): void
    {
        $csv = $this->royalCsv([
            ['RA-FS-1', '1', '', '', '', '1000', '1000', '250', '', '', '', 'DELIVERED'],
            ['RA-FS-2', '2', '', '', '', '500', '0', '250', '', '', '', 'RETURNED TO MERCHANT'],
        ]);

        $response = $this->actingAs($this->makeAdmin())
            ->postJson(route('payments.courier.preview'), [
                'courier_service' => $this->royalService->uuid,
                'order_count' => 1,
                'total_collected_cod' => '0',
                'delivery_charge' => '0',
                'net_income' => '0',
                'file' => $this->upload($csv, 'royal-preview-summary.csv'),
            ])
            ->assertOk()
            ->json('data.import.file_summary');

        $this->assertSame(2, $response['total_data_rows']);
        $this->assertSame(1, $response['delivered_eligible_rows']);
        $this->assertSame(1, $response['non_delivered_skipped_rows']);
        $this->assertSame(0, $response['invalid_tracking_rows']);
        $this->assertSame(0, $response['duplicate_tracking_rows']);
        $this->assertTrue($response['cod_total_available']);
        $this->assertTrue($response['delivery_charge_total_available']);
        $this->assertSame('1000.00', $response['cod_total']);
        $this->assertSame('250.00', $response['delivery_charge_total']);
        $this->assertTrue($response['financials_available']);
    }

    public function test_courier_update_page_exposes_file_summary_ui_and_stale_clear_behavior(): void
    {
        $content = $this->actingAs($this->makeAdmin())
            ->get(route('payments.courier.update'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Courier Invoice File Summary', $content);
        $this->assertStringContainsString('id="courierPaymentFileSummaryPanel"', $content);
        $this->assertStringContainsString('id="courierPaymentFileSummaryTotalRows"', $content);
        $this->assertStringContainsString('id="courierPaymentFileSummaryDelivered"', $content);
        $this->assertStringContainsString('id="courierPaymentFileSummarySkipped"', $content);
        $this->assertStringContainsString('id="courierPaymentFileSummaryInvalid"', $content);
        $this->assertStringContainsString('id="courierPaymentFileSummaryDuplicate"', $content);
        $this->assertStringContainsString('id="courierPaymentFileSummaryCod"', $content);
        $this->assertStringContainsString('id="courierPaymentFileSummaryCharge"', $content);
        $this->assertStringContainsString('Not available from this file format', $content);
        $this->assertStringContainsString('Invoice Totals', $content);
        $this->assertStringContainsString('applyInvoiceTotalsFromSummary', $content);
        $this->assertStringContainsString('summarizeSelectedFile', $content);
        $this->assertStringContainsString('clearStaleFileSummaryOnFileChange', $content);
        $this->assertStringContainsString('renderFileSummary', $content);
        $this->assertStringContainsString('file_summary', $content);
        $this->assertStringContainsString('/payments/courier-update/file-summary', $content);
        $this->assertStringContainsString('Calculated from selected file', $content);
        $this->assertStringContainsString('Sum of collected COD / amount in the file.', $content);
        $this->assertStringContainsString('Sum of courier charge in the file.', $content);
    }

    public function test_file_summary_endpoint_sums_collected_cod_and_courier_charge_without_persisting(): void
    {
        $before = CourierReceiptImport::query()->count();
        $csv = $this->royalCsv([
            ['RA-STEP-1', '1', '', '', '', '1000', '800', '250', '', '', '', 'DELIVERED'],
            ['RA-STEP-2', '2', '', '', '', '500', '200', '40', '', '', '', 'DELIVERED'],
            ['RA-STEP-3', '3', '', '', '', '900', '0', '60', '', '', '', 'RETURNED TO MERCHANT'],
        ]);

        $summary = $this->actingAs($this->makeAdmin())
            ->postJson(route('payments.courier.file-summary'), [
                'courier_service' => $this->royalService->uuid,
                'file' => $this->upload($csv, 'royal-step3.csv'),
            ])
            ->assertOk()
            ->json('data.file_summary');

        $this->assertSame(2, $summary['delivered_eligible_rows']);
        $this->assertSame('1000.00', $summary['cod_total']);
        $this->assertSame('290.00', $summary['delivery_charge_total']);
        $this->assertSame($before, CourierReceiptImport::query()->count());
    }

    public function test_file_summary_endpoint_reads_xlsx(): void
    {
        $matrix = [
            ['Waybill Number', 'Order Number', 'Customer Business', 'Customer Name', 'Customer Email', 'COD', 'Collected COD', 'Delivery Charge', 'Net Weight', 'Destination Warehouse', 'Description', 'Status'],
            ['RA-X-1', '1', '', '', '', '1000', '1000', '250', '', '', '', 'DELIVERED'],
            ['RA-X-2', '2', '', '', '', '400', '400', '50', '', '', '', 'DELIVERED'],
        ];
        $path = storage_path('app/testing/courier-file-summary-'.Str::lower(Str::random(8)).'.xlsx');

        try {
            app(SimpleXlsxWriter::class)->write($path, ['Invoice' => $matrix]);
            $upload = new UploadedFile(
                $path,
                'royal-step3.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                null,
                true
            );

            $summary = $this->actingAs($this->makeAdmin())
                ->postJson(route('payments.courier.file-summary'), [
                    'courier_service' => $this->royalService->uuid,
                    'file' => $upload,
                ])
                ->assertOk()
                ->json('data.file_summary');
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }

        $this->assertSame(2, $summary['delivered_eligible_rows']);
        $this->assertSame('1400.00', $summary['cod_total']);
        $this->assertSame('300.00', $summary['delivery_charge_total']);
    }

    public function test_file_without_amount_columns_leaves_step_three_totals_unavailable(): void
    {
        $parser = $this->app->make(RoyalExpressInvoiceParser::class);
        $builder = $this->app->make(CourierReceiptInvoiceFileSummaryBuilder::class);
        $summary = $builder->fromParsed($parser->parse($this->upload(
            "Waybill Number,Status\nRA1,DELIVERED\n",
            'royal-no-amounts.csv'
        )));

        $this->assertSame(1, $summary['delivered_eligible_rows']);
        $this->assertFalse($summary['cod_total_available']);
        $this->assertFalse($summary['delivery_charge_total_available']);
        $this->assertNull($summary['cod_total']);
        $this->assertNull($summary['delivery_charge_total']);
    }

    /**
     * @return array{0: CourierService, 1: CourierService, 2: CourierService}
     */
    private function seedCourierServices(): array
    {
        $services = [];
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

            $services[] = CourierService::query()->firstOrCreate(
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
        }

        return [$services[0], $services[1], $services[2]];
    }

    /**
     * @param  list<list<string>>  $rows
     */
    private function royalCsv(array $rows): string
    {
        $headers = [
            'Waybill Number',
            'Order Number',
            'Customer Business',
            'Customer Name',
            'Customer Email',
            'COD',
            'Collected COD',
            'Delivery Charge',
            'Net Weight',
            'Destination Warehouse',
            'Description',
            'Status',
        ];

        return $this->toCsv($headers, $rows);
    }

    /**
     * @param  list<list<string>>  $rows
     */
    private function transCsv(array $rows): string
    {
        $headers = [
            'Order Date',
            'Waybill ID',
            'Order No',
            'Invoice No',
            'VAT Percentage',
            'Commission Percentage',
            'Collected COD',
            'Delivery Charge',
            'Total Commission',
            'Payable',
            'Weight',
            'Order Status',
        ];

        return $this->toCsv($headers, $rows);
    }

    /**
     * @param  list<list<string>>  $rows
     */
    private function fardarCsv(array $rows): string
    {
        $headers = [
            'Waybill ID',
            'Order ID',
            'Weight (kg)',
            'Client',
            'Order Date',
            'Last Scan Date',
            'Parcel Descp',
            'Delivered By',
            'Delivery Status',
            'Amount',
            'Delivery Fee',
            'COD Commission',
            'Return Fee',
        ];

        return $this->toCsv($headers, $rows);
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<string>>  $rows
     */
    private function toCsv(array $headers, array $rows): string
    {
        $lines = [implode(',', $headers)];
        foreach ($rows as $row) {
            $lines[] = implode(',', array_map(
                static fn (string $value): string => str_contains($value, ',') || str_contains($value, '"')
                    ? '"'.str_replace('"', '""', $value).'"'
                    : $value,
                $row
            ));
        }

        return implode("\n", $lines)."\n";
    }

    private function upload(string $csv, string $filename): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($filename, $csv);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function allowPermissions(array $permissions): void
    {
        $this->allowedPermissions = $permissions;

        $permissionService = Mockery::mock(PermissionService::class);
        $permissionService->shouldReceive('hasPermission')
            ->andReturnUsing(fn ($user, string $permission): bool => in_array($permission, $this->allowedPermissions, true));
        $permissionService->shouldReceive('hasAnyPermission')
            ->andReturnUsing(fn ($user, array $permissions): bool => collect($permissions)->intersect($this->allowedPermissions)->isNotEmpty());
        $permissionService->shouldReceive('hasAllPermissions')
            ->andReturnUsing(fn ($user, array $permissions): bool => collect($permissions)->diff($this->allowedPermissions)->isEmpty());

        $this->app->instance(PermissionService::class, $permissionService);
    }

    private function makeAdmin(): User
    {
        return User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => null,
            'email' => 'admin-courier-file-summary-'.Str::uuid().'@feeder.local',
            'phone' => '071'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);
    }
}
