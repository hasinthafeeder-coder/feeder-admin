<?php

namespace Tests\Feature\Payment;

use Feeder\Core\Enums\CompanyStatus;
use Feeder\Core\Enums\CourierReceiptImportRowMatchResult;
use Feeder\Core\Enums\OrderSource;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\ShipmentStatus;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\Country;
use Feeder\Core\Models\Courier;
use Feeder\Core\Models\CourierCity;
use Feeder\Core\Models\CourierService;
use Feeder\Core\Models\Customer;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\Portal;
use Feeder\Core\Models\Shipment;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Courier\ReceiptImport\CourierReceiptImportMatcher;
use Feeder\Core\Services\Courier\ReceiptImport\CourierReceiptImportReconciler;
use Feeder\Core\Services\Courier\ReceiptImport\CourierReceiptInvoiceParserResolver;
use Feeder\Core\Services\Courier\ReceiptImport\RoyalExpressInvoiceParser;
use Feeder\Core\Services\Courier\ReceiptImport\TransExpressInvoiceParser;
use Feeder\Core\Services\UuidService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

class TransExpressInvoiceParserTest extends TestCase
{
    use UsesMysqlTestDatabase;

    private ?CourierService $transExpressService = null;

    private ?CourierService $otherService = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpMysqlTestDatabase();
        config(['cache.default' => 'array']);
        [$this->transExpressService, $this->otherService] = $this->seedCourierServices();
    }

    protected function tearDown(): void
    {
        $this->tearDownMysqlTestDatabase();

        parent::tearDown();
    }

    public function test_resolver_registers_transexpress_native_parser_for_transexpress_code(): void
    {
        $resolver = $this->app->make(CourierReceiptInvoiceParserResolver::class);
        $parser = $resolver->forCourierCode('TRANSEXPRESS');

        $this->assertInstanceOf(TransExpressInvoiceParser::class, $parser);
        $this->assertSame(TransExpressInvoiceParser::FORMAT_ID, $parser->formatId());
        $this->assertSame(
            TransExpressInvoiceParser::FORMAT_ID,
            $resolver->forCourierService($this->transExpressService)->formatId()
        );
    }

    public function test_parses_transexpress_column_format_and_ignores_financial_columns(): void
    {
        $parser = $this->app->make(TransExpressInvoiceParser::class);
        $csv = $this->transExpressCsv([
            ['2026-10-05 11:31:49', 'BG440118', '1214011', 'TRA-26-10-637805', '0', '0', '1500', '250', '100', '1150', '1.2', 'Delivered'],
            ['2026-10-05 10:00:00', 'BG440119', '1214012', 'TRA-26-10-637806', '0', '0', '0', '250', '50', '-250', '1.0', 'Returned'],
        ]);

        $parsed = $parser->parse($this->upload($csv));

        $this->assertFalse($parsed['file_has_cod_amounts']);
        $this->assertFalse($parsed['file_has_delivery_charges']);
        $this->assertCount(2, $parsed['rows']);

        $delivered = $parsed['rows'][0];
        $this->assertSame('BG440118', $delivered['tracking_number']);
        $this->assertSame('', $delivered['order_number']);
        $this->assertNull($delivered['collected_cod']);
        $this->assertNull($delivered['delivery_charge']);
        $this->assertTrue($delivered['eligible_for_matching']);
        $this->assertSame('DELIVERED', $this->normalizeStatus($delivered['invoice_status']));

        $returned = $parsed['rows'][1];
        $this->assertSame('BG440119', $returned['tracking_number']);
        $this->assertTrue($returned['eligible_for_matching']);
        $this->assertFalse($returned['status_ambiguous']);
        $this->assertSame('RETURNED', $returned['report_outcome']);
        $this->assertNull($returned['skip_reason']);
    }

    public function test_normalizes_delivered_status_case_and_whitespace(): void
    {
        $parser = $this->app->make(TransExpressInvoiceParser::class);
        $csv = $this->transExpressCsv([
            ['2026-10-05 11:31:49', 'BG440118', '1214011', 'TRA-1', '', '', '', '', '', '', '', '  delivered '],
            ['2026-10-05 11:32:00', 'BG440119', '1214012', 'TRA-2', '', '', '', '', '', '', '', 'DeLiVeReD'],
        ]);

        $parsed = $parser->parse($this->upload($csv));

        $this->assertTrue($parsed['rows'][0]['eligible_for_matching']);
        $this->assertTrue($parsed['rows'][1]['eligible_for_matching']);
    }

    public function test_non_delivered_rows_stay_eligible_and_are_matched_as_returns(): void
    {
        $parser = $this->app->make(TransExpressInvoiceParser::class);
        $matcher = $this->app->make(CourierReceiptImportMatcher::class);
        $reconciler = $this->app->make(CourierReceiptImportReconciler::class);

        $this->seedDispatchedShipment('BG440118', $this->transExpressService, 'ORD-KEEP');
        $returnedOrder = $this->seedDispatchedShipment('BG440119', $this->transExpressService, 'ORD-RET');

        $parsed = $parser->parse($this->upload($this->transExpressCsv([
            ['2026-10-05 11:31:49', 'BG440118', '1214011', 'TRA-1', '', '', '', '', '', '', '', 'Delivered'],
            ['2026-10-05 10:00:00', 'BG440119', '1214012', 'TRA-2', '', '', '', '', '', '', '', 'Returned'],
        ])));

        $matched = $matcher->matchRows($this->transExpressService, $parsed['rows']);
        $this->assertSame(CourierReceiptImportRowMatchResult::MATCHED, $matched[0]['match_result']);
        $this->assertSame('DELIVERED', $matched[0]['report_outcome']);
        $this->assertSame(CourierReceiptImportRowMatchResult::MATCHED, $matched[1]['match_result']);
        $this->assertSame('RETURNED', $matched[1]['report_outcome']);
        $this->assertSame((int) $returnedOrder->id, (int) $matched[1]['matched_order_id']);

        $summary = $reconciler->reconcile(
            $matched,
            2,
            '0.00',
            '0.00',
            '0.00',
            false,
            false
        );

        $this->assertSame(2, $summary['matched_count']);
        $this->assertSame(0, $summary['skipped_count']);
        $this->assertTrue($summary['order_count_matches']);
        $this->assertNotContains('order_count_mismatch', $summary['reconciliation_notes']['confirmation_blocked_reasons']);
    }

    public function test_missing_waybill_id_or_order_status_headers_raise_validation_error(): void
    {
        $parser = $this->app->make(TransExpressInvoiceParser::class);

        try {
            $parser->parse($this->upload(
                "Order No,Order Status\n1214011,Delivered\n"
            ));
            $this->fail('Expected ValidationException for missing Waybill ID header.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('Waybill ID', $exception->errors()['file'][0]);
        }

        try {
            $parser->parse($this->upload(
                "Waybill ID,Order No\nBG440118,1214011\n"
            ));
            $this->fail('Expected ValidationException for missing Order Status header.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('Order Status', $exception->errors()['file'][0]);
        }
    }

    public function test_blank_rows_are_ignored_and_duplicate_waybills_are_flagged(): void
    {
        $parser = $this->app->make(TransExpressInvoiceParser::class);
        $matcher = $this->app->make(CourierReceiptImportMatcher::class);

        $csv = $this->transExpressCsv([
            ['', '', '', '', '', '', '', '', '', '', '', ''],
            ['2026-10-05 11:31:49', 'BG440118', '1214011', 'TRA-1', '', '', '', '', '', '', '', 'Delivered'],
            ['', '', '', '', '', '', '', '', '', '', '', ''],
            ['2026-10-05 11:32:00', 'BG440118', '9999999', 'TRA-2', '', '', '', '', '', '', '', 'Delivered'],
        ]);

        $parsed = $parser->parse($this->upload($csv));
        $this->assertCount(2, $parsed['rows']);
        $this->assertTrue($parsed['rows'][0]['eligible_for_matching']);
        $this->assertTrue($parsed['rows'][1]['eligible_for_matching']);

        $matched = $matcher->matchRows($this->transExpressService, $parsed['rows']);
        $this->assertSame(CourierReceiptImportRowMatchResult::UNMATCHED, $matched[0]['match_result']);
        $this->assertSame(CourierReceiptImportRowMatchResult::DUPLICATE, $matched[1]['match_result']);
    }

    public function test_matching_uses_waybill_id_only_never_order_no_or_invoice_no(): void
    {
        $parser = $this->app->make(TransExpressInvoiceParser::class);
        $matcher = $this->app->make(CourierReceiptImportMatcher::class);

        // Shipment tracking differs from invoice Order No; Feeder order_number matches invoice Order No.
        $this->seedDispatchedShipment('BG440118', $this->transExpressService, '1214011');

        $parsed = $parser->parse($this->upload($this->transExpressCsv([
            ['2026-10-05 11:31:49', 'WRONG-WAYBILL', '1214011', 'TRA-26-10-637805', '', '', '', '', '', '', '', 'Delivered'],
        ])));

        $this->assertSame('', $parsed['rows'][0]['order_number']);

        $matched = $matcher->matchRows($this->transExpressService, $parsed['rows']);
        $this->assertSame(CourierReceiptImportRowMatchResult::UNMATCHED, $matched[0]['match_result']);
        $this->assertNull($matched[0]['matched_order_id']);
    }

    public function test_existing_matching_and_status_transition_safeguards_remain_intact(): void
    {
        $matcher = $this->app->make(CourierReceiptImportMatcher::class);
        $parser = $this->app->make(TransExpressInvoiceParser::class);

        $this->seedDispatchedShipment('TX-MATCH', $this->transExpressService, 'ORD-MATCH');
        $this->seedOrderShipment('TX-DONE', $this->transExpressService, 'ORD-DONE', OrderStatus::DELIVERED);
        $this->seedOrderShipment('TX-PACK', $this->transExpressService, 'ORD-PACK', OrderStatus::PACKING);
        $this->seedDispatchedShipment('TX-OTHER', $this->otherService, 'ORD-OTHER');

        $parsed = $parser->parse($this->upload($this->transExpressCsv([
            ['2026-10-05 11:31:49', 'TX-MATCH', '1', 'INV-1', '', '', '', '', '', '', '', 'Delivered'],
            ['2026-10-05 11:32:00', 'TX-DONE', '2', 'INV-2', '', '', '', '', '', '', '', 'Delivered'],
            ['2026-10-05 11:33:00', 'TX-PACK', '3', 'INV-3', '', '', '', '', '', '', '', 'Delivered'],
            ['2026-10-05 11:34:00', 'TX-OTHER', '4', 'INV-4', '', '', '', '', '', '', '', 'Delivered'],
            ['2026-10-05 11:35:00', 'TX-MISSING', '5', 'INV-5', '', '', '', '', '', '', '', 'Delivered'],
            ['2026-10-05 11:36:00', 'TX-MATCH', '6', 'INV-6', '', '', '', '', '', '', '', 'Delivered'],
        ])));

        $matched = $matcher->matchRows($this->transExpressService, $parsed['rows']);

        $this->assertSame(CourierReceiptImportRowMatchResult::MATCHED, $matched[0]['match_result']);
        $this->assertSame(CourierReceiptImportRowMatchResult::PREVIOUSLY_PROCESSED, $matched[1]['match_result']);
        $this->assertSame(CourierReceiptImportRowMatchResult::INVALID, $matched[2]['match_result']);
        $this->assertStringContainsString('DISPATCHED', (string) $matched[2]['message']);
        $this->assertSame(CourierReceiptImportRowMatchResult::SERVICE_MISMATCH, $matched[3]['match_result']);
        $this->assertSame(CourierReceiptImportRowMatchResult::UNMATCHED, $matched[4]['match_result']);
        $this->assertSame(CourierReceiptImportRowMatchResult::DUPLICATE, $matched[5]['match_result']);
    }

    public function test_header_whitespace_and_case_differences_are_tolerated(): void
    {
        $parser = $this->app->make(TransExpressInvoiceParser::class);
        $csv = "  Waybill ID  , Order No ,  Order Status \nBG440118,1214011,Delivered\n";

        $parsed = $parser->parse($this->upload($csv));
        $this->assertCount(1, $parsed['rows']);
        $this->assertTrue($parsed['rows'][0]['eligible_for_matching']);
    }

    public function test_royal_express_parser_registration_and_behavior_remain_unchanged(): void
    {
        $resolver = $this->app->make(CourierReceiptInvoiceParserResolver::class);
        $royalParser = $resolver->forCourierCode('ROYAL');

        $this->assertInstanceOf(RoyalExpressInvoiceParser::class, $royalParser);
        $this->assertSame(RoyalExpressInvoiceParser::FORMAT_ID, $royalParser->formatId());

        $csv = "Waybill Number,Order Number,Status\nRA05351900,1193770,DELIVERED\n";
        $parsed = $royalParser->parse($this->upload($csv, 'royal-express.csv'));

        $this->assertSame('RA05351900', $parsed['rows'][0]['tracking_number']);
        $this->assertSame('', $parsed['rows'][0]['order_number']);
        $this->assertTrue($parsed['rows'][0]['eligible_for_matching']);
        $this->assertFalse($parsed['file_has_cod_amounts']);
    }

    /**
     * @return array{0: CourierService, 1: CourierService}
     */
    private function seedCourierServices(): array
    {
        $transExpress = Courier::query()->firstOrCreate(
            ['code' => 'TRANSEXPRESS'],
            ['name' => 'TransExpress', 'is_active' => true]
        );
        $transExpress->forceFill(['name' => 'TransExpress', 'is_active' => true])->save();

        $transExpressService = CourierService::query()->firstOrCreate(
            ['courier_id' => $transExpress->id, 'code' => 'STANDARD'],
            [
                'name' => 'Standard Delivery',
                'external_service_id' => 'tx-standard',
                'is_active' => true,
            ]
        );
        $transExpressService->forceFill(['is_active' => true])->save();

        $other = Courier::query()->firstOrCreate(
            ['code' => 'ROYAL'],
            ['name' => 'Royal Express', 'is_active' => true]
        );
        $other->forceFill(['is_active' => true])->save();

        $otherService = CourierService::query()->firstOrCreate(
            ['courier_id' => $other->id, 'code' => 'STANDARD'],
            [
                'name' => 'Standard Delivery',
                'external_service_id' => 'royal-standard',
                'is_active' => true,
            ]
        );
        $otherService->forceFill(['is_active' => true])->save();

        return [$transExpressService->fresh('courier'), $otherService->fresh('courier')];
    }

    private function seedDispatchedShipment(string $tracking, CourierService $service, string $orderNumber): Order
    {
        return $this->seedOrderShipment($tracking, $service, $orderNumber, OrderStatus::DISPATCHED);
    }

    private function seedOrderShipment(
        string $tracking,
        CourierService $service,
        string $orderNumber,
        OrderStatus $status,
    ): Order {
        $market = Market::query()->where('code', 'lk')->first()
            ?? Market::query()->orderBy('id')->firstOrFail();

        $supplierPortal = Portal::query()->firstOrCreate(
            ['code' => PortalCode::SUPPLIER->value],
            [
                'uuid' => UuidService::generate(),
                'name' => 'Supplier Portal',
                'subdomain' => 'supplier',
                'description' => 'Supplier Portal',
                'is_active' => true,
            ]
        );
        $resellerPortal = Portal::query()->firstOrCreate(
            ['code' => PortalCode::RESELLER->value],
            [
                'uuid' => UuidService::generate(),
                'name' => 'Reseller Portal',
                'subdomain' => 'reseller',
                'description' => 'Reseller Portal',
                'is_active' => true,
            ]
        );

        $supplierCompany = Company::query()->create([
            'uuid' => UuidService::generate(),
            'portal_id' => $supplierPortal->id,
            'name' => 'TX Parser Supplier '.Str::lower(Str::random(4)),
            'email' => 'tx-parser-supplier-co-'.Str::uuid().'@feeder.local',
            'phone' => '076'.random_int(100000, 999999),
            'registration_number' => 'TXS-'.Str::random(6),
            'status' => CompanyStatus::ACTIVE->value,
            'operation_market_id' => $market->id,
        ]);

        $resellerCompany = Company::query()->create([
            'uuid' => UuidService::generate(),
            'portal_id' => $resellerPortal->id,
            'name' => 'TX Parser Reseller '.Str::lower(Str::random(4)),
            'email' => 'tx-parser-reseller-co-'.Str::uuid().'@feeder.local',
            'phone' => '077'.random_int(100000, 999999),
            'registration_number' => 'TXR-'.Str::random(6),
            'status' => CompanyStatus::ACTIVE->value,
        ]);

        $supplier = User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => $supplierCompany->id,
            'email' => 'tx-parser-supplier-'.Str::uuid().'@feeder.local',
            'phone' => '071'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::OWNER->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);
        $supplierCompany->forceFill(['owner_user_id' => $supplier->id])->save();

        $reseller = User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => $resellerCompany->id,
            'email' => 'tx-parser-reseller-'.Str::uuid().'@feeder.local',
            'phone' => '072'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::OWNER->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);
        $resellerCompany->forceFill(['owner_user_id' => $reseller->id])->save();

        $country = Country::query()->where('iso_code', 'LK')->first()
            ?? Country::query()->orderBy('id')->firstOrFail();

        $customer = Customer::query()->create([
            'uuid' => UuidService::generate(),
            'display_name' => 'TX Parser Customer',
            'primary_country_id' => $country->id,
            'is_banned' => false,
        ]);

        $order = Order::query()->create([
            'uuid' => (string) Str::uuid(),
            'order_number' => $orderNumber,
            'source' => OrderSource::MANUAL,
            'status' => $status,
            'market_id' => $market->id,
            'currency_id' => $market->currency_id,
            'market_code_snapshot' => $market->code,
            'currency_code_snapshot' => 'LKR',
            'reseller_id' => $reseller->id,
            'reseller_company_id' => $resellerCompany->id,
            'supplier_id' => $supplier->id,
            'customer_id' => $customer->id,
            'customer_name_snapshot' => 'TX Parser Customer',
            'primary_phone_snapshot' => '070'.random_int(1000000, 9999999),
            'primary_phone_country_id' => $country->id,
            'items_subtotal' => 100,
            'discount_amount' => 0,
            'courier_fee_amount' => 0,
            'customer_payable_amount' => 100,
            'total_weight' => 0.5,
            'created_by' => $reseller->id,
            'updated_by' => $reseller->id,
        ]);

        $city = CourierCity::query()
            ->where('courier_id', $service->courier_id)
            ->orderBy('id')
            ->first();

        if ($city === null) {
            $city = CourierCity::query()->create([
                'courier_id' => $service->courier_id,
                'external_id' => 'tx-parser-city-'.$service->id,
                'name' => 'TX Parser City',
                'city_name' => 'Colombo',
                'is_active' => true,
            ]);
        }

        Shipment::query()->create([
            'uuid' => (string) Str::uuid(),
            'order_id' => $order->id,
            'supplier_id' => $supplier->id,
            'courier_id' => $service->courier_id,
            'courier_service_id' => $service->id,
            'courier_city_id' => $city->id,
            'tracking_number' => $tracking,
            'status' => ShipmentStatus::BOOKED,
            'weight_snapshot' => 0.5,
            'courier_fee_snapshot' => 0,
            'currency_id' => $market->currency_id,
        ]);

        return $order;
    }

    /**
     * @param  list<list<string>>  $rows
     */
    private function transExpressCsv(array $rows): string
    {
        $header = 'Order Date,Waybill ID,Order No,Invoice No,VAT Percentage,Commission Percentage,Collected COD,Delivery Charge,Total Commission,Payable,Weight,Order Status';
        $lines = [$header];
        foreach ($rows as $row) {
            $lines[] = implode(',', array_map(
                static fn (string $value): string => str_contains($value, ',') ? '"'.$value.'"' : $value,
                $row
            ));
        }

        return implode("\n", $lines)."\n";
    }

    private function upload(string $csv, string $name = 'transexpress.csv'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $csv);
    }

    private function normalizeStatus(string $status): string
    {
        return strtoupper(trim(preg_replace('/\s+/', ' ', $status) ?? $status));
    }
}
