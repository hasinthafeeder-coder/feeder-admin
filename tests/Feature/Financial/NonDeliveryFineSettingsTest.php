<?php

namespace Tests\Feature\Financial;

use App\Models\User;
use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Enums\CompanyStatus;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\Portal;
use Feeder\Core\Services\Settlement\ResellerNonDeliveryFineSettingsService;
use Feeder\Core\Services\UuidService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Mockery;
use Tests\Support\SetsUpMarketData;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

class NonDeliveryFineSettingsTest extends TestCase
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

    public function test_lk_non_delivery_fine_defaults_are_seeded(): void
    {
        $service = app(ResellerNonDeliveryFineSettingsService::class);
        $schedule = $service->getSchedule('lk');

        $this->assertTrue($schedule['configured']);
        $this->assertSame('15.00', $schedule['base']);
        $this->assertSame('100.00', $schedule['after_hours']);
        $this->assertSame('100.00', $schedule['processing_override']);
        $this->assertSame('200.00', $schedule['combined']);
    }

    public function test_my_market_exposes_configuration_gap_without_silent_conversion(): void
    {
        $service = app(ResellerNonDeliveryFineSettingsService::class);
        $schedule = $service->getSchedule('my');

        $this->assertFalse($schedule['configured']);
        $this->assertNull($schedule['base']);
        $this->assertContains(ResellerNonDeliveryFineSettingsService::KEY_BASE, $schedule['missing_keys']);
    }

    public function test_admin_can_persist_non_delivery_fines_via_financial_settings(): void
    {
        $this->allowPermissions(['settings.view', 'settings.financial.update']);

        $lk = $this->marketByCode('lk');
        $my = $this->marketByCode('my');

        $this->actingAs($this->makeAdmin())
            ->post(route('settings.financial.update'), $this->financialPayload([
                'market_non_delivery_fines' => [
                    $lk->uuid => [
                        'base' => '20.00',
                        'after_hours' => '110.00',
                        'processing_override' => '110.00',
                        'combined' => '220.00',
                    ],
                    $my->uuid => [
                        'base' => '3.00',
                        'after_hours' => '20.00',
                        'processing_override' => '20.00',
                        'combined' => '40.00',
                    ],
                ],
            ]))
            ->assertRedirect(route('settings.financial'));

        $service = app(ResellerNonDeliveryFineSettingsService::class);
        $this->assertSame('20.00', $service->getSchedule($lk)['base']);
        $this->assertSame('3.00', $service->getSchedule($my)['base']);
        $this->assertTrue($service->hasCompleteSchedule($my));
    }

    public function test_financial_settings_page_shows_fine_section_and_myr_gap(): void
    {
        $this->allowPermissions(['settings.view']);

        $this->actingAs($this->makeAdmin())
            ->get(route('settings.financial'))
            ->assertOk()
            ->assertSee('Market Operating Hours')
            ->assertSee('Asia/Colombo')
            ->assertSee('Reseller Non-Delivery Fines')
            ->assertSee('Not configured');
    }

    public function test_admin_can_persist_market_operating_hours_via_financial_settings(): void
    {
        $this->allowPermissions(['settings.view', 'settings.financial.update']);

        $lk = $this->marketByCode('lk');
        $my = $this->marketByCode('my');
        $service = app(\Feeder\Core\Services\Order\AfterHoursDeterminationService::class);

        $this->actingAs($this->makeAdmin())
            ->post(route('settings.financial.update'), $this->financialPayload([
                'market_operating_hours' => [
                    $lk->uuid => ['start' => '08:00', 'end' => '18:00'],
                    $my->uuid => ['start' => '09:00', 'end' => '17:30'],
                ],
            ]))
            ->assertRedirect(route('settings.financial'));

        $lkWindow = $service->getOperatingWindow($lk);
        $myWindow = $service->getOperatingWindow($my);

        $this->assertSame('08:00', $lkWindow['start']);
        $this->assertSame('18:00', $lkWindow['end']);
        $this->assertTrue($lkWindow['configured']);
        $this->assertSame('09:00', $myWindow['start']);
        $this->assertSame('17:30', $myWindow['end']);
        $this->assertSame('Asia/Kuala_Lumpur', $myWindow['timezone']);

        $lkEvening = $service->determine(
            $lk,
            \Carbon\CarbonImmutable::parse('2026-09-07 19:00:00', 'Asia/Colombo')->utc(),
        );
        $this->assertTrue($lkEvening['after_hours']);

        $myAfternoon = $service->determine(
            $my,
            \Carbon\CarbonImmutable::parse('2026-09-07 16:00:00', 'Asia/Kuala_Lumpur')->utc(),
        );
        $this->assertFalse($myAfternoon['after_hours']);
    }

    public function test_reseller_base_fine_override_save_and_clear(): void
    {
        $this->allowPermissions(['resellers.view', 'resellers.financial.update']);

        $reseller = $this->createResellerWithLkMarket();
        $lk = $this->marketByCode('lk');

        $this->actingAs($this->makeAdmin())
            ->post(route('resellers.financial.base-non-delivery-fine.update', $reseller->uuid), [
                'market_id' => $lk->uuid,
                'reseller_base_non_delivery_fine' => '22.50',
            ])
            ->assertRedirect();

        $service = app(ResellerNonDeliveryFineSettingsService::class);
        $this->assertSame('22.50', $service->getResellerBaseOverride($reseller, $lk));
        $this->assertSame('22.50', $service->resolveBaseFine($reseller, $lk));

        $this->actingAs($this->makeAdmin())
            ->post(route('resellers.financial.base-non-delivery-fine.update', $reseller->uuid), [
                'market_id' => $lk->uuid,
                'use_market_default' => '1',
            ])
            ->assertRedirect();

        $this->assertNull($service->getResellerBaseOverride($reseller->fresh(), $lk));
        $this->assertSame('15.00', $service->resolveBaseFine($reseller->fresh(), $lk));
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

    private function createResellerWithLkMarket(): User
    {
        $portal = Portal::query()->firstOrCreate(
            ['code' => PortalCode::RESELLER->value],
            [
                'uuid' => (string) Str::uuid(),
                'name' => 'Reseller Portal',
                'subdomain' => 'reseller',
                'description' => 'Reseller Portal',
                'is_active' => true,
            ]
        );

        $company = Company::query()->create([
            'uuid' => (string) Str::uuid(),
            'portal_id' => $portal->id,
            'name' => 'Fine Override Reseller Co',
            'email' => 'fine-override-'.Str::lower(Str::random(4)).'@feeder.local',
            'phone' => '070'.random_int(1000000, 9999999),
            'status' => CompanyStatus::ACTIVE->value,
        ]);

        $this->configureResellerCompany($company, ['lk']);

        $user = User::query()->create([
            'uuid' => app(UuidService::class)->generate(),
            'company_id' => $company->id,
            'email' => $company->email,
            'phone' => $company->phone,
            'password' => Hash::make('password'),
            'user_type' => UserType::OWNER->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);

        $company->forceFill(['owner_user_id' => $user->id])->save();

        return $user->fresh(['company.allowedMarkets']);
    }
}
