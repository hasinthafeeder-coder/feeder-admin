<?php

namespace Tests\Feature\Employee;

use App\Services\Employee\EmployeeService;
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
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

class EmployeeManagementTest extends TestCase
{
    use UsesMysqlTestDatabase;

    private Role $superAdminRole;

    private Role $employeeRole;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMysqlTestDatabase();
        config(['cache.default' => 'array']);

        $this->superAdminRole = $this->adminRole('super-admin');
        $this->employeeRole = $this->adminRole('employee');
        $this->ensureManagementPermissions();
        $this->ensureOperationalPermission('dashboard.view');
        $this->ensureOperationalPermission('finance.overview.view');
        $this->ensureOperationalPermission('products.view');
    }

    protected function tearDown(): void
    {
        $this->tearDownMysqlTestDatabase();
        parent::tearDown();
    }

    public function test_super_admin_can_create_employee_with_null_company_and_employee_type(): void
    {
        $admin = $this->createSuperAdmin();
        $email = 'emp-create-'.Str::lower(Str::random(6)).'@feeder.local';

        $response = $this->actingAs($admin)->post(route('ui.employees.store'), [
            'first_name' => 'Ada',
            'last_name' => 'Admin',
            'email' => $email,
            'password' => 'SecretPass123!',
            'password_confirmation' => 'SecretPass123!',
            'permissions' => ['products.view'],
        ]);

        $employee = User::query()->where('email', $email)->first();
        $this->assertNotNull($employee);
        $response->assertRedirect(route('ui.employees.show', $employee->uuid));

        $this->assertSame(UserType::EMPLOYEE->value, $employee->user_type);
        $this->assertNull($employee->company_id);
        $this->assertSame($this->employeeRole->id, (int) $employee->role_id);
        $this->assertNotSame(UserType::SUPER_ADMIN->value, $employee->user_type);
        $this->assertTrue(Hash::check('SecretPass123!', $employee->password));
        $this->assertTrue($employee->fresh()->hasPermission('products.view'));
    }

    public function test_create_form_shows_readable_permission_controls_without_management_slugs(): void
    {
        $admin = $this->createSuperAdmin();

        $this->actingAs($admin)
            ->get(route('ui.employees.create'))
            ->assertOk()
            ->assertSee('Select All')
            ->assertSee('Clear All')
            ->assertSee('No permissions selected')
            ->assertDontSee('employees.create')
            ->assertDontSee('View Employees');
    }

    public function test_employee_created_without_permissions_has_empty_operational_access(): void
    {
        $admin = $this->createSuperAdmin();
        $email = 'emp-empty-'.Str::lower(Str::random(6)).'@feeder.local';

        $this->actingAs($admin)->post(route('ui.employees.store'), [
            'first_name' => 'Empty',
            'last_name' => 'Access',
            'email' => $email,
            'password' => 'SecretPass123!',
            'password_confirmation' => 'SecretPass123!',
        ])->assertRedirect();

        $employee = User::query()->where('email', $email)->firstOrFail();
        $this->assertFalse($employee->hasPermission('dashboard.view'));
        $this->assertFalse($employee->hasPermission('products.view'));
        $this->assertFalse($employee->hasPermission('finance.overview.view'));
        $this->assertSame(0, DB::table('user_permissions')->where('user_id', $employee->id)->count());
    }

    public function test_management_permissions_cannot_be_assigned_to_employees(): void
    {
        $admin = $this->createSuperAdmin();
        $employee = $this->createEmployee();

        $this->actingAs($admin)
            ->from(route('ui.employees.edit', $employee->uuid))
            ->post(route('ui.employees.permissions.update', $employee->uuid), [
                'permissions' => [EmployeeService::PERMISSION_CREATE],
            ])
            ->assertRedirect(route('ui.employees.edit', $employee->uuid))
            ->assertSessionHasErrors('permissions');

        $this->assertFalse($employee->fresh()->hasPermission(EmployeeService::PERMISSION_CREATE));
    }

    public function test_employee_without_permission_gets_403_on_direct_url(): void
    {
        $employee = $this->createEmployee();

        $this->actingAs($employee)
            ->get(route('ui.employees.index'))
            ->assertForbidden();

        $this->actingAs($employee)
            ->get(route('products.index'))
            ->assertForbidden();
    }

    public function test_employee_with_products_view_can_access_products_but_not_finance_with_only_dashboard(): void
    {
        $employee = $this->createEmployee();
        $this->grantPermissions($employee, ['products.view', 'dashboard.view']);

        $this->actingAs($employee->fresh(['role', 'directPermissions']))
            ->get(route('products.index'))
            ->assertOk();

        $this->actingAs($employee)
            ->get(route('finance.overview'))
            ->assertForbidden();
    }

    public function test_employee_cannot_self_manage(): void
    {
        $employee = $this->createEmployee();
        $this->grantPermissions($employee, [
            EmployeeService::PERMISSION_VIEW,
            EmployeeService::PERMISSION_UPDATE,
            EmployeeService::PERMISSION_PERMISSIONS_UPDATE,
        ]);

        $this->actingAs($employee->fresh(['role', 'directPermissions']))
            ->post(route('ui.employees.permissions.update', $employee->uuid), [
                'permissions' => ['products.view'],
            ])
            ->assertForbidden();
    }

    public function test_suspended_employee_cannot_log_in_and_super_admin_still_can(): void
    {
        $admin = $this->createSuperAdmin('sa-login-'.Str::lower(Str::random(4)).'@feeder.local');
        $employee = $this->createEmployee('emp-login-'.Str::lower(Str::random(4)).'@feeder.local');
        $employee->forceFill(['status' => UserStatus::SUSPENDED->value])->save();

        $this->from(route('login'))
            ->post(route('login.store'), [
                'email' => $employee->email,
                'password' => 'password',
            ])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->post(route('login.store'), [
            'email' => $admin->email,
            'password' => 'password',
        ])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($admin);
    }

    public function test_deactivated_employee_is_logged_out_on_next_request(): void
    {
        $admin = $this->createSuperAdmin();
        $employee = $this->createEmployee();
        $this->grantPermissions($employee, ['dashboard.view']);

        $this->actingAs($employee->fresh(['role', 'directPermissions']));
        $this->assertAuthenticatedAs($employee);

        $this->actingAs($admin)
            ->post(route('ui.employees.deactivate', $employee->uuid))
            ->assertRedirect();

        $this->actingAs($employee->fresh())
            ->get(route('dashboard'))
            ->assertRedirect(route('login'));
    }

    private function createSuperAdmin(?string $email = null): User
    {
        $email ??= 'sa-'.Str::uuid().'@feeder.local';

        $user = User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => null,
            'role_id' => $this->superAdminRole->id,
            'email' => $email,
            'phone' => '070'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);

        UserProfile::query()->create([
            'uuid' => UuidService::generate(),
            'user_id' => $user->id,
            'first_name' => 'Super',
            'last_name' => 'Admin',
        ]);

        return $user->fresh(['role', 'profile']);
    }

    private function createEmployee(?string $email = null): User
    {
        $email ??= 'emp-'.Str::uuid().'@feeder.local';

        $user = User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => null,
            'role_id' => $this->employeeRole->id,
            'email' => $email,
            'phone' => null,
            'password' => Hash::make('password'),
            'user_type' => UserType::EMPLOYEE->value,
            'status' => UserStatus::ACTIVE->value,
        ]);

        UserProfile::query()->create([
            'uuid' => UuidService::generate(),
            'user_id' => $user->id,
            'first_name' => 'Emp',
            'last_name' => 'Loyee',
        ]);

        return $user->fresh(['role', 'profile']);
    }

    /**
     * @param  list<string>  $slugs
     */
    private function grantPermissions(User $user, array $slugs): void
    {
        $ids = [];
        foreach ($slugs as $slug) {
            $permission = $this->ensureOperationalPermission($slug)
                ?? $this->adminPermission($slug);
            $ids[] = $permission->id;
        }

        app(UserPermissionService::class)->syncOverrides(
            $user,
            array_fill_keys($ids, true)
        );
    }

    private function adminRole(string $slug): Role
    {
        $portal = Portal::query()->firstOrCreate(
            ['code' => PortalCode::ADMIN->value],
            [
                'uuid' => (string) Str::uuid(),
                'name' => 'Admin',
                'is_active' => true,
            ],
        );

        return Role::query()->firstOrCreate(
            [
                'portal_id' => $portal->id,
                'slug' => $slug,
            ],
            [
                'uuid' => UuidService::generate(),
                'company_id' => null,
                'name' => Str::headline($slug),
                'description' => $slug,
                'is_system' => true,
            ],
        );
    }

    private function ensureManagementPermissions(): void
    {
        foreach (EmployeeService::MANAGEMENT_PERMISSION_SLUGS as $slug) {
            $permission = $this->ensureOperationalPermission($slug);
            if ($permission) {
                DB::table('role_permissions')->insertOrIgnore([
                    'role_id' => $this->superAdminRole->id,
                    'permission_id' => $permission->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    private function ensureOperationalPermission(string $slug): ?Permission
    {
        $portal = Portal::query()->where('code', PortalCode::ADMIN->value)->first();
        if ($portal === null) {
            return null;
        }

        return Permission::query()->firstOrCreate(
            [
                'portal_id' => $portal->id,
                'slug' => $slug,
            ],
            [
                'uuid' => UuidService::generate(),
                'module' => 'Test',
                'group' => 'Test',
                'name' => $slug,
                'description' => null,
                'sort_order' => 10,
            ],
        );
    }

    private function adminPermission(string $slug): Permission
    {
        $permission = $this->ensureOperationalPermission($slug);
        $this->assertNotNull($permission);

        return $permission;
    }
}
