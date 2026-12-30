<?php

namespace Tests\Feature\Layout;

use App\Services\Auth\LoginRedirectService;
use Feeder\Core\Authorization\Services\UserPermissionService;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Permission;
use Feeder\Core\Models\Portal;
use Feeder\Core\Models\Role;
use Feeder\Core\Models\User;
use Feeder\Core\Models\UserProfile;
use Feeder\Core\Services\UuidService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

class DashboardLogoLinkTest extends TestCase
{
    use UsesMysqlTestDatabase;

    private Portal $portal;

    private Role $superAdminRole;

    private Role $employeeRole;

    private Role $courierRole;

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

        $this->superAdminRole = $this->adminRole('super-admin');
        $this->employeeRole = $this->adminRole('employee');
        $this->courierRole = $this->adminRole('courier');

        $this->ensurePermission('dashboard.view');
        $this->ensurePermission('products.view');
        $this->ensurePermission('courier_tickets.view');
    }

    protected function tearDown(): void
    {
        $this->tearDownMysqlTestDatabase();
        parent::tearDown();
    }

    public function test_super_admin_logo_opens_the_admin_dashboard(): void
    {
        $admin = $this->createSuperAdmin();

        $this->get(route('dashboard'))->assertRedirect(route('login'));

        $response = $this->actingAs($admin)->get(route('dashboard'));
        $response->assertOk();

        $logoHref = $this->logoHref($response->getContent());

        $this->assertSame(route('dashboard'), $logoHref);
        $this->assertStringNotContainsString('index.html', $logoHref);
        $this->assertStringNotContainsString('/main/dashboard', $logoHref);

        $this->actingAs($admin)->get($logoHref)->assertOk();
    }

    public function test_employee_without_dashboard_permission_logo_uses_existing_safe_landing_route(): void
    {
        $employee = $this->createEmployee([]);
        $landing = app(LoginRedirectService::class)->resolveDestination($employee);

        $this->assertSame(route('portal.no-access'), $landing);

        $this->actingAs($employee)
            ->get(route('dashboard'))
            ->assertForbidden();

        $response = $this->actingAs($employee)->get(route('portal.no-access'));
        $response->assertOk();

        $logoHref = $this->logoHref($response->getContent());

        $this->assertSame($landing, $logoHref);
        $this->actingAs($employee)->get($logoHref)->assertOk();
    }

    public function test_employee_with_products_permission_logo_does_not_bypass_dashboard_authorization(): void
    {
        $employee = $this->createEmployee(['products.view']);
        $landing = app(LoginRedirectService::class)->resolveDestination($employee);

        $this->assertNotSame(route('dashboard'), $landing);

        $this->actingAs($employee)
            ->get(route('dashboard'))
            ->assertForbidden();

        $response = $this->actingAs($employee)->get($landing);
        $response->assertOk();

        $this->assertSame($landing, $this->logoHref($response->getContent()));
    }

    public function test_courier_logo_opens_the_courier_ticket_home_instead_of_the_forbidden_dashboard(): void
    {
        $courier = $this->createCourier();
        $landing = app(LoginRedirectService::class)->resolveDestination($courier);

        $this->assertSame(route('courier-tickets.index'), $landing);

        $this->actingAs($courier)
            ->get(route('dashboard'))
            ->assertForbidden();

        $response = $this->actingAs($courier)->get(route('courier-tickets.index'));
        $response->assertOk();

        $logoHref = $this->logoHref($response->getContent());

        $this->assertSame($landing, $logoHref);
        $this->actingAs($courier)->get($logoHref)->assertOk();
    }

    private function logoHref(string $html): string
    {
        $matched = preg_match(
            '/<a href="([^"]+)" class="d-block text-decoration-none position-relative">\s*<img[^>]*logo-icon\.png/s',
            $html,
            $matches,
        );

        $this->assertSame(1, $matched, 'The portal layout logo link was not found.');

        return html_entity_decode($matches[1], ENT_QUOTES);
    }

    private function adminRole(string $slug): Role
    {
        return Role::query()->firstOrCreate(
            [
                'portal_id' => $this->portal->id,
                'slug' => $slug,
            ],
            [
                'uuid' => (string) Str::uuid(),
                'name' => Str::headline($slug),
                'is_system' => true,
            ],
        );
    }

    private function ensurePermission(string $slug): Permission
    {
        return Permission::query()->firstOrCreate(
            ['slug' => $slug],
            [
                'uuid' => (string) Str::uuid(),
                'name' => Str::headline(str_replace('.', ' ', $slug)),
                'module' => explode('.', $slug)[0],
                'portal_id' => $this->portal->id,
            ],
        );
    }

    private function createSuperAdmin(): User
    {
        $user = User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => null,
            'role_id' => $this->superAdminRole->id,
            'user_type' => UserType::SUPER_ADMIN->value,
            'email' => 'logo-admin-'.Str::lower(Str::random(6)).'@feeder.local',
            'phone' => '0771'.random_int(100000, 999999),
            'password' => Hash::make('SecretPass123!'),
            'status' => UserStatus::ACTIVE,
        ]);

        UserProfile::query()->create([
            'uuid' => UuidService::generate(),
            'user_id' => $user->id,
            'first_name' => 'Super',
            'last_name' => 'Admin',
        ]);

        return $user;
    }

    /**
     * @param  array<int, string>  $permissionSlugs
     */
    private function createEmployee(array $permissionSlugs): User
    {
        $user = User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => null,
            'role_id' => $this->employeeRole->id,
            'user_type' => UserType::EMPLOYEE->value,
            'email' => 'logo-emp-'.Str::lower(Str::random(6)).'@feeder.local',
            'phone' => '0772'.random_int(100000, 999999),
            'password' => Hash::make('SecretPass123!'),
            'status' => UserStatus::ACTIVE,
        ]);

        UserProfile::query()->create([
            'uuid' => UuidService::generate(),
            'user_id' => $user->id,
            'first_name' => 'Logo',
            'last_name' => 'Employee',
        ]);

        $permissionService = app(UserPermissionService::class);
        foreach ($permissionSlugs as $slug) {
            $permissionService->grant($user, (int) $this->ensurePermission($slug)->id);
        }

        return $user->fresh(['role']);
    }

    private function createCourier(): User
    {
        $user = User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => null,
            'role_id' => $this->courierRole->id,
            'user_type' => UserType::EMPLOYEE->value,
            'email' => 'logo-courier-'.Str::lower(Str::random(6)).'@feeder.local',
            'phone' => '0773'.random_int(100000, 999999),
            'password' => Hash::make('SecretPass123!'),
            'status' => UserStatus::ACTIVE,
        ]);

        UserProfile::query()->create([
            'uuid' => UuidService::generate(),
            'user_id' => $user->id,
            'first_name' => 'Logo',
            'last_name' => 'Courier',
        ]);

        app(UserPermissionService::class)->grant(
            $user,
            (int) $this->ensurePermission('courier_tickets.view')->id,
        );

        return $user->fresh(['role']);
    }
}
