<?php

namespace Tests\Feature\Menu;

use App\Models\User;
use App\Services\Dashboard\AdminDashboardBestSellerService;
use App\Services\Dashboard\AdminDashboardDailyMetricsService;
use App\Services\Dashboard\AdminDashboardOrdersOverviewService;
use App\Services\Dashboard\AdminDashboardPendingSellersService;
use App\Services\Dashboard\AdminDashboardProfitService;
use App\Services\Dashboard\AdminDashboardSellerRankingService;
use App\Services\Dashboard\AdminDashboardSupplierDetailsService;
use App\Services\Dashboard\AdminDashboardTopProductsService;
use App\Services\Dashboard\AdminDashboardTotalSalesService;
use Feeder\Core\Authorization\Menu\AdminMenu;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Permission;
use Feeder\Core\Models\Portal;
use Feeder\Core\Models\Role;
use Feeder\Core\Services\UuidService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDO;
use Tests\TestCase;

/**
 * Isolated Admin sidebar visibility for Supplier Settlement.
 *
 * Uses a dedicated SQLite/MySQL test database — never the shared dropshipping DB.
 */
class AdminSupplierSettlementMenuVisibilityTest extends TestCase
{
    private const ISOLATED_MYSQL_DATABASE = 'dropshipping_admin_settlement_menu_test';

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureIsolatedDatabase();
        $this->createIsolatedSchema();
        config(['cache.default' => 'array']);
        $this->stubDashboardFigures();
    }

    /**
     * These tests only read the sidebar, so the dashboard figures need no tables here.
     */
    private function stubDashboardFigures(): void
    {
        $this->mock(AdminDashboardTotalSalesService::class)
            ->shouldReceive('chart')->andReturn(['period_label' => 'All Time', 'labels' => []]);
        $this->mock(AdminDashboardDailyMetricsService::class)
            ->shouldReceive('metrics')->andReturn(array_fill_keys([
                'paid_orders_value',
                'paid_orders_count',
                'money_received_orders',
                'return_orders',
                'company_bonus',
                'collected_service_charge',
                'today_sales',
                'today_orders',
            ], ['value' => '0', 'note' => null]));
        $this->mock(AdminDashboardOrdersOverviewService::class)
            ->shouldReceive('overview')->andReturn([
                'pending' => 0,
                'confirmed' => 0,
                'dispatched' => 0,
                'progress' => 0,
                'growth_text' => '',
            ]);
        $this->mock(AdminDashboardBestSellerService::class)
            ->shouldReceive('bestSeller')->andReturnNull();
        $this->mock(AdminDashboardPendingSellersService::class)
            ->shouldReceive('summary')->andReturn(['total' => 0, 'new_this_week' => 0, 'sellers' => []]);
        $emptyTable = new LengthAwarePaginator([], 0, 6);
        $this->mock(AdminDashboardTopProductsService::class)
            ->shouldReceive('products')->andReturn($emptyTable);
        $this->mock(AdminDashboardSellerRankingService::class)
            ->shouldReceive('ranking')->andReturn($emptyTable);
        $this->mock(AdminDashboardSupplierDetailsService::class)
            ->shouldReceive('suppliers')->andReturn($emptyTable);
        $this->mock(AdminDashboardProfitService::class)
            ->shouldReceive('chart')->andReturn(['period_label' => 'Last Month', 'labels' => [], 'series' => []]);
    }

    public function test_manager_with_settlement_view_sees_supplier_settlement_menu_on_admin_sidebar(): void
    {
        $manager = $this->makeManagerWithPermissions([
            'dashboard.view',
            'settlements.suppliers.view',
        ]);

        $this->actingAs($manager)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('SETTLEMENTS', false)
            ->assertSee('Supplier Settlement')
            ->assertSee('Payment Batches')
            ->assertSee('Supplier Payments')
            ->assertSee('href="'.route('settlements.suppliers.batches').'"', false)
            ->assertSee('href="'.route('settlements.suppliers.payments').'"', false)
            ->assertDontSee('Reseller Settlement')
            ->assertSee('Dashboard');
    }

    public function test_super_admin_sees_supplier_settlement_menu_on_admin_sidebar(): void
    {
        $superAdmin = $this->makeSuperAdmin();

        $this->actingAs($superAdmin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Supplier Settlement')
            ->assertSee('Payment Batches')
            ->assertSee('Supplier Payments')
            ->assertSee('Reseller Settlement')
            ->assertSee('Courier Payment Update')
            ->assertSee('Dashboard');
    }

    public function test_user_without_settlement_view_does_not_see_supplier_settlement_menu(): void
    {
        $manager = $this->makeManagerWithPermissions([
            'dashboard.view',
            'orders.view',
        ]);

        $this->actingAs($manager)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('Supplier Settlement')
            ->assertDontSee('Payment Batches')
            ->assertDontSee('Supplier Payments')
            ->assertDontSee('Reseller Settlement')
            ->assertSee('Courier Payment Update')
            ->assertSee('Dashboard');
    }

    public function test_user_with_reseller_settlement_view_sees_reseller_settlement_menu_without_orders_view(): void
    {
        $manager = $this->makeManagerWithPermissions([
            'dashboard.view',
            'settlements.resellers.view',
        ]);

        $this->actingAs($manager)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Reseller Settlement')
            ->assertDontSee('Supplier Settlement')
            ->assertSee('Dashboard');
    }

    public function test_supplier_settlement_menu_targets_valid_existing_index_route(): void
    {
        $this->assertTrue(Route::has('settlements.suppliers'));
        $this->assertTrue(Route::has('settlements.suppliers.batches'));
        $this->assertTrue(Route::has('settlements.suppliers.payments'));

        $supplierSettlement = null;
        foreach (AdminMenu::build()->getSections() as $section) {
            foreach ($section->getItems() as $item) {
                if ($item->getTitle() === 'Supplier Settlement') {
                    $supplierSettlement = $item;
                    break 2;
                }
            }
        }

        $this->assertNotNull($supplierSettlement);
        $this->assertSame('settlements.suppliers', $supplierSettlement->getRoute());
        $this->assertSame('settlements.suppliers.view', $supplierSettlement->getPermission());
    }

    public function test_user_without_settlement_view_cannot_access_settlement_pages(): void
    {
        $manager = $this->makeManagerWithPermissions([
            'dashboard.view',
            'orders.view',
        ]);

        $this->actingAs($manager)
            ->get(route('settlements.suppliers'))
            ->assertForbidden();
    }

    /**
     * @param  list<string>  $permissionSlugs
     */
    private function makeManagerWithPermissions(array $permissionSlugs): User
    {
        $portal = $this->adminPortal();

        $role = Role::query()->create([
            'uuid' => UuidService::generate(),
            'portal_id' => $portal->id,
            'company_id' => null,
            'name' => 'Admin Manager',
            'slug' => 'manager-'.Str::lower(Str::random(6)),
            'description' => 'Test manager',
            'is_system' => false,
        ]);

        foreach ($permissionSlugs as $index => $slug) {
            $permission = Permission::query()->create([
                'uuid' => UuidService::generate(),
                'portal_id' => $portal->id,
                'module' => str_starts_with($slug, 'settlements.') ? 'Settlements' : 'General',
                'group' => str_starts_with($slug, 'settlements.') ? 'Supplier Settlement' : 'General',
                'name' => $slug,
                'slug' => $slug,
                'description' => null,
                'sort_order' => ($index + 1) * 10,
            ]);

            DB::table('role_permissions')->insert([
                'role_id' => $role->id,
                'permission_id' => $permission->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => null,
            'role_id' => $role->id,
            'email' => 'manager-menu-'.Str::uuid().'@feeder.local',
            'phone' => '071'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::EMPLOYEE->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);
    }

    private function makeSuperAdmin(): User
    {
        $portal = $this->adminPortal();

        $role = Role::query()->create([
            'uuid' => UuidService::generate(),
            'portal_id' => $portal->id,
            'company_id' => null,
            'name' => 'Super Admin',
            'slug' => 'super-admin-'.Str::lower(Str::random(6)),
            'description' => 'Test super admin',
            'is_system' => true,
        ]);

        return User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => null,
            'role_id' => $role->id,
            'email' => 'super-menu-'.Str::uuid().'@feeder.local',
            'phone' => '071'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);
    }

    private function adminPortal(): Portal
    {
        return Portal::query()->firstOrCreate(
            ['code' => 'ADMIN'],
            [
                'uuid' => UuidService::generate(),
                'name' => 'Admin',
            ]
        );
    }

    private function configureIsolatedDatabase(): void
    {
        if (extension_loaded('pdo_sqlite')) {
            config([
                'database.default' => 'sqlite',
                'database.connections.sqlite.database' => ':memory:',
                'database.connections.sqlite.prefix' => '',
                'database.connections.sqlite.foreign_key_constraints' => true,
            ]);
            DB::purge('sqlite');
            DB::reconnect('sqlite');

            $this->assertSame(':memory:', (string) config('database.connections.sqlite.database'));

            return;
        }

        $this->ensureIsolatedMysqlDatabaseExists();

        config([
            'database.default' => 'mysql',
            'database.connections.mysql.url' => null,
            'database.connections.mysql.host' => env('DB_HOST', '127.0.0.1'),
            'database.connections.mysql.port' => env('DB_PORT', '3306'),
            'database.connections.mysql.database' => self::ISOLATED_MYSQL_DATABASE,
            'database.connections.mysql.username' => env('DB_USERNAME', 'root'),
            'database.connections.mysql.password' => env('DB_PASSWORD', 'admin'),
        ]);
        DB::purge('mysql');
        DB::reconnect('mysql');

        $this->assertSame(
            self::ISOLATED_MYSQL_DATABASE,
            (string) config('database.connections.mysql.database')
        );
        $this->assertNotSame('dropshipping', (string) config('database.connections.mysql.database'));
    }

    private function ensureIsolatedMysqlDatabaseExists(): void
    {
        $host = (string) env('DB_HOST', '127.0.0.1');
        $port = (string) env('DB_PORT', '3306');
        $username = (string) env('DB_USERNAME', 'root');
        $password = (string) env('DB_PASSWORD', 'admin');

        $pdo = new PDO(
            "mysql:host={$host};port={$port}",
            $username,
            $password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );

        $database = self::ISOLATED_MYSQL_DATABASE;
        $pdo->exec(
            "CREATE DATABASE IF NOT EXISTS `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
        );
    }

    private function createIsolatedSchema(): void
    {
        Schema::disableForeignKeyConstraints();
        foreach ([
            'user_permissions',
            'role_permissions',
            'permissions',
            'courier_tickets',
            'user_profiles',
            'users',
            'roles',
            'portals',
        ] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::enableForeignKeyConstraints();

        Schema::create('portals', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->nullable();
            $table->string('code')->nullable();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->nullable();
            $table->unsignedBigInteger('portal_id');
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('name')->nullable();
            $table->string('slug')->nullable();
            $table->text('description')->nullable();
            $table->boolean('is_system')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('role_id')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('password')->nullable();
            $table->string('user_type')->nullable();
            $table->string('status')->nullable();
            $table->timestamp('phone_verified_at')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('courier_tickets', function (Blueprint $table) {
            $table->id();
            $table->string('status');
            $table->timestamps();
        });

        Schema::create('user_profiles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 10)->nullable();
            $table->unsignedBigInteger('portal_id');
            $table->string('module')->nullable();
            $table->string('group')->nullable();
            $table->string('name')->nullable();
            $table->string('slug')->nullable();
            $table->text('description')->nullable();
            $table->unsignedInteger('sort_order')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('role_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->unsignedBigInteger('permission_id');
            $table->timestamps();
            $table->unique(['role_id', 'permission_id']);
        });

        Schema::create('user_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('permission_id');
            $table->boolean('allowed')->default(true);
            $table->timestamps();
            $table->unique(['user_id', 'permission_id']);
        });
    }
}
