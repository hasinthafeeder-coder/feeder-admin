<?php

namespace Tests\Feature\Financial;

use Feeder\Core\Models\ResellerMarketServiceChargeOverride;
use Feeder\Core\Models\User;
use Feeder\Core\Services\ResellerServiceChargeService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\SetsUpMarketData;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

class MarketResellerServiceChargeDefaultsTest extends TestCase
{
    use SetsUpMarketData;
    use UsesMysqlTestDatabase;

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

    public function test_lkr_default_is_seventy_five_per_market(): void
    {
        $service = app(ResellerServiceChargeService::class);

        $this->assertSame('75.00', $service->getDefaultCharge('lk'));
        $this->assertSame('15.00', $service->getDefaultCharge('my'));
    }

    public function test_admin_can_change_and_remove_lkr_default_without_touching_myr(): void
    {
        $service = app(ResellerServiceChargeService::class);

        $service->setDefaultCharge('lk', '55.00');
        $this->assertSame('55.00', $service->getDefaultCharge('lk'));
        $this->assertSame('15.00', $service->getDefaultCharge('my'));

        $service->clearDefaultCharge('lk');
        $this->assertSame('0.00', $service->getDefaultCharge('lk'));
        $this->assertTrue($service->hasDefaultCharge('lk'));
        $this->assertSame('15.00', $service->getDefaultCharge('my'));

        $service->seedApprovedDefaults();
        $this->assertSame('0.00', $service->getDefaultCharge('lk'));
        $this->assertSame('15.00', $service->getDefaultCharge('my'));
    }

    public function test_reseller_override_zero_is_honoured_and_not_confused_with_default(): void
    {
        $service = app(ResellerServiceChargeService::class);
        $reseller = $this->makeReseller();

        $service->setDefaultCharge('lk', '75.00');
        $service->setResellerOverride($reseller, 'lk', '0.00');

        $this->assertSame('0.00', $service->resolveServiceCharge($reseller, 'lk'));
        $this->assertSame('75.00', $service->getDefaultCharge('lk'));
        $this->assertSame(
            '0.00',
            (string) ResellerMarketServiceChargeOverride::query()
                ->where('user_id', $reseller->id)
                ->where('market_id', $this->marketByCode('lk')->id)
                ->value('amount')
        );
    }

    public function test_empty_default_charge_persists_as_zero_not_lkr_fallback_for_myr(): void
    {
        $service = app(ResellerServiceChargeService::class);

        $service->setDefaultCharge('my', '');
        $this->assertSame('0.00', $service->getDefaultCharge('my'));
        $this->assertSame('75.00', $service->getDefaultCharge('lk'));
    }

    private function makeReseller(): User
    {
        $company = \Feeder\Core\Models\Company::query()->create([
            'uuid' => (string) Str::uuid(),
            'portal_id' => \Feeder\Core\Models\Portal::query()->firstOrCreate(
                ['code' => \Feeder\Core\Enums\PortalCode::RESELLER->value],
                [
                    'uuid' => (string) Str::uuid(),
                    'name' => 'Reseller Portal',
                    'subdomain' => 'reseller',
                    'description' => 'Reseller Portal',
                    'is_active' => true,
                ]
            )->id,
            'name' => 'Reseller Co',
            'email' => 'reseller-'.Str::lower(Str::random(6)).'@feeder.local',
            'phone' => '079'.random_int(1000000, 9999999),
            'status' => \Feeder\Core\Enums\CompanyStatus::ACTIVE->value,
        ]);

        $this->configureResellerCompany($company, ['lk']);

        $user = User::query()->create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $company->id,
            'email' => $company->email,
            'phone' => $company->phone,
            'password' => Hash::make('password'),
            'user_type' => \Feeder\Core\Enums\UserType::OWNER->value,
            'status' => \Feeder\Core\Enums\UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);

        $company->forceFill(['owner_user_id' => $user->id])->save();

        return $user->fresh(['company.allowedMarkets']);
    }
}
