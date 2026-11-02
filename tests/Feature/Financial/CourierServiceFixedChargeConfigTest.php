<?php

namespace Tests\Feature\Financial;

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
use Tests\Support\SetsUpMarketData;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

class CourierServiceFixedChargeConfigTest extends TestCase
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

    public function test_admin_can_configure_courier_service_fixed_charge_via_financial_settings(): void
    {
        $this->allowPermissions(['settings.view', 'settings.financial.update']);

        $service = $this->makeCourierService();

        $this->actingAs($this->makeAdmin())
            ->post(route('settings.financial.update'), $this->financialPayload([
                'courier_service_fixed_charges' => [
                    $service->uuid => '125.50',
                ],
            ]))
            ->assertRedirect(route('settings.financial'));

        $this->assertSame('125.50', (string) $service->fresh()->reseller_fixed_charge);
    }

    public function test_financial_settings_page_lists_courier_services_for_configuration(): void
    {
        $this->allowPermissions(['settings.view']);

        $service = $this->makeCourierService('Royal Express', 'ROYAL-COD');

        $this->actingAs($this->makeAdmin())
            ->get(route('settings.financial'))
            ->assertOk()
            ->assertSee('Courier Service Fixed Charges')
            ->assertSee('Royal Express')
            ->assertSee('ROYAL-COD')
            ->assertSee('name="courier_service_fixed_charges['.$service->uuid.']"', false);
    }

    public function test_unauthorized_user_cannot_update_courier_fixed_charge(): void
    {
        $this->allowPermissions(['settings.view']);

        $service = $this->makeCourierService();

        $this->actingAs($this->makeAdmin())
            ->post(route('settings.financial.update'), $this->financialPayload([
                'courier_service_fixed_charges' => [
                    $service->uuid => '99.00',
                ],
            ]))
            ->assertForbidden();

        $this->assertNull($service->fresh()->reseller_fixed_charge);
    }

    public function test_negative_courier_fixed_charge_is_rejected(): void
    {
        $this->allowPermissions(['settings.view', 'settings.financial.update']);

        $service = $this->makeCourierService();

        $this->actingAs($this->makeAdmin())
            ->from(route('settings.financial'))
            ->post(route('settings.financial.update'), $this->financialPayload([
                'courier_service_fixed_charges' => [
                    $service->uuid => '-10',
                ],
            ]))
            ->assertRedirect(route('settings.financial'))
            ->assertSessionHasErrors(['courier_service_fixed_charges.'.$service->uuid]);

        $this->assertNull($service->fresh()->reseller_fixed_charge);
    }

    private function makeCourierService(string $courierName = 'Test Courier', string $code = 'STD'): CourierService
    {
        $courier = Courier::query()->create([
            'code' => 'TC'.strtoupper(substr(uniqid(), -4)),
            'name' => $courierName,
            'is_active' => true,
        ]);

        return CourierService::query()->create([
            'courier_id' => $courier->id,
            'code' => $code,
            'name' => $code.' Service',
            'external_service_id' => 'ext-'.$code,
            'is_active' => true,
        ]);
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
            'market_reseller_settlement_transfer_fees' => [],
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
