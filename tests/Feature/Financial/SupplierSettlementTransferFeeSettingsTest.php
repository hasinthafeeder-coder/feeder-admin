<?php

namespace Tests\Feature\Financial;

use App\Models\User;
use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Services\Settlement\SupplierSettlementTransferFeeSettingsService;
use Feeder\Core\Services\UuidService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Mockery;
use Tests\Support\SetsUpMarketData;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

class SupplierSettlementTransferFeeSettingsTest extends TestCase
{
    use SetsUpMarketData;
    use UsesMysqlTestDatabase;

    /** @var list<string> */
    private array $allowedPermissions = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpMysqlTestDatabase();
        $this->seedMarketLookups();
    }

    protected function tearDown(): void
    {
        $this->tearDownMysqlTestDatabase();

        parent::tearDown();
    }

    public function test_lk_supplier_transfer_fee_default_is_seeded_to_30(): void
    {
        $service = app(SupplierSettlementTransferFeeSettingsService::class);
        $fee = $service->getFee('lk');

        $this->assertTrue($fee['configured']);
        $this->assertSame('30.00', $fee['amount']);
        $this->assertSame('LKR', $fee['currency_code']);
    }

    public function test_my_market_exposes_supplier_transfer_fee_configuration_gap_without_silent_conversion(): void
    {
        $service = app(SupplierSettlementTransferFeeSettingsService::class);
        $fee = $service->getFee('my');

        $this->assertFalse($fee['configured']);
        $this->assertNull($fee['amount']);
        $this->assertSame('MYR', $fee['currency_code']);
    }

    public function test_admin_can_persist_supplier_transfer_fees_via_financial_settings(): void
    {
        $this->allowPermissions(['settings.view', 'settings.financial.update']);

        $lk = $this->marketByCode('lk');
        $my = $this->marketByCode('my');

        $this->actingAs($this->makeAdmin())
            ->post(route('settings.financial.update'), $this->financialPayload([
                'market_supplier_settlement_transfer_fees' => [
                    $lk->uuid => '40.00',
                    $my->uuid => '6.00',
                ],
            ]))
            ->assertRedirect(route('settings.financial'));

        $service = app(SupplierSettlementTransferFeeSettingsService::class);
        $this->assertSame('40.00', $service->getFee($lk)['amount']);
        $this->assertSame('6.00', $service->getFee($my)['amount']);
        $this->assertTrue($service->hasFee($my));
    }

    public function test_financial_settings_page_shows_supplier_transfer_fee_section_and_myr_gap(): void
    {
        $this->allowPermissions(['settings.view']);

        $this->actingAs($this->makeAdmin())
            ->get(route('settings.financial'))
            ->assertOk()
            ->assertSee('Supplier Settlement Transfer Fee')
            ->assertSee('Not configured');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function financialPayload(array $overrides = []): array
    {
        return array_merge([
            'market_company_commissions' => [
                $this->marketByCode('lk')->uuid => '150.00',
                $this->marketByCode('my')->uuid => '15.00',
                $this->marketByCode('th')->uuid => '50.00',
            ],
            'market_introducer_bonuses' => [
                $this->marketByCode('lk')->uuid => '50.00',
                $this->marketByCode('my')->uuid => '5.00',
                $this->marketByCode('th')->uuid => '20.00',
            ],
            'market_reseller_service_charges' => [
                $this->marketByCode('lk')->uuid => '75.00',
                $this->marketByCode('my')->uuid => '15.00',
                $this->marketByCode('th')->uuid => '30.00',
            ],
            'market_non_delivery_fines' => [],
            'market_reseller_settlement_transfer_fees' => [],
            'market_supplier_settlement_transfer_fees' => [],
            'courier_service_fixed_charges' => [],
        ], $overrides);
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
            'uuid' => app(UuidService::class)->generate(),
            'email' => 'admin-'.Str::lower(Str::random(6)).'@feeder.local',
            'phone' => '070'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::EMPLOYEE->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);
    }
}
