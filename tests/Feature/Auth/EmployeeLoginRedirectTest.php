<?php

namespace Tests\Feature\Auth;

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

class EmployeeLoginRedirectTest extends TestCase
{
    use UsesMysqlTestDatabase;

    private Portal $portal;

    private Role $superAdminRole;

    private Role $employeeRole;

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

        $this->ensurePermission('dashboard.view');
        $this->ensurePermission('products.view');
        $this->ensurePermission('stock.view');
    }

    protected function tearDown(): void
    {
        $this->tearDownMysqlTestDatabase();
        parent::tearDown();
    }

    public function test_employee_with_dashboard_permission_is_redirected_to_dashboard(): void
    {
        $employee = $this->createEmployee(['dashboard.view', 'products.view']);

        $response = $this->post(route('login.store'), [
            'email' => $employee->email,
            'password' => 'SecretPass123!',
        ]);

        $response->assertRedirect(route('dashboard'));
    }

    public function test_employee_without_dashboard_permission_is_redirected_to_first_permitted_page(): void
    {
        $employee = $this->createEmployee(['products.view', 'stock.view']);

        $response = $this->post(route('login.store'), [
            'email' => $employee->email,
            'password' => 'SecretPass123!',
        ]);

        $response->assertRedirect(route('products.index'));
    }

    public function test_employee_with_no_accessible_pages_is_redirected_to_safe_fallback_without_error_or_loop(): void
    {
        $employee = $this->createEmployee([]);

        $response = $this->post(route('login.store'), [
            'email' => $employee->email,
            'password' => 'SecretPass123!',
        ]);

        $response->assertRedirect(route('portal.no-access'));

        $this->get(route('portal.no-access'))
            ->assertOk()
            ->assertSee('No Accessible Pages');
    }

    public function test_super_admin_login_still_redirects_to_dashboard(): void
    {
        $admin = $this->createSuperAdmin();

        $response = $this->post(route('login.store'), [
            'email' => $admin->email,
            'password' => 'SecretPass123!',
        ]);

        $response->assertRedirect(route('dashboard'));
    }

    public function test_existing_intended_redirect_continues_to_work(): void
    {
        $employee = $this->createEmployee(['stock.view']);

        $this->get(route('stock.index'))->assertRedirect(route('login'));

        $response = $this->post(route('login.store'), [
            'email' => $employee->email,
            'password' => 'SecretPass123!',
        ]);

        $response->assertRedirect(route('stock.index'));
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
            'email' => 'super-admin-'.Str::lower(Str::random(6)).'@feeder.local',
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
            'email' => 'emp-login-'.Str::lower(Str::random(6)).'@feeder.local',
            'phone' => '0772'.random_int(100000, 999999),
            'password' => Hash::make('SecretPass123!'),
            'status' => UserStatus::ACTIVE,
        ]);

        UserProfile::query()->create([
            'uuid' => UuidService::generate(),
            'user_id' => $user->id,
            'first_name' => 'Test',
            'last_name' => 'Employee',
        ]);

        if ($permissionSlugs !== []) {
            $permissionService = app(UserPermissionService::class);
            foreach ($permissionSlugs as $slug) {
                $permissionService->grant($user, (int) $this->ensurePermission($slug)->id);
            }
        }

        return $user;
    }
}
