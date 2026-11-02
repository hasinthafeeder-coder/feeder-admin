<?php

namespace Tests\Feature\Menu;

use App\Models\User;
use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Services\UuidService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Mockery;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

class AdminPhase2bMenuTest extends TestCase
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

    public function test_admin_sidebar_shows_phase_2b_courier_payment_and_settlement_items(): void
    {
        $this->allowPermissions([
            'dashboard.view',
            'orders.view',
            'settlements.suppliers.view',
            'settlements.resellers.view',
        ]);

        $this->actingAs($this->makeAdmin())
            ->get(route('payments.courier.update'))
            ->assertOk()
            ->assertSee('Courier Payment Update')
            ->assertSee('Supplier Settlement')
            ->assertSee('Payment Batches')
            ->assertSee('Supplier Payments')
            ->assertDontSee('Settlement Batches')
            ->assertDontSee('Supplier Bank Accounts')
            ->assertDontSee('Bank Exports')
            ->assertSee('Reseller Settlement')
            ->assertDontSee('Courier Payment Generate')
            ->assertDontSee('Supplier Payouts')
            ->assertDontSee('Reseller Payouts')
            ->assertDontSee('Order Payments');
    }

    public function test_phase_2b_admin_menu_targets_load(): void
    {
        $this->allowPermissions([
            'orders.view',
            'settlements.suppliers.view',
            'settlements.resellers.view',
        ]);

        $admin = $this->makeAdmin();

        $this->actingAs($admin)
            ->get(route('payments.courier.update'))
            ->assertOk()
            ->assertSee('Courier Payment Update')
            ->assertSee('Upload Courier Payment File')
            ->assertDontSee('Coming soon');

        $this->actingAs($admin)
            ->get(route('settlements.suppliers'))
            ->assertOk()
            ->assertSee('Payment Batches')
            ->assertDontSee('Settlement Batches')
            ->assertDontSee('Coming soon');

        // Reseller Payment Batches HTTP rendering requires reseller_settlement_*
        // migrations on the shared DB; route registration is asserted here until
        // those migrations are approved and applied.
        $this->assertTrue(
            Route::has('settlements.resellers.batches'),
            'Reseller Payment Batches route must remain registered.'
        );
        $this->assertTrue(Route::has('settlements.resellers.plus-report'));
        $this->assertTrue(Route::has('settlements.resellers.minus-report'));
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
            'uuid' => UuidService::generate(),
            'company_id' => null,
            'email' => 'admin-menu-'.Str::uuid().'@feeder.local',
            'phone' => '071'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);
    }
}
