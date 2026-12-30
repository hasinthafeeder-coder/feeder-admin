<?php

namespace Tests\Feature\Dashboard;

use App\Models\User;
use Feeder\Core\Authorization\Menu\Menu;
use Feeder\Core\Authorization\Menu\MenuItem;
use Feeder\Core\Authorization\Menu\MenuSection;
use Feeder\Core\Authorization\Services\MenuService;
use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Portal;
use Feeder\Core\Models\Role;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

/**
 * The prototype uses no data source, so these tests use unsaved users and no database.
 */
class DashboardTestPageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The real menu counts live records for its badges.
        $menu = new Menu;
        $menu->addSection(MenuSection::make('MAIN')->items([
            MenuItem::make('Dashboard')->icon('dashboard')->route('dashboard'),
        ]));
        $menuService = Mockery::mock(MenuService::class);
        $menuService->shouldReceive('getForUser')->andReturn($menu);
        $this->app->instance(MenuService::class, $menuService);
    }

    public function test_guest_is_sent_to_login(): void
    {
        $this->get('/dashboard-test')->assertRedirect(route('login'));
    }

    public function test_super_admin_sees_every_section_without_any_query(): void
    {
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $response = $this->actingAs($this->user(UserType::SUPER_ADMIN))->get('/dashboard-test');

        $response->assertOk()
            ->assertSee('DEMO / PREVIEW')
            ->assertSee('Illustrative figures only — not connected to live financial records.')
            ->assertSee('href="'.route('dashboard-test').'"', false)
            ->assertSeeInOrder([
                'Business Intelligence',
                'id="dbtActionsTitle"',
                'id="dbtKpisTitle"',
                'id="dbtMoneyTitle"',
                'id="dbtEarningsTitle"',
                'id="dbtPipelineTitle"',
                'id="dbtTrendsTitle"',
                'id="dbtCouriersTitle"',
                'id="dbtSuppliersTitle"',
                'id="dbtResellersTitle"',
                'id="dbtStockTitle"',
                'id="dbtHealthTitle"',
            ], false);

        $this->assertSame([], $queries);
    }

    public function test_admin_employee_with_dashboard_and_finance_access_is_forbidden(): void
    {
        $granted = ['dashboard.view', 'finance.overview.view', 'orders.view'];
        $permissions = Mockery::mock(PermissionService::class);
        $permissions->shouldReceive('hasPermission')
            ->andReturnUsing(static fn ($user, string $slug): bool => in_array($slug, $granted, true));
        $this->app->instance(PermissionService::class, $permissions);

        $employee = $this->user(UserType::EMPLOYEE);

        $this->assertTrue($employee->hasPermission('dashboard.view'));
        $this->assertFalse($employee->can('dashboard-test.preview'));
        $this->actingAs($employee)->get('/dashboard-test')->assertForbidden();
    }

    private function user(UserType $type): User
    {
        $portal = (new Portal)->forceFill(['id' => 1, 'code' => PortalCode::ADMIN->value]);
        $role = (new Role)->forceFill(['id' => 1, 'portal_id' => 1, 'slug' => 'dashboard-test-role']);
        $role->setRelation('portal', $portal);

        $user = (new User)->forceFill([
            'id' => 1,
            'email' => 'dashboard-test@feeder.local',
            'user_type' => $type->value,
            'status' => UserStatus::ACTIVE->value,
        ]);
        $user->setRelation('role', $role);
        $user->setRelation('company', null);
        $user->setRelation('profile', null);

        return $user;
    }
}
