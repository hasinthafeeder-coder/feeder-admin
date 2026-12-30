<?php

namespace Tests\Feature\Report;

use App\Models\User;
use App\Services\Report\DeliveryServicesReportService;
use Feeder\Core\Authorization\Menu\Menu;
use Feeder\Core\Authorization\Menu\MenuItem;
use Feeder\Core\Authorization\Services\MenuService;
use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Permission;
use Feeder\Core\Models\Portal;
use Feeder\Core\Models\Role;
use Feeder\Core\Services\Courier\Performance\CourierPerformanceScope;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\BuildsCourierPerformanceFixtures;
use Tests\Support\SetsUpMarketData;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

/**
 * Runs against the shared dropshipping database inside a rolled-back
 * transaction. Assertions target couriers created by each test, and
 * diagnostics are compared as deltas, so existing rows do not affect results.
 */
class DeliveryServicesReportTest extends TestCase
{
    use BuildsCourierPerformanceFixtures;
    use SetsUpMarketData;
    use UsesMysqlTestDatabase;

    /** @var list<string> */
    private array $allowedPermissions = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpMysqlTestDatabase();
        $this->seedMarketLookups();
        config(['cache.default' => 'array']);
    }

    protected function tearDown(): void
    {
        $this->tearDownMysqlTestDatabase();

        parent::tearDown();
    }

    public function test_report_aggregates_across_resellers_and_excludes_every_test_order_marker(): void
    {
        $lk = $this->marketByCode('lk');
        $service = app(DeliveryServicesReportService::class);
        $baseline = $service->report($lk->id, null)['summary']['diagnostics'];

        $first = $this->makeCourierFixtureReseller([]);
        $second = $this->makeCourierFixtureReseller([]);
        $courier = $this->makeCourierFixture('Global Courier');
        $testOnly = $this->makeCourierFixture('Test Only Courier');

        $this->makeOutcomeOrders(3, $first, $lk, $courier, OrderStatus::DELIVERED);
        $this->makeOutcomeOrder($first, $lk, $courier, OrderStatus::DELIVERED, ['legacy_order_number' => 'LEGACY-1001']);
        $this->makeOutcomeOrders(2, $second, $lk, $courier, OrderStatus::RETURNED);
        $this->makeOutcomeOrder($second, $lk, $courier, OrderStatus::RETURNED, ['after_hours' => true]);
        $this->makeOutcomeOrder($second, $lk, null, OrderStatus::DELIVERED);

        foreach (CourierPerformanceScope::TEST_ORDER_MARKER_PREFIXES as $index => $prefix) {
            $legacy = static fn (string $suffix): array => ['legacy_order_number' => $prefix.$suffix.$index];

            $this->makeOutcomeOrder($first, $lk, $courier, OrderStatus::DELIVERED, $legacy('D'));
            $this->makeOutcomeOrder($second, $lk, $courier, OrderStatus::RETURNED, $legacy('R'));
            $this->makeOutcomeOrder($second, $lk, $testOnly, OrderStatus::DELIVERED, $legacy('T'));
            $this->makeOutcomeOrder($first, $lk, null, OrderStatus::RETURNED, $legacy('U'));
            $this->makeOutcomeOrder($first, $lk, $courier, OrderStatus::DELIVERED, $legacy('N') + ['delivered_at' => null]);
        }

        $report = $service->report($lk->id, null);
        $rows = collect($report['summary']['couriers'])->keyBy('courier_id');

        $row = $rows->get($courier['courier']->id);
        $this->assertNotNull($row);
        $this->assertSame(4, $row['delivered']);
        $this->assertSame(2, $row['failed']);
        $this->assertSame(1, $row['excluded']['after_hours']);
        $this->assertSame(66.7, $row['success_rate']);

        $this->assertFalse($rows->has($testOnly['courier']->id));
        $this->assertNotContains($testOnly['courier']->id, array_column($report['courier_options'], 'courier_id'));
        foreach ($report['districts'] as $district) {
            $this->assertNotContains($testOnly['courier']->id, array_column($district['couriers'], 'courier_id'));
        }

        $diagnostics = $report['summary']['diagnostics'];
        $this->assertSame($baseline['undated_outcomes'], $diagnostics['undated_outcomes']);
        $this->assertSame($baseline['unattributed_outcomes'] + 1, $diagnostics['unattributed_outcomes']);

        $this->expectException(ValidationException::class);
        $service->report($lk->id, $testOnly['courier']->id);
    }

    public function test_market_filter_separates_markets_and_rejects_unknown_markets(): void
    {
        $reseller = $this->makeCourierFixtureReseller([], ['lk', 'my']);
        $courier = $this->makeCourierFixture('Market Filter Courier');
        $this->makeOutcomeOrders(2, $reseller, $this->marketByCode('lk'), $courier, OrderStatus::DELIVERED);
        $this->makeOutcomeOrders(3, $reseller, $this->marketByCode('my'), $courier, OrderStatus::RETURNED);

        $service = app(DeliveryServicesReportService::class);
        $courierId = $courier['courier']->id;

        $lkRow = collect($service->report($this->marketByCode('lk')->id, null)['summary']['couriers'])->firstWhere('courier_id', $courierId);
        $myRow = collect($service->report($this->marketByCode('my')->id, $courierId)['summary']['couriers'])->firstWhere('courier_id', $courierId);

        $this->assertSame([2, 0], [$lkRow['delivered'], $lkRow['failed']]);
        $this->assertSame([0, 3], [$myRow['delivered'], $myRow['failed']]);

        $admin = $this->makeAdminUser(UserType::SUPER_ADMIN);
        $this->actingAs($admin)
            ->from(route('dashboard'))
            ->get(route('reports.delivery-services', ['market_id' => 999999999]))
            ->assertSessionHasErrors('market_id');
    }

    public function test_page_renders_courier_district_and_city_breakdowns_for_super_admin(): void
    {
        $lk = $this->marketByCode('lk');
        $reseller = $this->makeCourierFixtureReseller([]);
        $courier = $this->makeCourierFixture('Rendered Courier', 'Kandy', 'Rendered Kandy City');
        $this->makeOutcomeOrders(2, $reseller, $lk, $courier, OrderStatus::DELIVERED);

        $admin = $this->makeAdminUser(UserType::SUPER_ADMIN);

        $this->actingAs($admin)
            ->get(route('reports.delivery-services', ['market_id' => $lk->id, 'courier_id' => $courier['courier']->id]))
            ->assertOk()
            ->assertSee('Delivery Services Report')
            ->assertSee('Rendered Courier')
            ->assertSee('Rendered Kandy City')
            ->assertSee('Kandy');
    }

    public function test_totals_row_shows_no_rank_badge_and_diagnostics_state_their_date_scopes(): void
    {
        $lk = $this->marketByCode('lk');
        $reseller = $this->makeCourierFixtureReseller([]);
        $courier = $this->makeCourierFixture('Totals Row Courier');
        $this->makeOutcomeOrders(2, $reseller, $lk, $courier, OrderStatus::DELIVERED);

        $html = $this->actingAs($this->makeAdminUser(UserType::SUPER_ADMIN))
            ->get(route('reports.delivery-services', ['market_id' => $lk->id]))
            ->assertOk()
            ->getContent();
        $text = preg_replace('/\s+/', ' ', $html);

        $this->assertSame(1, preg_match('#<tbody>(.*?)</tbody>\s*<tfoot>(.*?)</tfoot>#s', $html, $table));
        $this->assertStringContainsString('Totals Row Courier', $table[1]);
        $this->assertStringContainsString('Insufficient sample', $table[1]);
        $this->assertStringNotContainsString('Insufficient sample', $table[2]);
        $this->assertStringContainsString('<span class="text-body">—</span>', $table[2]);

        $this->assertStringContainsString('without an outcome date (any period)', $text);
        $this->assertStringContainsString(
            'delivered or returned within the last '.CourierPerformanceScope::WINDOW_DAYS.' days without a courier shipment',
            $text,
        );
    }

    public function test_access_requires_delivery_services_permission_with_super_admin_bypass_unchanged(): void
    {
        $this->assertTrue(Route::has('reports.delivery-services'));
        $this->get(route('reports.delivery-services'))->assertRedirect(route('login'));

        $superAdmin = $this->makeAdminUser(UserType::SUPER_ADMIN);
        $this->assertTrue($superAdmin->hasPermission(DeliveryServicesReportService::PERMISSION));
        $this->actingAs($superAdmin)->get(route('reports.delivery-services'))->assertOk();

        $without = $this->makeAdminUser(UserType::EMPLOYEE, []);
        $this->actingAs($without)->get(route('reports.delivery-services'))->assertForbidden();

        $viewOnly = $this->makeAdminUser(UserType::EMPLOYEE, ['reports.view']);
        $this->actingAs($viewOnly)->get(route('reports.delivery-services'))->assertForbidden();

        $permitted = $this->makeAdminUser(UserType::EMPLOYEE, ['reports.view', DeliveryServicesReportService::PERMISSION]);
        $this->actingAs($permitted)->get(route('reports.delivery-services'))->assertOk();
    }

    public function test_menu_shows_delivery_services_report_only_with_permission(): void
    {
        $admin = $this->makeAdminUser(UserType::SUPER_ADMIN);

        $this->allowPermissions(['dashboard.view', 'reports.view']);
        $this->assertNotContains('Delivery Services Report', $this->menuTitles(app(MenuService::class)->getForUser($admin)));
        $this->assertNotContains('Report & Analytics', $this->menuTitles(app(MenuService::class)->getForUser($admin)));

        $this->allowPermissions(['dashboard.view', 'reports.view', DeliveryServicesReportService::PERMISSION]);
        $titles = $this->menuTitles(app(MenuService::class)->getForUser($admin));
        $this->assertContains('Report & Analytics', $titles);
        $this->assertContains('Delivery Services Report', $titles);
    }

    /**
     * @param  list<string>  $permissionSlugs
     */
    private function makeAdminUser(UserType $type, array $permissionSlugs = []): User
    {
        $user = User::query()->create([
            'uuid' => (string) Str::uuid(),
            'email' => 'dsr-'.Str::uuid().'@feeder.local',
            'password' => Hash::make('password'),
            'user_type' => $type->value,
            'status' => UserStatus::ACTIVE->value,
            'is_master_reseller' => false,
            'introducer_bonus_target_exception' => false,
        ]);

        if ($type === UserType::SUPER_ADMIN) {
            return $user;
        }

        $portal = Portal::query()->where('code', PortalCode::ADMIN->value)->firstOrFail();
        $role = Role::query()->create([
            'uuid' => (string) Str::uuid(),
            'portal_id' => $portal->id,
            'slug' => 'dsr-role-'.Str::lower(Str::random(8)),
            'name' => 'Delivery Report Test Role',
            'description' => 'Test',
            'is_system' => false,
        ]);

        foreach ($permissionSlugs as $slug) {
            $permission = Permission::query()->firstOrCreate(
                ['portal_id' => $portal->id, 'slug' => $slug],
                [
                    'uuid' => strtoupper(Str::random(10)),
                    'module' => 'Reports',
                    'group' => 'Report & Analytics',
                    'name' => $slug,
                    'sort_order' => 1,
                ]
            );
            $role->permissions()->syncWithoutDetaching([$permission->id]);
        }

        $user->forceFill(['role_id' => $role->id])->save();

        return $user->fresh();
    }

    /**
     * @param  list<string>  $permissions
     */
    private function allowPermissions(array $permissions): void
    {
        $this->allowedPermissions = $permissions;
        $permissionService = \Mockery::mock(PermissionService::class);
        $permissionService->shouldReceive('hasPermission')
            ->andReturnUsing(fn ($user, string $permission): bool => in_array($permission, $this->allowedPermissions, true));
        $permissionService->shouldReceive('hasAnyPermission')
            ->andReturnUsing(fn ($user, array $permissions): bool => collect($permissions)->intersect($this->allowedPermissions)->isNotEmpty());
        $permissionService->shouldReceive('hasAllPermissions')
            ->andReturnUsing(fn ($user, array $permissions): bool => collect($permissions)->diff($this->allowedPermissions)->isEmpty());
        $this->app->instance(PermissionService::class, $permissionService);
    }

    /**
     * @return list<string>
     */
    private function menuTitles(Menu $menu): array
    {
        $titles = [];
        $collect = static function (array $items) use (&$collect, &$titles): void {
            /** @var MenuItem $item */
            foreach ($items as $item) {
                $titles[] = $item->getTitle();
                $collect($item->getChildren());
            }
        };

        foreach ($menu->getSections() as $section) {
            $collect($section->getItems());
        }

        return $titles;
    }
}
