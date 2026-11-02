<?php

namespace Tests\Feature\Settlement;

use App\Models\User;
use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\ResellerDebtObligation;
use Feeder\Core\Services\UuidService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Mockery;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

/**
 * Authorization and read-only behaviour for Reseller Minus Report.
 */
class AdminResellerMinusReportTest extends TestCase
{
    use UsesMysqlTestDatabase;

    /** @var list<string> */
    private array $allowedPermissions = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpMysqlTestDatabase();
        config(['cache.default' => 'array']);
    }

    protected function tearDown(): void
    {
        $this->tearDownMysqlTestDatabase();

        parent::tearDown();
    }

    public function test_authorized_reseller_settlement_payments_view_can_open_minus_report(): void
    {
        $this->allowPermissions(['settlements.resellers.payments.view', 'dashboard.view']);

        $this->actingAs($this->makeAdminUser())
            ->get(route('settlements.resellers.minus-report'))
            ->assertOk()
            ->assertSee('Reseller Minus Report')
            ->assertSee('Debt obligations')
            ->assertSee('never mutates outstanding balances');
    }

    public function test_unauthorized_users_cannot_access_minus_report(): void
    {
        $this->allowPermissions(['dashboard.view']);

        $this->actingAs($this->makeAdminUser())
            ->get(route('settlements.resellers.minus-report'))
            ->assertForbidden();
    }

    public function test_orders_view_does_not_grant_minus_report_access(): void
    {
        $this->allowPermissions(['dashboard.view', 'orders.view']);

        $this->actingAs($this->makeAdminUser())
            ->get(route('settlements.resellers.minus-report'))
            ->assertForbidden();
    }

    public function test_supplier_settlement_permissions_do_not_grant_minus_report_access(): void
    {
        $this->allowPermissions([
            'dashboard.view',
            'settlements.suppliers.view',
            'settlements.suppliers.generate',
            'settlements.suppliers.lock',
            'settlements.suppliers.payments.record',
        ]);

        $this->actingAs($this->makeAdminUser())
            ->get(route('settlements.resellers.minus-report'))
            ->assertForbidden();
    }

    public function test_reseller_settlement_view_alone_does_not_grant_minus_report(): void
    {
        $this->allowPermissions(['dashboard.view', 'settlements.resellers.view']);

        $this->actingAs($this->makeAdminUser())
            ->get(route('settlements.resellers.minus-report'))
            ->assertForbidden();
    }

    public function test_repeated_report_requests_do_not_create_records(): void
    {
        $this->allowPermissions(['settlements.resellers.payments.view', 'dashboard.view']);

        $beforeCount = ResellerDebtObligation::query()->count();
        $admin = $this->makeAdminUser();

        $this->actingAs($admin)->get(route('settlements.resellers.minus-report'))->assertOk();
        $this->actingAs($admin)->get(route('settlements.resellers.minus-report'))->assertOk();

        $this->assertSame($beforeCount, ResellerDebtObligation::query()->count());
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

    private function makeAdminUser(): User
    {
        return User::query()->create([
            'uuid' => app(UuidService::class)->generate(),
            'email' => 'admin-minus-'.Str::lower(Str::random(6)).'@feeder.local',
            'phone' => '070'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::EMPLOYEE->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);
    }
}
