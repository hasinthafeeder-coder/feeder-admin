<?php

namespace Tests\Feature\Layout;

use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Portal;
use Feeder\Core\Models\Role;
use Feeder\Core\Models\User;
use Feeder\Core\Models\UserProfile;
use Feeder\Core\Services\UuidService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

class NavbarAndFaviconTest extends TestCase
{
    use UsesMysqlTestDatabase;

    private Portal $portal;

    private Role $superAdminRole;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMysqlTestDatabase();
        config(['cache.default' => 'array']);

        $this->portal = Portal::query()->firstOrCreate(
            ['code' => PortalCode::ADMIN->value],
            [
                'uuid' => (string) Str::uuid(),
                'name' => 'Admin',
                'is_active' => true,
            ],
        );

        $this->superAdminRole = Role::query()->firstOrCreate(
            [
                'portal_id' => $this->portal->id,
                'slug' => 'super-admin',
            ],
            [
                'uuid' => (string) Str::uuid(),
                'name' => 'Super Admin',
                'is_system' => true,
            ],
        );
    }

    protected function tearDown(): void
    {
        $this->tearDownMysqlTestDatabase();
        parent::tearDown();
    }

    public function test_admin_login_uses_the_admin_favicon(): void
    {
        $this->assertFileExists(public_path('assets/images/fav-admin.png'));

        $this->get(route('login'))
            ->assertOk()
            ->assertSee(asset('assets/images/fav-admin.png'), false)
            ->assertDontSee(asset('assets/images/fav-supplier.png'), false)
            ->assertDontSee(asset('assets/images/fav-reseller.png'), false)
            ->assertDontSee('assets/images/favicon-32x32.png', false)
            ->assertDontSee('assets/images/favicon.png', false);
    }

    public function test_admin_navbar_shows_authenticated_identity_and_logout_only(): void
    {
        $admin = $this->createSuperAdmin('Navbar', 'Admin');

        $response = $this->actingAs($admin)->get(route('dashboard'));
        $response->assertOk();

        $html = $response->getContent();
        $header = $this->headerMarkup($html);
        $profile = $this->profileMarkup($html);

        $this->assertStringNotContainsString('messages-item', $header);
        $this->assertStringNotContainsString('calendar-item', $header);
        $this->assertStringNotContainsString('language-item', $header);
        $this->assertStringNotContainsString('calendar_today', $header);
        $this->assertStringContainsString('Navbar Admin', $profile);
        $this->assertStringContainsString(asset('assets/images/profile.jpg'), $profile);
        $this->assertStringNotContainsString('Mateo Luca', $html);
        $this->assertStringNotContainsString('My Profile', $profile);
        $this->assertStringNotContainsString('Settings', $profile);
        $this->assertStringNotContainsString('Support', $profile);
        $this->assertStringContainsString('Logout', $profile);
        $this->assertMatchesRegularExpression(
            '/<form[^>]*method="POST"[^>]*action="'.preg_quote(route('logout'), '/').'"/i',
            $profile,
        );
        $this->assertStringContainsString('name="_token"', $profile);
        $this->assertStringNotContainsString('href="'.route('logout').'"', $profile);

        $this->actingAs($admin)
            ->post(route('logout'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_admin_navbar_handles_missing_profile_name_without_breaking(): void
    {
        $admin = $this->createSuperAdmin(null, null);

        $response = $this->actingAs($admin)->get(route('dashboard'));
        $response->assertOk();

        $profile = $this->profileMarkup($response->getContent());

        $this->assertStringContainsString($admin->email, $profile);
        $this->assertStringContainsString(asset('assets/images/profile.jpg'), $profile);
        $this->assertStringContainsString('Logout', $profile);
    }

    private function createSuperAdmin(?string $firstName, ?string $lastName): User
    {
        $user = User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => null,
            'role_id' => $this->superAdminRole->id,
            'user_type' => UserType::SUPER_ADMIN->value,
            'email' => 'navbar-admin-'.Str::lower(Str::random(6)).'@feeder.local',
            'phone' => '0771'.random_int(100000, 999999),
            'password' => Hash::make('SecretPass123!'),
            'status' => UserStatus::ACTIVE,
        ]);

        if ($firstName !== null || $lastName !== null) {
            UserProfile::query()->create([
                'uuid' => UuidService::generate(),
                'user_id' => $user->id,
                'first_name' => $firstName,
                'last_name' => $lastName,
            ]);
        }

        return $user->fresh(['role', 'profile']);
    }

    private function headerMarkup(string $html): string
    {
        $start = strpos($html, 'id="header-area"');
        $end = strpos($html, '</header>');

        $this->assertNotFalse($start, 'The portal header was not found.');
        $this->assertNotFalse($end, 'The portal header close tag was not found.');

        return substr($html, $start, $end - $start);
    }

    private function profileMarkup(string $html): string
    {
        $header = $this->headerMarkup($html);
        $start = strpos($header, 'dropdown admin-profile');

        $this->assertNotFalse($start, 'The navbar profile area was not found.');

        return substr($header, $start);
    }
}
