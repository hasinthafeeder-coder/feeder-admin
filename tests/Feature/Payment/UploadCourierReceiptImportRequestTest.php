<?php

namespace Tests\Feature\Payment;

use App\Http\Requests\Payment\UploadCourierReceiptImportRequest;
use App\Models\User;
use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Courier;
use Feeder\Core\Models\CourierService;
use Feeder\Core\Services\Courier\ReceiptImport\CourierReceiptImportMatcher;
use Feeder\Core\Services\Courier\ReceiptImport\CourierReceiptImportReconciler;
use Feeder\Core\Services\Courier\ReceiptImport\CourierReceiptImportService;
use Feeder\Core\Services\Courier\ReceiptImport\CourierReceiptInvoiceParserResolver;
use Feeder\Core\Services\Courier\ReceiptImport\CourierReceiptSpreadsheetReader;
use Feeder\Core\Services\Courier\ReceiptImport\FardarInvoiceParser;
use Feeder\Core\Services\Courier\ReceiptImport\FeederCourierPaymentTemplateParser;
use Feeder\Core\Services\Courier\ReceiptImport\RoyalExpressInvoiceParser;
use Feeder\Core\Services\Courier\ReceiptImport\TransExpressInvoiceParser;
use Feeder\Core\Services\UuidService;
use Feeder\Core\Support\MoneyNormalizer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Mockery;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

class UploadCourierReceiptImportRequestTest extends TestCase
{
    use UsesMysqlTestDatabase;

    /** @var list<string> */
    private array $allowedPermissions = [];

    private ?CourierService $courierService = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpMysqlTestDatabase();
        config(['cache.default' => 'array']);
        $this->allowPermissions(['orders.view']);
        $this->courierService = $this->seedCourierService();
    }

    protected function tearDown(): void
    {
        $this->tearDownMysqlTestDatabase();

        parent::tearDown();
    }

    public function test_upload_request_class_is_resolvable(): void
    {
        $this->assertTrue(class_exists(UploadCourierReceiptImportRequest::class));

        $request = UploadCourierReceiptImportRequest::create(
            '/payments/courier-update/preview',
            'POST',
            [
                'courier_service' => (string) Str::uuid(),
                'order_count' => 0,
                'total_collected_cod' => '0.00',
                'delivery_charge' => '0.00',
                'net_income' => '0.00',
            ]
        );

        $this->assertInstanceOf(UploadCourierReceiptImportRequest::class, $request);
        $this->assertArrayHasKey('courier_service', $request->rules());
        $this->assertArrayHasKey('file', $request->rules());
        $this->assertArrayHasKey('order_count', $request->rules());
        $this->assertArrayHasKey('total_collected_cod', $request->rules());
        $this->assertArrayHasKey('delivery_charge', $request->rules());
        $this->assertArrayHasKey('net_income', $request->rules());
    }

    public function test_receipt_import_services_resolve_from_container(): void
    {
        foreach ([
            MoneyNormalizer::class,
            CourierReceiptSpreadsheetReader::class,
            FeederCourierPaymentTemplateParser::class,
            RoyalExpressInvoiceParser::class,
            TransExpressInvoiceParser::class,
            FardarInvoiceParser::class,
            CourierReceiptInvoiceParserResolver::class,
            CourierReceiptImportMatcher::class,
            CourierReceiptImportReconciler::class,
            CourierReceiptImportService::class,
        ] as $abstract) {
            $this->assertTrue(class_exists($abstract), $abstract.' should autoload');
            $this->assertInstanceOf($abstract, $this->app->make($abstract));
        }

        $resolver = $this->app->make(CourierReceiptInvoiceParserResolver::class);
        $this->assertInstanceOf(RoyalExpressInvoiceParser::class, $resolver->forCourierCode('ROYAL'));
        $this->assertInstanceOf(TransExpressInvoiceParser::class, $resolver->forCourierCode('TRANSEXPRESS'));
        $this->assertInstanceOf(FardarInvoiceParser::class, $resolver->forCourierCode('FARDAR'));
        $this->assertNotInstanceOf(FeederCourierPaymentTemplateParser::class, $resolver->forCourierCode('FARDAR'));
    }

    public function test_tracked_feeder_core_source_contains_receipt_import_implementation(): void
    {
        $trackedRoot = dirname(base_path()).DIRECTORY_SEPARATOR.'feeder-core'.DIRECTORY_SEPARATOR.'src';

        if (! is_dir($trackedRoot)) {
            $this->markTestSkipped('Monorepo feeder-core source is not adjacent to feeder-admin.');
        }

        foreach ([
            'Contracts/Courier/CourierReceiptInvoiceParser.php',
            'Enums/CourierReceiptImportRowMatchResult.php',
            'Enums/CourierReceiptImportStatus.php',
            'Models/CourierReceiptImport.php',
            'Models/CourierReceiptImportRow.php',
            'Services/Courier/ReceiptImport/CourierReceiptImportMatcher.php',
            'Services/Courier/ReceiptImport/CourierReceiptImportReconciler.php',
            'Services/Courier/ReceiptImport/CourierReceiptImportService.php',
            'Services/Courier/ReceiptImport/CourierReceiptInvoiceParserResolver.php',
            'Services/Courier/ReceiptImport/CourierReceiptSpreadsheetReader.php',
            'Services/Courier/ReceiptImport/FeederCourierPaymentTemplateParser.php',
            'Services/Courier/ReceiptImport/FardarInvoiceParser.php',
            'Services/Courier/ReceiptImport/RoyalExpressInvoiceParser.php',
            'Services/Courier/ReceiptImport/TransExpressInvoiceParser.php',
            'Support/MoneyNormalizer.php',
            'Providers/FeederCoreServiceProvider.php',
        ] as $relative) {
            $path = $trackedRoot.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
            $this->assertFileExists($path, 'Tracked package source missing '.$relative);
        }

        $provider = file_get_contents($trackedRoot.DIRECTORY_SEPARATOR.'Providers'.DIRECTORY_SEPARATOR.'FeederCoreServiceProvider.php');
        $this->assertIsString($provider);
        $this->assertStringContainsString('CourierReceiptImportService::class', $provider);
        $this->assertStringContainsString('MoneyNormalizer::class', $provider);
        $this->assertStringContainsString('FeederCourierPaymentTemplateParser::class', $provider);
        $this->assertStringContainsString('RoyalExpressInvoiceParser::class', $provider);
        $this->assertStringContainsString('TransExpressInvoiceParser::class', $provider);
        $this->assertStringContainsString('FardarInvoiceParser::class', $provider);
    }

    public function test_preview_rejects_missing_required_fields(): void
    {
        $this->actingAs($this->makeAdmin())
            ->postJson(route('payments.courier.preview'), [])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'courier_service',
                'file',
                'order_count',
                'total_collected_cod',
                'delivery_charge',
                'net_income',
            ]);
    }

    public function test_preview_rejects_unknown_courier_service(): void
    {
        $this->actingAs($this->makeAdmin())
            ->postJson(route('payments.courier.preview'), [
                'courier_service' => (string) Str::uuid(),
                'order_count' => 1,
                'total_collected_cod' => '100.00',
                'delivery_charge' => '10.00',
                'net_income' => '90.00',
                'file' => $this->makeCsvUpload(),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['courier_service']);
    }

    public function test_preview_rejects_negative_monetary_amounts(): void
    {
        $this->actingAs($this->makeAdmin())
            ->postJson(route('payments.courier.preview'), [
                'courier_service' => $this->courierService?->uuid,
                'order_count' => 1,
                'total_collected_cod' => '-1',
                'delivery_charge' => '-2',
                'net_income' => '1.00',
                'file' => $this->makeCsvUpload(),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['total_collected_cod', 'delivery_charge']);
    }

    public function test_preview_rejects_negative_order_count(): void
    {
        $this->actingAs($this->makeAdmin())
            ->postJson(route('payments.courier.preview'), [
                'courier_service' => $this->courierService?->uuid,
                'order_count' => -1,
                'total_collected_cod' => '100.00',
                'delivery_charge' => '10.00',
                'net_income' => '90.00',
                'file' => $this->makeCsvUpload(),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['order_count']);
    }

    public function test_preview_rejects_net_income_that_does_not_match_cod_minus_charge(): void
    {
        $this->actingAs($this->makeAdmin())
            ->postJson(route('payments.courier.preview'), [
                'courier_service' => $this->courierService?->uuid,
                'order_count' => 1,
                'total_collected_cod' => '100.00',
                'delivery_charge' => '10.00',
                'net_income' => '80.00',
                'file' => $this->makeCsvUpload(),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['net_income']);
    }

    public function test_preview_rejects_unsupported_file_extension(): void
    {
        $this->actingAs($this->makeAdmin())
            ->postJson(route('payments.courier.preview'), [
                'courier_service' => $this->courierService?->uuid,
                'order_count' => 1,
                'total_collected_cod' => '100.00',
                'delivery_charge' => '10.00',
                'net_income' => '90.00',
                'file' => UploadedFile::fake()->create('receipt.pdf', 10, 'application/pdf'),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file']);
    }

    public function test_confirm_processing_is_disabled_until_preview_and_wired_to_confirm_endpoint(): void
    {
        $content = $this->actingAs($this->makeAdmin())
            ->get(route('payments.courier.update'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('id="courierPaymentConfirmBtn"', $content);
        $this->assertMatchesRegularExpression(
            '/id="courierPaymentConfirmBtn"[^>]*\bdisabled\b/',
            $content
        );
        $this->assertStringContainsString('Confirm Processing is enabled only when the preview has no blocking reasons', $content);
        $this->assertStringContainsString('/payments/courier-update/imports/__IMPORT__/confirm', $content);
        $this->assertStringContainsString('runConfirm', $content);
    }

    public function test_template_download_streams_royal_express_native_csv_for_royal_service(): void
    {
        $response = $this->actingAs($this->makeAdmin())
            ->get(route('payments.courier.template', [
                'courier_service' => $this->courierService?->uuid,
            ]))
            ->assertOk();

        $response->assertHeader('content-disposition');
        $content = $response->streamedContent();
        $this->assertStringContainsString('Waybill Number', $content);
        $this->assertStringContainsString('Status', $content);
        $this->assertStringContainsString('DELIVERED', $content);
        $this->assertStringNotContainsString(
            'tracking_number,order_number,collected_cod,delivery_charge,notes',
            $content
        );
    }

    public function test_template_download_streams_transexpress_native_csv_for_transexpress_service(): void
    {
        $tx = Courier::query()->firstOrCreate(
            ['code' => 'TRANSEXPRESS'],
            ['name' => 'TransExpress', 'is_active' => true]
        );
        $tx->forceFill(['name' => 'TransExpress', 'is_active' => true])->save();
        $txService = CourierService::query()->firstOrCreate(
            ['courier_id' => $tx->id, 'code' => 'STANDARD'],
            [
                'name' => 'Standard Delivery',
                'external_service_id' => 'transexpress-standard',
                'is_active' => true,
            ]
        );

        $response = $this->actingAs($this->makeAdmin())
            ->get(route('payments.courier.template', [
                'courier_service' => $txService->uuid,
            ]))
            ->assertOk();

        $content = $response->streamedContent();
        $this->assertStringContainsString('Waybill ID', $content);
        $this->assertStringContainsString('Order Status', $content);
        $this->assertStringContainsString('Delivered', $content);
        $this->assertStringNotContainsString(
            'tracking_number,order_number,collected_cod,delivery_charge,notes',
            $content
        );
    }

    public function test_template_download_streams_fardar_native_csv_for_fardar_service(): void
    {
        $fardar = Courier::query()->firstOrCreate(
            ['code' => 'FARDAR'],
            ['name' => 'Fardar Express Domestic', 'is_active' => true]
        );
        $fardar->forceFill(['name' => 'Fardar Express Domestic', 'is_active' => true])->save();
        $fardarService = CourierService::query()->firstOrCreate(
            ['courier_id' => $fardar->id, 'code' => 'STANDARD'],
            [
                'name' => 'Standard Delivery',
                'external_service_id' => 'fardar-standard',
                'is_active' => true,
            ]
        );

        $response = $this->actingAs($this->makeAdmin())
            ->get(route('payments.courier.template', [
                'courier_service' => $fardarService->uuid,
            ]))
            ->assertOk();

        $content = $response->streamedContent();
        $this->assertStringContainsString('Waybill ID', $content);
        $this->assertStringContainsString('Delivery Status', $content);
        $this->assertStringContainsString('Delivered', $content);
        $this->assertStringNotContainsString(
            'tracking_number,order_number,collected_cod,delivery_charge,notes',
            $content
        );
    }

    private function seedCourierService(): CourierService
    {
        $courier = Courier::query()->firstOrCreate(
            ['code' => 'ROYAL'],
            ['name' => 'Royal Express', 'is_active' => true]
        );
        $courier->forceFill(['name' => 'Royal Express', 'is_active' => true])->save();

        return CourierService::query()->firstOrCreate(
            [
                'courier_id' => $courier->id,
                'code' => 'STANDARD',
            ],
            [
                'name' => 'Standard Delivery',
                'external_service_id' => 'royal-standard',
                'is_active' => true,
            ]
        );
    }

    private function makeCsvUpload(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            'feeder-courier-payment.csv',
            "tracking_number,order_number,collected_cod,delivery_charge,notes\nWAYBILL-1,,,,sample\n"
        );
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
            'email' => 'admin-courier-receipt-request-'.Str::uuid().'@feeder.local',
            'phone' => '071'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);
    }
}
