<?php

namespace Tests\Feature\Payment;

use App\Models\User;
use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Enums\CourierReceiptImportRowMatchResult;
use Feeder\Core\Enums\CourierReceiptImportStatus;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Enums\ShipmentStatus;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Exceptions\SupplierFulfillmentException;
use Feeder\Core\Models\Courier;
use Feeder\Core\Models\CourierReceiptImport;
use Feeder\Core\Models\CourierReceiptImportRow;
use Feeder\Core\Models\CourierRemittanceApplication;
use Feeder\Core\Models\CourierService;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\OrderStatusHistory;
use Feeder\Core\Models\Shipment;
use Feeder\Core\Services\Courier\ReceiptImport\CourierReceiptImportService;
use Feeder\Core\Services\Courier\ReceiptImport\CourierReportOutcomeClassifier;
use Feeder\Core\Services\Order\SupplierReturnScanService;
use Feeder\Core\Services\Settlement\ResellerDebtObligationService;
use Feeder\Core\Services\Settlement\ResellerSettlementDailyBatchProcessor;
use Feeder\Core\Services\Settlement\ResellerSettlementGenerationService;
use Feeder\Core\Services\Settlement\ResellerSettlementTransferFeeSettingsService;
use Feeder\Core\Services\Settlement\SupplierSettlementDailyBatchProcessor;
use Feeder\Core\Services\Settlement\SupplierSettlementGenerationService;
use Feeder\Core\Services\UuidService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Mockery;
use PDO;
use Tests\TestCase;

/**
 * Isolated courier remittance persistence.
 *
 * Never opens the shared dropshipping database and never runs migrations.
 */
class CourierRemittancePersistenceTest extends TestCase
{
    private const ISOLATED_MYSQL_DATABASE = 'dropshipping_courier_remittance_test';

    /** @var list<string> */
    private array $allowedPermissions = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (extension_loaded('pdo_sqlite')) {
            config([
                'database.default' => 'sqlite',
                'database.connections.sqlite.database' => ':memory:',
                'database.connections.sqlite.prefix' => '',
                'database.connections.sqlite.foreign_key_constraints' => false,
            ]);
            DB::purge('sqlite');
            DB::reconnect('sqlite');
        } else {
            $this->ensureIsolatedMysqlDatabaseExists();
            config([
                'database.default' => 'mysql',
                'database.connections.mysql.url' => null,
                'database.connections.mysql.host' => env('DB_HOST', '127.0.0.1'),
                'database.connections.mysql.port' => env('DB_PORT', '3306'),
                'database.connections.mysql.database' => self::ISOLATED_MYSQL_DATABASE,
                'database.connections.mysql.username' => env('DB_USERNAME', 'root'),
                'database.connections.mysql.password' => env('DB_PASSWORD', 'admin'),
            ]);
            DB::purge('mysql');
            DB::reconnect('mysql');
        }

        $default = (string) config('database.default');
        $database = (string) config("database.connections.{$default}.database");
        $this->assertNotSame('dropshipping', $database);
        $this->assertNotSame('dropshipping', (string) DB::connection()->getDatabaseName());

        Storage::fake('local');
        config(['cache.default' => 'array']);
        $this->createSchema();
        $this->allowPermissions(['orders.view', 'orders.bulk-delivery-update']);
    }

    public function test_isolated_database_is_not_dropshipping(): void
    {
        $this->assertNotSame('dropshipping', (string) DB::connection()->getDatabaseName());
    }

    public function test_supported_formats_persist_only_amounts_the_file_provides(): void
    {
        $royal = $this->seedService('ROYAL', 'Royal Express');
        $trans = $this->seedService('TRANSEXPRESS', 'TransExpress');
        $fardar = $this->seedService('FARDAR', 'Fardar');

        $royalOrder = $this->seedOrder($royal, 'RA-REM-1', OrderStatus::DISPATCHED, 'LKR');
        $transOrder = $this->seedOrder($trans, 'BG-REM-1', OrderStatus::DISPATCHED, 'LKR');
        $fardarOrder = $this->seedOrder($fardar, 'API-REM-1', OrderStatus::DISPATCHED, 'LKR');

        $royalImport = $this->preview($royal, implode("\n", [
            'Waybill Number,Order Number,COD,Collected COD,Delivery Charge,Currency,Business Date,Status',
            'RA-REM-1,999,9999,1000,250,LKR,2026-10-21,DELIVERED',
            'RA-BLANK,998,50,,,, ,DELIVERED',
        ]), 2);

        $royalRow = $this->row($royalImport, 2);
        $this->assertSame('1000.00', (string) $royalRow->gross_remittance_amount);
        $this->assertSame('250.00', (string) $royalRow->courier_charge_amount);
        $this->assertSame('750.00', (string) $royalRow->net_remittance_amount);
        $this->assertSame('LKR', $royalRow->remittance_currency);
        $this->assertSame('2026-10-21', $royalRow->remittance_business_date?->toDateString());
        $this->assertSame(CourierReceiptImportRowMatchResult::MATCHED, $royalRow->match_result);
        $this->assertNull($royalRow->collected_cod);
        $this->assertNull($royalRow->delivery_charge);

        $blank = $this->row($royalImport, 3);
        $this->assertNull($blank->gross_remittance_amount);
        $this->assertNull($blank->courier_charge_amount);
        $this->assertNull($blank->net_remittance_amount);
        $this->assertNull($blank->remittance_currency);
        $this->assertNull($blank->remittance_business_date);
        $this->assertSame(OrderStatus::DISPATCHED, $royalOrder->fresh()->status);

        $transImport = $this->preview($trans, implode("\n", [
            'Order Date,Waybill ID,Order No,Collected COD,Delivery Charge,Total Commission,Payable,Order Status',
            '2026-10-05 11:31:49,BG-REM-1,121,1500,250,100,1150,Delivered',
        ]), 1);
        $transRow = $this->row($transImport, 2);
        $this->assertSame('1500.00', (string) $transRow->gross_remittance_amount);
        $this->assertSame('250.00', (string) $transRow->courier_charge_amount);
        $this->assertSame('1150.00', (string) $transRow->net_remittance_amount);
        $this->assertNull($transRow->remittance_business_date);
        $this->assertSame('2026-10-05 11:31:49', $transRow->remittance_provided_fields['source_order_date']['raw'] ?? null);
        $this->assertSame(OrderStatus::DISPATCHED, $transOrder->fresh()->status);

        $fardarImport = $this->preview($fardar, implode("\n", [
            'Waybill ID,Order ID,Order Date,Last Scan Date,Delivery Status,Amount,Delivery Fee,COD Commission,Return Fee',
            'API-REM-1,939,2026-08-21 16:51:56,2026-08-29 08:39:28,Delivered,1440,425.00,50,10',
        ]), 1);
        $fardarRow = $this->row($fardarImport, 2);
        $this->assertSame('1440.00', (string) $fardarRow->gross_remittance_amount);
        $this->assertSame('425.00', (string) $fardarRow->courier_charge_amount);
        $this->assertSame('1015.00', (string) $fardarRow->net_remittance_amount);
        $this->assertNull($fardarRow->remittance_business_date);
        $this->assertSame('50', $fardarRow->remittance_provided_fields['cod_commission']['raw'] ?? null);
        $this->assertSame('10', $fardarRow->remittance_provided_fields['return_fee']['raw'] ?? null);
        $this->assertSame(OrderStatus::DISPATCHED, $fardarOrder->fresh()->status);
    }

    public function test_validation_failures_are_persisted_or_rejected_without_discarding_rows(): void
    {
        $service = $this->seedService('ROYAL', 'Royal Express');
        $this->seedOrder($service, 'RA-BAD-1', OrderStatus::DISPATCHED, 'LKR');

        try {
            $this->preview($service, "Order Number,Status\n1,DELIVERED\n", 1);
            $this->fail('Malformed headers were accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('file', $exception->errors());
        }
        $this->assertSame(0, CourierReceiptImport::query()->count());

        try {
            $this->preview($service, 'not-a-csv', 1, 'notes.txt');
            $this->fail('Unsupported file type was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('file', $exception->errors());
        }
        $this->assertSame(0, CourierReceiptImport::query()->count());

        $import = $this->preview($service, implode("\n", [
            'Waybill Number,Collected COD,Delivery Charge,Currency,Business Date,Status',
            'RA-BAD-1,abc,10,LKR,2026-10-21,DELIVERED',
            'RA-BAD-1,10,10,RUPEES,2026-10-21,DELIVERED',
            'RA-BAD-1,10,10,LKR,21/10/2026,DELIVERED',
            ',10,10,LKR,2026-10-21,DELIVERED',
            'RA-GONE,10,,LKR,2026-10-21,DELIVERED',
        ]), 5);

        $this->assertSame(5, $import->rows()->count());
        $messages = $import->rows()->orderBy('row_number')->pluck('message')->all();
        $this->assertStringContainsString('Invalid remittance amount', (string) $messages[0]);
        $this->assertStringContainsString('Invalid remittance currency', (string) $messages[1]);
        $this->assertStringContainsString('Invalid remittance business date', (string) $messages[2]);
        $this->assertStringContainsString('Tracking number is required', (string) $messages[3]);
        $this->assertSame(CourierReceiptImportRowMatchResult::UNMATCHED, $import->rows()->orderBy('row_number')->skip(4)->first()?->match_result);
        $this->assertSame(4, $import->invalid_count);
        $this->assertSame(1, $import->unmatched_count);
        $this->assertSame(OrderStatus::DISPATCHED, Order::query()->first()?->status);
    }

    public function test_ambiguous_duplicate_and_currency_boundaries(): void
    {
        $service = $this->seedService('ROYAL', 'Royal Express');
        $other = $this->seedService('FARDAR', 'Fardar');
        $lkr = $this->seedOrder($service, 'RA-LKR', OrderStatus::DISPATCHED, 'LKR');
        $myr = $this->seedOrder($service, 'RA-MYR', OrderStatus::DISPATCHED, 'MYR');
        $this->seedOrder($service, 'RA-AMB', OrderStatus::DISPATCHED, 'LKR');
        $this->seedOrder($service, 'RA-AMB', OrderStatus::DISPATCHED, 'LKR');
        $this->seedOrder($other, 'RA-OTHER', OrderStatus::DISPATCHED, 'MYR');

        $import = $this->preview($service, implode("\n", [
            'Waybill Number,Collected COD,Delivery Charge,Currency,Status',
            'RA-LKR,1000,250,LKR,DELIVERED',
            'RA-LKR,1000,250,LKR,DELIVERED',
            'RA-MYR,80,5,MYR,DELIVERED',
            'RA-AMB,10,1,LKR,DELIVERED',
            'RA-OTHER,70,4,MYR,DELIVERED',
            'RA-NONE,15,1,LKR,DELIVERED',
        ]), 6);

        $results = $import->rows()->orderBy('row_number')->pluck('match_result')->map(
            static fn ($result) => $result instanceof CourierReceiptImportRowMatchResult ? $result->value : (string) $result
        )->all();

        $this->assertSame([
            CourierReceiptImportRowMatchResult::MATCHED->value,
            CourierReceiptImportRowMatchResult::DUPLICATE->value,
            CourierReceiptImportRowMatchResult::MATCHED->value,
            CourierReceiptImportRowMatchResult::AMBIGUOUS->value,
            CourierReceiptImportRowMatchResult::SERVICE_MISMATCH->value,
            CourierReceiptImportRowMatchResult::UNMATCHED->value,
        ], $results);

        $totals = $import->reconciliation_notes['remittance_totals_by_currency']['by_currency'] ?? [];
        $this->assertSame('750.00', $totals['LKR']['net'] ?? null);
        $this->assertSame('75.00', $totals['MYR']['net'] ?? null);
        $this->assertNotSame($totals['LKR']['net'], $totals['MYR']['net']);
        $this->assertArrayNotHasKey('combined', $totals);
        $this->assertSame('LKR', $lkr->fresh()->currency_code_snapshot);
        $this->assertSame('MYR', $myr->fresh()->currency_code_snapshot);
        $this->assertSame(OrderStatus::DISPATCHED, $lkr->fresh()->status);
        $this->assertSame(OrderStatus::DISPATCHED, $myr->fresh()->status);
    }

    public function test_blocked_import_cannot_apply_any_row_and_leaves_settlements_unchanged(): void
    {
        $service = $this->seedService('ROYAL', 'Royal Express');
        $eligible = $this->seedOrder($service, 'RA-APPLY', OrderStatus::DISPATCHED, 'LKR');
        $pending = $this->seedOrder($service, 'RA-PEND', OrderStatus::PENDING, 'MYR');
        $returned = $this->seedOrder($service, 'RA-RET', OrderStatus::DISPATCHED, 'LKR');
        $returned->update(['status' => OrderStatus::RETURNED]);

        $this->seedSettlementFixtures();

        $import = $this->preview($service, implode("\n", [
            'Waybill Number,Collected COD,Delivery Charge,Currency,Business Date,Status',
            'RA-APPLY,1000,250,LKR,2026-10-21,DELIVERED',
            'RA-PEND,40,5,MYR,2026-10-21,DELIVERED',
            'RA-RET,10,1,LKR,2026-10-21,DELIVERED',
            'RA-APPLY,9999,1,MYR,2026-11-01,DELIVERED',
        ]), 4);

        $admin = $this->makeAdmin();
        $layer = app(CourierReceiptImportService::class);

        try {
            $layer->applyRow($admin, $import, 2);
            $this->fail('A blocked import must not apply an individual delivered row.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('Individual rows cannot be applied', $exception->errors()['import'][0]);
        }

        try {
            $layer->confirm($admin, $import->fresh());
            $this->fail('A blocked import must not confirm.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors()['import'][0] ?? null);
        }

        $this->assertSame(OrderStatus::DISPATCHED, $eligible->fresh()->status);
        $this->assertNull($eligible->fresh()->delivered_at);
        $this->assertSame(OrderStatus::PENDING, $pending->fresh()->status);
        $this->assertSame(OrderStatus::RETURNED, $returned->fresh()->status);
        $this->assertSame(CourierReceiptImportStatus::PREVIEWED, $import->fresh()->status);
        $this->assertSame(0, CourierRemittanceApplication::query()->count());
        $this->assertSame(0, OrderStatusHistory::query()->count());
        $this->assertSettlementFixturesUnchanged();
        $this->assertSame(0, DB::table('reseller_earning_obligations')->count());
        $this->assertSame('LKR', $eligible->fresh()->currency_code_snapshot);
    }

    public function test_confirm_after_apply_does_not_deliver_twice_and_http_filters_require_permission(): void
    {
        $service = $this->seedService('TRANSEXPRESS', 'TransExpress');
        $order = $this->seedOrder($service, 'BG-HTTP', OrderStatus::DISPATCHED, 'MYR');
        $import = $this->preview($service, implode("\n", [
            'Waybill ID,Order Status,Collected COD,Delivery Charge,Payable,Currency',
            'BG-HTTP,Delivered,80,5,75,MYR',
        ]), 1, 'remittance.csv', '80.00', '5.00', '75.00');

        $admin = $this->makeAdmin();
        $this->actingAs($admin);

        $this->postJson(route('payments.courier.imports.apply', [
            'import' => $import,
            'rowNumber' => 2,
        ]))->assertStatus(422);

        $this->assertSame(OrderStatus::DISPATCHED, $order->fresh()->status);
        $this->assertSame(0, CourierRemittanceApplication::query()->count());

        $confirmed = app(CourierReceiptImportService::class)->confirm($admin, $import->fresh());
        $this->assertSame(CourierReceiptImportStatus::CONFIRMED->value, $confirmed['import']['status']);
        $this->assertSame(OrderStatus::DELIVERED, $order->fresh()->status);
        $this->assertSame(1, OrderStatusHistory::query()->where('order_id', $order->id)->count());
        $this->assertSame(1, CourierRemittanceApplication::query()->count());
        $this->assertSame('75.00', (string) CourierRemittanceApplication::query()->value('net_remittance_amount'));
        $this->assertSame('MYR', CourierRemittanceApplication::query()->value('currency_code'));
        $this->assertSame(0, DB::table('reseller_earning_obligations')->count());
        $this->assertSame(0, DB::table('supplier_payments')->count());
        $this->assertSame(0, DB::table('reseller_payments')->count());

        try {
            app(CourierReceiptImportService::class)->confirm($admin, $import->fresh());
            $this->fail('A confirmed import must not be confirmed again.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('already been confirmed', $exception->errors()['import'][0]);
        }

        $this->assertSame(1, CourierRemittanceApplication::query()->count());
        $this->assertSame(1, OrderStatusHistory::query()->where('order_id', $order->id)->count());

        $filtered = $this->preview($service, implode("\n", [
            'Waybill ID,Order Status,Collected COD,Delivery Charge,Payable,Currency',
            'BG-HTTP,Delivered,80,5,75,MYR',
            'BG-MISS,Delivered,10,1,9,LKR',
        ]), 2);

        $this->get(route('payments.courier.imports.summary', [
            'import' => $filtered,
            'result' => 'UNMATCHED',
        ]))
            ->assertOk()
            ->assertSee('BG-MISS')
            ->assertDontSee('BG-HTTP');

        $this->get(route('payments.courier.imports.summary', [
            'import' => $import,
            'result' => 'MATCHED',
        ]))
            ->assertOk()
            ->assertSee('BG-HTTP')
            ->assertSee('Courier Payment Update');

        auth()->logout();
        $this->postJson(route('payments.courier.imports.apply', [
            'import' => $import,
            'rowNumber' => 3,
        ]))->assertUnauthorized();

        $this->allowPermissions(['orders.view']);
        $this->actingAs($this->makeAdmin());
        $this->postJson(route('payments.courier.imports.apply', [
            'import' => $import,
            'rowNumber' => 3,
        ]))->assertForbidden();
    }

    public function test_returned_cod_is_excluded_from_remittance_totals_and_never_creates_income(): void
    {
        $service = $this->seedService('ROYAL', 'Royal Express');
        $delivered = $this->seedOrder($service, 'RA-DEL-COD', OrderStatus::DISPATCHED, 'LKR');
        $returned = $this->seedOrder($service, 'RA-RET-COD', OrderStatus::DISPATCHED, 'LKR');
        $this->seedConsumption($returned);

        $import = $this->preview($service, implode("\n", [
            'Waybill Number,Collected COD,Delivery Charge,Currency,Business Date,Status',
            'RA-DEL-COD,1000,250,LKR,2026-10-21,DELIVERED',
            'RA-RET-COD,900,60,LKR,2026-10-21,RETURNED TO MERCHANT',
        ]), 2, 'return-cod.csv', '1000.00', '250.00', '750.00');

        $fileSummary = $import->reconciliation_notes['file_summary'] ?? [];
        $this->assertSame(1, (int) ($fileSummary['delivered_eligible_rows'] ?? -1));
        $this->assertSame(1, (int) ($fileSummary['non_delivered_skipped_rows'] ?? -1));
        $this->assertSame('1000.00', $fileSummary['cod_total'] ?? null);
        $this->assertSame('250.00', $fileSummary['delivery_charge_total'] ?? null);

        $totals = $import->reconciliation_notes['remittance_totals_by_currency']['by_currency']['LKR'] ?? [];
        $this->assertSame(1, (int) ($totals['row_count'] ?? -1));
        $this->assertSame('1000.00', $totals['gross'] ?? null);
        $this->assertSame('250.00', $totals['charge'] ?? null);
        $this->assertSame('750.00', $totals['net'] ?? null);
        $this->assertSame('1000.00', (string) $import->imported_cod_total);
        $this->assertSame('250.00', (string) $import->imported_delivery_charge_total);
        $this->assertNotContains('cod_totals_mismatch', $import->reconciliation_notes['confirmation_blocked_reasons'] ?? []);

        $admin = $this->makeAdmin();
        $confirmed = app(CourierReceiptImportService::class)->confirm($admin, $import->fresh());
        $this->assertSame(1, $confirmed['confirmation']['delivered_count']);
        $this->assertSame(1, $confirmed['confirmation']['returned_count']);

        $this->assertSame(OrderStatus::DELIVERED, $delivered->fresh()->status);
        $this->assertSame(OrderStatus::RETURNED, $returned->fresh()->status);
        $this->assertSame(1, CourierRemittanceApplication::query()->count());
        $this->assertSame(
            (int) $delivered->id,
            (int) CourierRemittanceApplication::query()->value('order_id'),
        );
        $this->assertSame(0, CourierRemittanceApplication::query()->where('order_id', $returned->id)->count());
        $this->assertSame(0, DB::table('reseller_earning_obligations')->where('order_id', $returned->id)->count());
    }

    public function test_explicit_delivered_and_return_outcomes_are_idempotent_and_atomic(): void
    {
        $classifier = new CourierReportOutcomeClassifier;
        $this->assertSame(CourierReportOutcomeClassifier::DELIVERED, $classifier->classify('  delivered  ')['outcome']);
        $this->assertFalse($classifier->classify('DELIVERED')['ambiguous']);
        $this->assertSame(CourierReportOutcomeClassifier::RETURNED, $classifier->classify('RETURNED TO MERCHANT')['outcome']);
        $this->assertSame(CourierReportOutcomeClassifier::RETURNED, $classifier->classify('Returned')['outcome']);
        $unknown = $classifier->classify('UNDELIVERED');
        $this->assertTrue($unknown['ambiguous']);
        $this->assertNull($unknown['outcome']);
        $inTransit = $classifier->classify('In Transit');
        $this->assertTrue($inTransit['ambiguous']);
        $this->assertNull($inTransit['outcome']);
        $partialDelivered = $classifier->classify('DELIVERED TO CUSTOMER');
        $this->assertTrue($partialDelivered['ambiguous']);
        $this->assertNull($partialDelivered['outcome']);
        $empty = $classifier->classify('   ');
        $this->assertTrue($empty['ambiguous']);
        $this->assertNull($empty['outcome']);

        $service = $this->seedService('ROYAL', 'Royal Express');
        $returnedOrder = $this->seedOrder($service, 'RA-RETURN', OrderStatus::DISPATCHED, 'LKR');
        $this->seedConsumption($returnedOrder);

        $admin = $this->makeAdmin();
        $import = $this->preview($service, implode("\n", [
            'Waybill Number,Status',
            'RA-RETURN,RETURNED TO MERCHANT',
        ]), 1, 'return.csv');

        $this->assertSame(
            CourierReportOutcomeClassifier::RETURNED,
            $this->row($import, 2)->remittance_provided_fields['report_outcome'] ?? null
        );
        $this->assertSame([], $import->reconciliation_notes['confirmation_blocked_reasons'] ?? null);

        $confirmed = app(CourierReceiptImportService::class)->confirm($admin, $import);
        $this->assertSame(0, $confirmed['confirmation']['delivered_count']);
        $this->assertSame(1, $confirmed['confirmation']['returned_count']);
        $this->assertSame(OrderStatus::RETURNED, $returnedOrder->fresh()->status);
        $this->assertNotNull($returnedOrder->fresh()->returned_at);
        $this->assertSame('OTHER', $returnedOrder->fresh()->return_reason instanceof \BackedEnum
            ? $returnedOrder->fresh()->return_reason->value
            : (string) $returnedOrder->fresh()->return_reason);
        $this->assertSame(1, DB::table('stock_restorations')->count());
        $this->assertSame(0, CourierRemittanceApplication::query()->count());
        $this->assertSame(0, DB::table('reseller_earning_obligations')->count());
        $this->assertSame(0, DB::table('supplier_payments')->count());
        $this->assertSame(0, DB::table('reseller_payments')->count());

        $again = app(SupplierReturnScanService::class)->markReturnedFromCourierReport($returnedOrder->fresh(), (int) $admin->id);
        $this->assertTrue($again['already_returned']);
        $this->assertSame(1, DB::table('stock_restorations')->count());

        DB::table('reseller_debt_obligations')->insert([
            'source_idempotency_key' => ResellerDebtObligationService::returnFineIdempotencyKey((int) $returnedOrder->id),
            'obligation_type' => 'RETURN_FINE',
            'order_id' => $returnedOrder->id,
            'reseller_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $debt = app(ResellerDebtObligationService::class);
        $firstFine = $debt->recordReturnFineForOrder($returnedOrder->fresh(), (int) $admin->id);
        $secondFine = $debt->recordReturnFineForOrder($returnedOrder->fresh(), (int) $admin->id);
        $this->assertFalse($firstFine['created']);
        $this->assertFalse($secondFine['created']);
        $this->assertSame(1, DB::table('reseller_debt_obligations')->count());

        $delivered = $this->seedOrder($service, 'RA-DELIVERED', OrderStatus::DISPATCHED, 'LKR');
        $missingStock = $this->seedOrder($service, 'RA-NOSTOCK', OrderStatus::DISPATCHED, 'LKR');
        $mixed = $this->preview($service, implode("\n", [
            'Waybill Number,Status',
            'RA-DELIVERED,DELIVERED',
            'RA-NOSTOCK,RETURNED',
        ]), 2, 'mixed.csv');

        try {
            app(CourierReceiptImportService::class)->confirm($admin, $mixed);
            $this->fail('A stock failure must roll back the delivered row in the same import.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('rolled back', strtolower($exception->errors()['import'][0]));
        }

        $this->assertSame(OrderStatus::DISPATCHED, $delivered->fresh()->status);
        $this->assertSame(OrderStatus::DISPATCHED, $missingStock->fresh()->status);
        $this->assertSame(CourierReceiptImportStatus::PREVIEWED, $mixed->fresh()->status);
        $this->assertSame(0, CourierRemittanceApplication::query()->count());
        $this->assertSame(1, DB::table('stock_restorations')->count());

        try {
            app(SupplierReturnScanService::class)->markReturnedFromCourierReport($returnedOrder->fresh(), (int) $admin->id);
        } catch (SupplierFulfillmentException) {
            $this->fail('An already returned order must not throw.');
        }

        $ambiguousOrder = $this->seedOrder($service, 'RA-EMPTY', OrderStatus::DISPATCHED, 'LKR');
        $ambiguous = $this->preview($service, implode("\n", [
            'Waybill Number,Status',
            'RA-EMPTY,',
        ]), 1, 'ambiguous.csv');
        $this->assertSame(CourierReceiptImportRowMatchResult::INVALID, $this->row($ambiguous, 2)->match_result);
        $this->assertContains('invalid_rows', $ambiguous->reconciliation_notes['confirmation_blocked_reasons'] ?? []);

        try {
            app(CourierReceiptImportService::class)->confirm($admin, $ambiguous);
            $this->fail('An empty courier status must block confirmation.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('blocked', strtolower($exception->errors()['import'][0]));
        }

        $this->assertSame(OrderStatus::DISPATCHED, $ambiguousOrder->fresh()->status);

        $unknownOrder = $this->seedOrder($service, 'RA-TRANSIT', OrderStatus::DISPATCHED, 'LKR');
        $unknown = $this->preview($service, implode("\n", [
            'Waybill Number,Status',
            'RA-TRANSIT,In Transit',
        ]), 1, 'unknown.csv');
        $this->assertSame(CourierReceiptImportRowMatchResult::INVALID, $this->row($unknown, 2)->match_result);
        $this->assertContains('invalid_rows', $unknown->reconciliation_notes['confirmation_blocked_reasons'] ?? []);

        try {
            app(CourierReceiptImportService::class)->confirm($admin, $unknown);
            $this->fail('An unknown courier status must block confirmation.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('blocked', strtolower($exception->errors()['import'][0]));
        }

        $this->assertSame(OrderStatus::DISPATCHED, $unknownOrder->fresh()->status);
    }

    public function test_courier_totals_partial_files_and_settlement_fees_stay_within_the_current_model(): void
    {
        $service = $this->seedService('FARDAR', 'Fardar');
        $this->seedOrder($service, 'API-PARTIAL', OrderStatus::DISPATCHED, 'LKR');
        $this->seedOrder($service, 'API-FULL', OrderStatus::DISPATCHED, 'LKR');

        $partial = $this->preview($service, implode("\n", [
            'Waybill ID,Delivery Status,Amount,Delivery Fee',
            'API-PARTIAL,Delivered,1440,',
            'API-FULL,Delivered,100,25',
        ]), 2, 'partial.csv', '1540.00', '25.00', '1515.00');

        $blocked = $partial->reconciliation_notes['confirmation_blocked_reasons'] ?? [];
        $this->assertNotContains('cod_totals_mismatch', $blocked);
        $this->assertNotContains('delivery_charge_totals_mismatch', $blocked);
        $notes = implode(' ', $partial->reconciliation_notes['notes'] ?? []);
        $this->assertStringContainsString('cannot be verified from the file', $notes);

        $complete = $this->preview($service, implode("\n", [
            'Waybill ID,Delivery Status,Amount,Delivery Fee',
            'API-PARTIAL,Delivered,1440,400',
            'API-FULL,Delivered,100,25',
        ]), 2, 'complete.csv', '1000.00', '100.00', '900.00');
        $completeBlocked = $complete->reconciliation_notes['confirmation_blocked_reasons'] ?? [];
        $this->assertContains('cod_totals_mismatch', $completeBlocked);
        $this->assertContains('delivery_charge_totals_mismatch', $completeBlocked);

        $this->assertSame(['lk' => '30.00'], ResellerSettlementTransferFeeSettingsService::MARKET_DEFAULTS);
        $this->assertArrayNotHasKey('my', ResellerSettlementTransferFeeSettingsService::MARKET_DEFAULTS);

        foreach ([
            SupplierSettlementGenerationService::class,
            ResellerSettlementGenerationService::class,
            SupplierSettlementDailyBatchProcessor::class,
            ResellerSettlementDailyBatchProcessor::class,
        ] as $class) {
            $source = (string) file_get_contents((string) (new \ReflectionClass($class))->getFileName());
            $this->assertDoesNotMatchRegularExpression('/SupplierSettlementPaymentService|ResellerSettlementPaymentService/', $source);
            $this->assertDoesNotMatchRegularExpression("/'PAID'|->record\(/", $source);
        }

        $resellerGeneration = (string) file_get_contents(
            (string) (new \ReflectionClass(ResellerSettlementGenerationService::class))->getFileName()
        );
        $this->assertStringContainsString('One fee per reseller invoice', $resellerGeneration);
    }

    private function seedConsumption(Order $order): void
    {
        $variantId = DB::table('product_variants')->insertGetId([
            'uuid' => UuidService::generate(),
            'cost' => '10.00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $itemId = DB::table('order_items')->insertGetId([
            'order_id' => $order->id,
            'quantity' => 1,
            'unit_cost_snapshot' => '10.00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('stock_consumptions')->insert([
            'uuid' => UuidService::generate(),
            'order_id' => $order->id,
            'order_item_id' => $itemId,
            'product_variant_id' => $variantId,
            'quantity' => 1,
            'consumed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function preview(
        CourierService $service,
        string $csv,
        int $orderCount,
        string $name = 'remittance.csv',
        string $collectedCod = '0',
        string $deliveryCharge = '0',
        ?string $netIncome = null,
    ): CourierReceiptImport {
        $uploaded = UploadedFile::fake()->createWithContent($name, $csv);
        $admin = User::query()->first() ?? $this->makeAdmin();

        $result = app(CourierReceiptImportService::class)->uploadAndPreview(
            $admin,
            $service,
            $uploaded,
            $orderCount,
            $collectedCod,
            $deliveryCharge,
            $netIncome ?? $collectedCod,
        );

        return CourierReceiptImport::query()->where('uuid', $result['import']['id'])->firstOrFail();
    }

    private function row(CourierReceiptImport $import, int $rowNumber): CourierReceiptImportRow
    {
        return CourierReceiptImportRow::query()
            ->where('courier_receipt_import_id', $import->id)
            ->where('row_number', $rowNumber)
            ->firstOrFail();
    }

    private function seedService(string $code, string $name): CourierService
    {
        $courier = Courier::query()->create([
            'code' => $code,
            'name' => $name,
            'is_active' => true,
        ]);

        return CourierService::query()->create([
            'courier_id' => $courier->id,
            'code' => $code,
            'name' => $name,
            'is_active' => true,
        ]);
    }

    private function seedOrder(CourierService $service, string $tracking, OrderStatus $status, string $currency): Order
    {
        $supplier = User::query()->create([
            'uuid' => UuidService::generate(),
            'email' => strtolower($tracking).'-supplier@feeder.test',
            'password' => Hash::make('password'),
            'user_type' => UserType::OWNER->value,
            'status' => UserStatus::ACTIVE->value,
        ]);

        $order = Order::query()->create([
            'order_number' => 'ORD-'.$tracking,
            'status' => $status,
            'currency_code_snapshot' => $currency,
            'supplier_id' => $supplier->id,
            'customer_payable_amount' => $currency === 'MYR' ? '80.00' : '1000.00',
            'courier_fee_amount' => '15.00',
        ]);

        Shipment::query()->create([
            'order_id' => $order->id,
            'supplier_id' => $supplier->id,
            'courier_id' => $service->courier_id,
            'courier_service_id' => $service->id,
            'tracking_number' => $tracking,
            'courier_fee_snapshot' => '15.00',
            'status' => ShipmentStatus::BOOKED,
        ]);

        return $order;
    }

    private function makeAdmin(): User
    {
        return User::query()->create([
            'uuid' => UuidService::generate(),
            'email' => 'admin-'.UuidService::generate().'@feeder.test',
            'password' => Hash::make('password'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
        ]);
    }

    private function seedSettlementFixtures(): void
    {
        DB::table('supplier_settlement_invoices')->insert([
            'id' => 1,
            'status' => 'PAID',
            'payable_total' => '500.00',
            'currency_code' => 'LKR',
        ]);
        DB::table('reseller_settlement_invoices')->insert([
            'id' => 1,
            'status' => 'PAID',
            'payable_total' => '80.00',
            'currency_code' => 'MYR',
        ]);
        DB::table('supplier_payments')->insert([
            'id' => 1,
            'status' => 'RECORDED',
            'amount' => '500.00',
            'currency_code' => 'LKR',
        ]);
        DB::table('reseller_payments')->insert([
            'id' => 1,
            'status' => 'RECORDED',
            'amount' => '80.00',
            'currency_code' => 'MYR',
        ]);
    }

    private function assertSettlementFixturesUnchanged(): void
    {
        $this->assertSame('PAID', DB::table('supplier_settlement_invoices')->value('status'));
        $this->assertSame('500.00', number_format((float) DB::table('supplier_settlement_invoices')->value('payable_total'), 2, '.', ''));
        $this->assertSame('LKR', DB::table('supplier_settlement_invoices')->value('currency_code'));
        $this->assertSame('PAID', DB::table('reseller_settlement_invoices')->value('status'));
        $this->assertSame('80.00', number_format((float) DB::table('reseller_settlement_invoices')->value('payable_total'), 2, '.', ''));
        $this->assertSame('MYR', DB::table('reseller_settlement_invoices')->value('currency_code'));
        $this->assertSame(1, DB::table('supplier_payments')->count());
        $this->assertSame(1, DB::table('reseller_payments')->count());
        $this->assertSame('RECORDED', DB::table('supplier_payments')->value('status'));
        $this->assertSame('RECORDED', DB::table('reseller_payments')->value('status'));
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

    private function ensureIsolatedMysqlDatabaseExists(): void
    {
        $pdo = new PDO(
            'mysql:host='.env('DB_HOST', '127.0.0.1').';port='.env('DB_PORT', '3306'),
            (string) env('DB_USERNAME', 'root'),
            (string) env('DB_PASSWORD', 'admin'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $database = self::ISOLATED_MYSQL_DATABASE;
        $pdo->exec(
            "CREATE DATABASE IF NOT EXISTS `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
        );
    }

    private function createSchema(): void
    {
        Schema::dropAllTables();

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid', 10)->nullable();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->string('user_type')->nullable();
            $table->string('status')->nullable();
            $table->rememberToken();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('user_profiles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->timestamps();
        });

        Schema::create('companies', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid', 10)->nullable();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('couriers', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->nullable();
            $table->string('code')->nullable();
            $table->string('name')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('courier_services', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->nullable();
            $table->unsignedBigInteger('courier_id')->nullable();
            $table->string('code')->nullable();
            $table->string('name')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->nullable();
            $table->string('order_number')->nullable();
            $table->string('source')->nullable();
            $table->string('order_type')->nullable();
            $table->string('status', 30)->nullable();
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->unsignedBigInteger('reseller_id')->nullable();
            $table->unsignedBigInteger('reseller_company_id')->nullable();
            $table->unsignedBigInteger('market_id')->nullable();
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->string('currency_code_snapshot', 3)->nullable();
            $table->decimal('customer_payable_amount', 15, 2)->nullable();
            $table->decimal('courier_fee_amount', 15, 2)->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->string('return_reason', 40)->nullable();
            $table->boolean('return_is_damaged')->default(false);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('order_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedInteger('quantity')->nullable();
            $table->decimal('unit_cost_snapshot', 15, 2)->nullable();
            $table->timestamps();
        });

        Schema::create('order_payment_submissions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->string('method')->nullable();
            $table->string('review_status')->nullable();
            $table->timestamps();
        });

        Schema::create('order_status_histories', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->nullable();
            $table->unsignedBigInteger('order_id');
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30);
            $table->unsignedBigInteger('changed_by')->nullable();
            $table->unsignedBigInteger('changed_by_company_id')->nullable();
            $table->text('reason')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('shipments', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->nullable();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->unsignedBigInteger('courier_id')->nullable();
            $table->unsignedBigInteger('courier_service_id')->nullable();
            $table->string('tracking_number')->nullable();
            $table->decimal('courier_fee_snapshot', 15, 2)->nullable();
            $table->string('status', 30)->nullable();
            $table->timestamps();
        });

        Schema::create('courier_receipt_imports', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->nullable();
            $table->unsignedBigInteger('courier_service_id');
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->string('original_filename')->nullable();
            $table->string('file_type', 20)->nullable();
            $table->string('stored_path')->nullable();
            $table->string('content_hash', 64)->nullable();
            $table->string('format_id', 80)->nullable();
            $table->unsignedInteger('entered_order_count')->default(0);
            $table->decimal('entered_total_collected_cod', 15, 2)->default(0);
            $table->decimal('entered_delivery_charge', 15, 2)->default(0);
            $table->decimal('entered_net_income', 15, 2)->default(0);
            $table->unsignedInteger('file_row_count')->default(0);
            $table->unsignedInteger('matched_count')->default(0);
            $table->unsignedInteger('unmatched_count')->default(0);
            $table->unsignedInteger('ambiguous_count')->default(0);
            $table->unsignedInteger('duplicate_count')->default(0);
            $table->unsignedInteger('previously_processed_count')->default(0);
            $table->unsignedInteger('service_mismatch_count')->default(0);
            $table->unsignedInteger('invalid_count')->default(0);
            $table->unsignedInteger('already_applied_count')->default(0);
            $table->boolean('file_has_cod_amounts')->default(false);
            $table->boolean('file_has_delivery_charges')->default(false);
            $table->decimal('imported_cod_total', 15, 2)->nullable();
            $table->decimal('imported_delivery_charge_total', 15, 2)->nullable();
            $table->boolean('order_count_matches')->default(false);
            $table->boolean('cod_totals_match')->nullable();
            $table->boolean('delivery_charge_totals_match')->nullable();
            $table->boolean('net_income_consistent')->default(false);
            $table->boolean('totals_reconcile')->default(false);
            $table->json('reconciliation_notes')->nullable();
            $table->string('status', 30)->nullable();
            $table->text('failure_reason')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->unsignedBigInteger('confirmed_by')->nullable();
            $table->json('confirmation_summary')->nullable();
            $table->timestamps();
        });

        Schema::create('courier_receipt_import_rows', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('courier_receipt_import_id');
            $table->unsignedInteger('row_number');
            $table->string('raw_tracking_number')->nullable();
            $table->string('normalized_tracking_number')->nullable();
            $table->string('raw_order_number')->nullable();
            $table->string('raw_collected_cod')->nullable();
            $table->string('raw_delivery_charge')->nullable();
            $table->decimal('collected_cod', 15, 2)->nullable();
            $table->decimal('delivery_charge', 15, 2)->nullable();
            $table->decimal('gross_remittance_amount', 15, 2)->nullable();
            $table->decimal('courier_charge_amount', 15, 2)->nullable();
            $table->decimal('net_remittance_amount', 15, 2)->nullable();
            $table->char('remittance_currency', 3)->nullable();
            $table->date('remittance_business_date')->nullable();
            $table->json('remittance_provided_fields')->nullable();
            $table->string('match_result', 40);
            $table->unsignedBigInteger('matched_order_id')->nullable();
            $table->unsignedBigInteger('matched_shipment_id')->nullable();
            $table->unsignedBigInteger('matched_supplier_id')->nullable();
            $table->string('matched_order_number')->nullable();
            $table->string('matched_supplier_label')->nullable();
            $table->string('order_status_snapshot', 30)->nullable();
            $table->string('message')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->unsignedBigInteger('applied_by')->nullable();
            $table->timestamps();
        });

        Schema::create('courier_remittance_applications', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->nullable();
            $table->unsignedBigInteger('courier_receipt_import_id');
            $table->unsignedBigInteger('courier_receipt_import_row_id');
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('shipment_id');
            $table->unsignedBigInteger('courier_service_id');
            $table->string('normalized_tracking_number', 191);
            $table->decimal('gross_remittance_amount', 15, 2)->nullable();
            $table->decimal('courier_charge_amount', 15, 2)->nullable();
            $table->decimal('net_remittance_amount', 15, 2)->nullable();
            $table->char('currency_code', 3)->nullable();
            $table->date('business_date')->nullable();
            $table->string('order_status_before', 30);
            $table->string('order_status_after', 30);
            $table->unsignedBigInteger('order_status_history_id')->nullable();
            $table->unsignedBigInteger('applied_by');
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();
            $table->unique('courier_receipt_import_row_id', 'cra_row_unique');
            $table->unique('order_id', 'cra_order_unique');
            $table->unique(['courier_service_id', 'normalized_tracking_number'], 'cra_service_tracking_unique');
        });

        Schema::create('product_variants', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->nullable();
            $table->decimal('cost', 15, 2)->nullable();
            $table->timestamps();
        });

        Schema::create('stock_consumptions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->nullable();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('order_item_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('stock_reservation_id')->nullable();
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('consumed_by')->nullable();
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_restorations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->nullable();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('order_item_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('stock_consumption_id')->nullable();
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('restored_by')->nullable();
            $table->timestamp('restored_at')->nullable();
            $table->timestamps();
        });

        Schema::create('reseller_debt_obligations', function (Blueprint $table): void {
            $table->id();
            $table->string('source_idempotency_key')->nullable();
            $table->string('obligation_type', 40)->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('reseller_id')->nullable();
            $table->timestamps();
        });

        Schema::create('supplier_settlement_invoices', function (Blueprint $table): void {
            $table->id();
            $table->string('status', 30)->nullable();
            $table->decimal('payable_total', 15, 2)->nullable();
            $table->string('currency_code', 3)->nullable();
        });

        Schema::create('reseller_settlement_invoices', function (Blueprint $table): void {
            $table->id();
            $table->string('status', 30)->nullable();
            $table->decimal('payable_total', 15, 2)->nullable();
            $table->string('currency_code', 3)->nullable();
        });

        Schema::create('supplier_payments', function (Blueprint $table): void {
            $table->id();
            $table->string('status', 30)->nullable();
            $table->decimal('amount', 15, 2)->nullable();
            $table->string('currency_code', 3)->nullable();
        });

        Schema::create('reseller_payments', function (Blueprint $table): void {
            $table->id();
            $table->string('status', 30)->nullable();
            $table->decimal('amount', 15, 2)->nullable();
            $table->string('currency_code', 3)->nullable();
        });

        Schema::create('reseller_earning_obligations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->string('source_idempotency_key')->nullable();
            $table->string('currency_code_snapshot', 3)->nullable();
            $table->decimal('gross_reseller_profit', 15, 2)->nullable();
            $table->timestamps();
        });
    }
}
