<?php

namespace Tests\Feature\Reseller;

use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Enums\CompanyStatus;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\ReferralCode;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Referral\ReferralService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Mockery;
use Tests\Support\SetsUpPortalRoles;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

class AdminResellerReferralUrlTest extends TestCase
{
    use SetsUpPortalRoles;
    use UsesMysqlTestDatabase;

    /**
     * @var list<string>
     */
    private array $allowedPermissions = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpMysqlTestDatabase();
        $this->allowPermissions(['resellers.view']);
        config(['feeder.reseller_registration.portal_public_url' => 'https://reseller.feederglobal.tech']);
    }

    protected function tearDown(): void
    {
        $this->tearDownMysqlTestDatabase();

        parent::tearDown();
    }

    public function test_reseller_profile_referral_link_uses_canonical_reseller_registration_url(): void
    {
        $reseller = $this->makeActiveReseller();
        $referralCode = $this->uniqueReferralCode();
        $code = ReferralCode::query()->create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $reseller->id,
            'code' => $referralCode,
            'is_active' => true,
        ]);

        $expected = 'https://reseller.feederglobal.tech/auth/register?ref='.urlencode($code->code);

        $this->assertSame($expected, app(ReferralService::class)->registrationUrl($code->code));

        $response = $this->actingAs($this->makeAdmin())
            ->get(route('resellers.show', $reseller));

        $response->assertOk();
        $response->assertSee($expected, false);
        $response->assertSee('id="resellerReferralLinkInput"', false);
        $response->assertSee('Copy Link', false);
        $response->assertSee('Active', false);
        $response->assertDontSee('https://admin.feederglobal.tech/auth/register?ref=', false);
        $response->assertDontSee(url('/auth/register?ref='.urlencode($code->code)), false);
        $response->assertSee('ref='.urlencode($referralCode), false);
    }

    public function test_reseller_profile_uses_canonical_url_when_public_url_config_is_empty(): void
    {
        config(['feeder.reseller_registration.portal_public_url' => '']);

        $reseller = $this->makeActiveReseller();
        $referralCode = $this->uniqueReferralCode();
        ReferralCode::query()->create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $reseller->id,
            'code' => $referralCode,
            'is_active' => true,
        ]);

        $expected = 'https://reseller.feederglobal.tech/auth/register?ref='.urlencode($referralCode);

        $response = $this->actingAs($this->makeAdmin())
            ->get(route('resellers.show', $reseller));

        $response->assertOk();
        $response->assertSee($expected, false);
        $response->assertDontSee('https://admin.feederglobal.tech/auth/register', false);
        $response->assertSee('Copy Link', false);
    }

    public function test_reseller_profile_shows_fallback_when_referral_code_is_unavailable(): void
    {
        $reseller = $this->makeActiveReseller();
        $reseller->forceFill(['status' => UserStatus::PENDING->value])->save();

        $response = $this->actingAs($this->makeAdmin())
            ->get(route('resellers.show', $reseller->fresh()));

        $response->assertOk();
        $response->assertSee('Referral link is unavailable.', false);
        $response->assertDontSee('id="resellerReferralLinkInput"', false);
        $response->assertDontSee('/auth/register?ref=', false);
        $response->assertSee('Not Created', false);
    }

    private function uniqueReferralCode(): string
    {
        do {
            $code = strtoupper(Str::random(8));
        } while (ReferralCode::query()->where('code', $code)->exists());

        return $code;
    }

    private function makeActiveReseller(): User
    {
        $portal = $this->ensurePortal(PortalCode::RESELLER, 'Reseller Portal');

        $company = Company::query()->create([
            'uuid' => (string) Str::uuid(),
            'portal_id' => $portal->id,
            'name' => 'Referral Reseller '.Str::upper(Str::random(4)),
            'email' => 'reseller-'.Str::lower(Str::random(6)).'@feeder.local',
            'phone' => '078'.random_int(1000000, 9999999),
            'status' => CompanyStatus::ACTIVE->value,
        ]);

        $user = User::query()->create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $company->id,
            'email' => $company->email,
            'phone' => $company->phone,
            'password' => Hash::make('password'),
            'user_type' => UserType::OWNER->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);

        $company->forceFill(['owner_user_id' => $user->id])->save();

        return $user->fresh('company');
    }

    private function makeAdmin(): User
    {
        return User::query()->create([
            'uuid' => (string) Str::uuid(),
            'email' => 'admin-reseller-referral-'.Str::uuid().'@feeder.local',
            'phone' => '070'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);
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
}
