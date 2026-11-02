<?php

namespace Tests\Feature\Payment;

use App\Models\User;
use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Courier;
use Feeder\Core\Models\CourierService;
use Feeder\Core\Services\UuidService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Mockery;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

class AdminCourierPaymentUpdateUiTest extends TestCase
{
    use UsesMysqlTestDatabase;

    /** @var list<string> */
    private array $allowedPermissions = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpMysqlTestDatabase();
        config(['cache.default' => 'array']);
        $this->allowPermissions(['orders.view']);
        $this->seedCourierServicesForUi();
    }

    protected function tearDown(): void
    {
        $this->tearDownMysqlTestDatabase();

        parent::tearDown();
    }

    public function test_courier_payment_update_page_renders_ui_shell(): void
    {
        $this->actingAs($this->makeAdmin())
            ->get(route('payments.courier.update'))
            ->assertOk()
            ->assertSee('Courier Payment Update')
            ->assertSee('Upload and process courier payment files to confirm successfully delivered orders.')
            ->assertSee('id="adminCourierPaymentUpdatePage"', false)
            ->assertSee('id="courierPaymentCourierService"', false)
            ->assertSee('id="courierPaymentDownloadTemplateBtn"', false)
            ->assertSee('id="courierPaymentOrderCount"', false)
            ->assertSee('id="courierPaymentTotalCollectedCod"', false)
            ->assertSee('id="courierPaymentDeliveryCharge"', false)
            ->assertSee('id="courierPaymentNetIncome"', false)
            ->assertSee('id="courierPaymentExcelFile"', false)
            ->assertSee('id="courierPaymentPreviewBtn"', false)
            ->assertSee('id="courierPaymentConfirmBtn"', false)
            ->assertSee('id="courierPaymentPreviewArea"', false)
            ->assertSee('Upload Courier Payment File')
            ->assertSee('Invoice Totals')
            ->assertSee('Courier Invoice File Summary')
            ->assertSee('Download Template')
            ->assertSee('Preview Import')
            ->assertSee('Confirm Processing')
            ->assertSee('Order Count')
            ->assertSee('Total Collected COD')
            ->assertSee('Delivery Charge')
            ->assertSee('Net Income')
            ->assertSee('Total Collected COD − Delivery Charge')
            ->assertSee('Not available from this file format')
            ->assertSee('A single invoice file may include orders belonging to multiple suppliers.')
            ->assertSee('Total Rows Imported')
            ->assertSee('Matched Orders')
            ->assertSee('Unmatched Orders')
            ->assertSee('Duplicate Rows')
            ->assertSee('Previewing does not change order statuses or record courier payment receipt.')
            ->assertSee('Courier Invoice Import History')
            ->assertSee('id="courier-import-history"', false)
            ->assertSee('id="courierImportHistoryPanel"', false)
            ->assertSee('id="courierPaymentFileSummaryPanel"', false)
            ->assertDontSee('Matching key: Shipment Tracking Number / Waybill')
            ->assertDontSee('id="courierPaymentMatchingCallout"', false)
            ->assertDontSee('id="courierPaymentDeliveredNote"', false)
            ->assertDontSee('id="courierPaymentReturnedCallout"', false)
            ->assertSee('Royal Express')
            ->assertSee('TransExpress')
            ->assertSee('Fardar Express Domestic')
            ->assertSee('data-format="csv"', false)
            ->assertSee('data-upload-url=', false)
            ->assertSee('data-template-url=', false)
            ->assertDontSee('id="courierPaymentSupplier"', false)
            ->assertDontSee('id="courierPaymentCourierAccount"', false)
            ->assertDontSee('Select supplier')
            ->assertDontSee('Select courier account')
            ->assertDontSee('supplier courier scope')
            ->assertDontSee('Courier payment receipt workflow')
            ->assertDontSee('Coming soon')
            ->assertDontSee('Settle Supplier')
            ->assertDontSee('Settle Reseller')
            ->assertDontSee('Pay Supplier')
            ->assertDontSee('Pay Reseller')
            ->assertDontSee('Generate Supplier Invoice')
            ->assertDontSee('Generate Reseller Invoice')
            ->assertDontSee('Payment Pending')
            ->assertDontSee('Payment Status')
            ->assertDontSee('PENDING → RECEIVED → PAID')
            ->assertDontSee('Courier Payment Generate')
            ->assertDontSee('Payment Generate');
    }

    public function test_courier_payment_update_exposes_client_side_invoice_and_preview_behavior(): void
    {
        $content = $this->actingAs($this->makeAdmin())
            ->get(route('payments.courier.update'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('id="courierPaymentNetIncome"', $content);
        $this->assertStringContainsString('Calculated', $content);
        $this->assertStringContainsString('Total Collected COD − Delivery Charge', $content);
        $this->assertStringContainsString('updateNetIncome', $content);
        $this->assertStringContainsString('formatMoney', $content);
        $this->assertStringContainsString('validateInvoiceSummary', $content);
        $this->assertStringContainsString('isWholeNonNegativeInteger', $content);
        $this->assertStringContainsString('downloadTemplate', $content);
        $this->assertStringContainsString('summarizeSelectedFile', $content);
        $this->assertStringContainsString('clearStaleFileSummaryOnFileChange', $content);
        $this->assertStringContainsString('renderFileSummary', $content);
        $this->assertStringContainsString('file_summary', $content);
        $this->assertStringContainsString('applyInvoiceTotalsFromSummary', $content);
        $this->assertStringContainsString('/payments/courier-update/file-summary', $content);
        $this->assertStringContainsString('runPreview', $content);
        $this->assertStringContainsString('courierPaymentPreviewArea', $content);
        $this->assertStringContainsString('d-none', $content);
        $this->assertStringContainsString('Preview Import', $content);
        $this->assertStringContainsString('Confirm Processing', $content);
        $this->assertStringContainsString('Confirm Processing is enabled only when the preview has no blocking reasons', $content);
        $this->assertStringContainsString('data-confirm-url-template=', $content);
        $this->assertStringContainsString('data-summary-url-template=', $content);
        $this->assertStringContainsString('runConfirm', $content);
        $this->assertStringContainsString('confirmRequestInFlight', $content);
        $this->assertStringContainsString('canConfirmPreview', $content);
        $this->assertStringContainsString('window.location.assign', $content);
        $this->assertStringContainsString('redirect_url', $content);
        $this->assertStringContainsString('summaryUrlForImport', $content);
        $this->assertStringContainsString('navigatedToSummary', $content);
        $this->assertStringContainsString('multiple suppliers', $content);
        $this->assertStringContainsString('Feeder import template', $content);
        $this->assertStringContainsString('ROYAL_EXPRESS_INVOICE_V1', $content);
        $this->assertStringContainsString('TRANSEXPRESS_INVOICE_V1', $content);
        $this->assertStringContainsString('FARDAR_INVOICE_V1', $content);
        $this->assertStringContainsString('data-format-id=', $content);
        $this->assertStringContainsString('isRoyalExpressNativeFormat', $content);
        $this->assertStringContainsString('isTransExpressNativeFormat', $content);
        $this->assertStringContainsString('isFardarNativeFormat', $content);
        $this->assertStringContainsString('isDeliveryStatusNativeFormat', $content);
        $this->assertStringContainsString('delivery_status_import', $content);
        $this->assertStringContainsString('processes DELIVERED waybills only', $content);
        $this->assertStringContainsString('processes Delivered waybills only', $content);
        $this->assertStringContainsString('Native Fardar invoice', $content);
        $this->assertStringContainsString('Waybill ID + Delivery Status', $content);

        $this->assertStringContainsString('selectedFormat', $content);
        $this->assertStringContainsString('updateCourierSelectionUi', $content);
        $this->assertStringContainsString('courierPaymentTemplateSection', $content);
        $this->assertStringContainsString('courierPaymentFormatPill', $content);

        $this->assertStringContainsString('id="courierPaymentProgressPanel"', $content);
        $this->assertStringContainsString('id="courierPaymentProgressBar"', $content);
        $this->assertStringContainsString('Uploading invoice', $content);
        $this->assertStringContainsString('Processing delivery report', $content);
        $this->assertStringContainsString('Preparing preview', $content);
        $this->assertStringContainsString('Preview ready — 100%', $content);
        $this->assertStringContainsString('xhr.upload.onprogress', $content);
        $this->assertStringContainsString('previewRequestInFlight', $content);
        $this->assertStringContainsString('PREVIEW_PER_PAGE = 25', $content);
        $this->assertStringContainsString('renderPreviewPage', $content);
        $this->assertStringContainsString('Showing ', $content);
        $this->assertStringContainsString('id="courierPaymentPagination"', $content);
        $this->assertStringContainsString('id="courierPaymentPaginationMeta"', $content);
        $this->assertStringContainsString('Waybill Number', $content);
        $this->assertStringContainsString('Feeder Order Number', $content);
        $this->assertStringContainsString('Reseller Company Name', $content);
        $this->assertStringContainsString('Order Amount', $content);
        $this->assertStringContainsString('Courier Charge', $content);
        $this->assertStringContainsString('Courier Status', $content);
        $this->assertStringContainsString('Match / Processing Result', $content);
        $this->assertStringContainsString('Delivered Order Preview', $content);
        $this->assertStringContainsString('Order amount and courier charge are Feeder values', $content);

        $previewPos = strpos($content, 'id="courierPaymentMockResultArea"');
        $tablePos = strpos($content, 'id="courierPaymentMockResultTable"');
        $paginationPos = strpos($content, 'id="courierPaymentPagination"');
        $confirmPos = strpos($content, 'id="courierPaymentConfirmBar"');
        $this->assertNotFalse($previewPos);
        $this->assertNotFalse($tablePos);
        $this->assertNotFalse($paginationPos);
        $this->assertNotFalse($confirmPos);
        $this->assertGreaterThan($previewPos, $tablePos);
        $this->assertGreaterThan($tablePos, $paginationPos);
        $this->assertGreaterThan($paginationPos, $confirmPos);

        $this->assertStringNotContainsString('id="courierPaymentSupplier"', $content);
        $this->assertStringNotContainsString('id="courierPaymentCourierAccount"', $content);
        $this->assertStringNotContainsString('accountsBySupplier', $content);
        $this->assertStringNotContainsString('populateAccounts', $content);
        $this->assertStringNotContainsString('downloadPlaceholderTemplate', $content);
        $this->assertStringNotContainsString('Ready to show mock preview only', $content);
    }

    public function test_courier_payment_update_uses_courier_receipt_terminology_not_settlement_or_generic_lifecycle(): void
    {
        $content = $this->actingAs($this->makeAdmin())
            ->get(route('payments.courier.update'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Courier Payment Update', $content);
        $this->assertStringContainsString('Matched Orders', $content);
        $this->assertStringContainsString('Unmatched Orders', $content);
        $this->assertStringContainsString('Duplicate Rows', $content);
        $this->assertStringContainsString('Read-only preview', $content);
        $this->assertStringNotContainsString('Matching key: Shipment Tracking Number / Waybill', $content);
        $this->assertStringNotContainsString('courierPaymentMatchingCallout', $content);
        $this->assertStringNotContainsString('courierPaymentDeliveredNote', $content);
        $this->assertStringNotContainsString('courierPaymentReturnedCallout', $content);
        $this->assertStringContainsString('Confirm Processing is enabled only when the preview has no blocking reasons', $content);
        $this->assertStringContainsString('data-confirm-url-template=', $content);
        $this->assertStringContainsString('runConfirm', $content);
        $this->assertStringContainsString('confirmRequestInFlight', $content);
        $this->assertStringContainsString('canConfirmPreview', $content);

        $this->assertStringNotContainsString('Payment Pending', $content);
        $this->assertStringNotContainsString('Payment Status', $content);
        $this->assertStringNotContainsString('PENDING → RECEIVED → PAID', $content);
        $this->assertStringNotContainsString('Settle Supplier', $content);
        $this->assertStringNotContainsString('Settle Reseller', $content);
        $this->assertStringNotContainsString('Pay Supplier', $content);
        $this->assertStringNotContainsString('Pay Reseller', $content);

        $this->assertDoesNotMatchRegularExpression('/\bPAID\b/', $content);
        $this->assertStringNotContainsString('>RECEIVED<', $content);
    }

    private function seedCourierServicesForUi(): void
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
        }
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
            'email' => 'admin-courier-payment-ui-'.Str::uuid().'@feeder.local',
            'phone' => '071'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);
    }
}
