<?php

namespace Tests\Feature\Order;

use App\Models\User;
use App\Services\Order\AdminOrderListService;
use Feeder\Core\Enums\CompanyStatus;
use Feeder\Core\Enums\OrderSource;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\ShipmentStatus;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\Courier;
use Feeder\Core\Models\Currency;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\Permission;
use Feeder\Core\Models\Portal;
use Feeder\Core\Models\Role;
use Feeder\Core\Models\Shipment;
use Feeder\Core\Models\UserProfile;
use Feeder\Core\Services\UuidService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDO;
use Tests\TestCase;

/**
 * Admin All Orders against an isolated database.
 *
 * Never uses the shared dropshipping database.
 */
class AdminAllOrdersTest extends TestCase
{
    private const ISOLATED_MYSQL_DATABASE = 'dropshipping_admin_all_orders_test';

    private Portal $portal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useIsolatedDatabase();
        $this->createSchema();
        config(['cache.default' => 'array']);
        Cache::flush();

        $this->portal = Portal::query()->create([
            'uuid' => UuidService::generate(),
            'code' => PortalCode::ADMIN->value,
            'name' => 'Admin',
        ]);
    }

    public function test_active_connection_is_not_the_shared_dropshipping_database(): void
    {
        $database = strtolower((string) DB::connection()->getDatabaseName());

        $this->assertNotSame('dropshipping', $database);
        $this->assertNotSame('', $database);
        $this->assertSame(
            DB::connection()->getName(),
            (string) config('database.default')
        );
    }

    public function test_admin_lists_live_orders_across_companies_without_ownership_scope(): void
    {
        $north = $this->makeCompany('North Reseller Co');
        $south = $this->makeCompany('South Reseller Co');
        $supplierCompany = $this->makeCompany('Harbor Supplier Co');
        $northReseller = $this->makeParty($north, 'Nimal', 'Fernando');
        $southReseller = $this->makeParty($south, 'South', 'Owner');
        $supplier = $this->makeParty($supplierCompany, 'Harbor', 'Owner');
        $market = $this->makeMarket('Sri Lanka', 'lk', 'LKR');
        $courier = $this->makeCourier('Royal Test Courier');

        $admin = $this->makeAdmin(['orders.view'], $north->id);

        $delivered = $this->makeOrder($northReseller, $supplier, $market, OrderStatus::DELIVERED, [
            'order_number' => 'ORD-LIVE',
            'legacy_order_number' => 'LEG-100',
            'customer_name_snapshot' => 'Nimal Perera',
            'primary_phone_snapshot' => '0775550199',
            'customer_payable_amount' => 250,
            'courier_fee_amount' => 888.88,
            'company_commission_amount' => 313131.31,
            'created_at' => Carbon::parse('2026-10-22 14:30:00'),
        ]);
        $this->makeShipment($delivered, $courier, 'WB-ADMIN-1', 'EXT-SECRET-REF');

        $this->makeOrder($southReseller, $supplier, $market, OrderStatus::PENDING, [
            'order_number' => 'ORD-SOUTH',
            'customer_name_snapshot' => 'South Customer',
            'customer_payable_amount' => 80,
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->actingAs($admin)
            ->get(route('orders.index'));

        $response->assertOk()
            ->assertSee('All Orders')
            ->assertSee('href="'.route('orders.index').'"', false)
            ->assertSee('ORD-LIVE')
            ->assertSee('LEG-100')
            ->assertSee('North Reseller Co')
            ->assertSee('Harbor Supplier Co')
            ->assertSee('South Reseller Co')
            ->assertSee('ORD-SOUTH')
            ->assertSee('Sri Lanka · LKR')
            ->assertSee('Nimal Perera')
            ->assertSee('LKR 250.00')
            ->assertSee('Delivered')
            ->assertSee('Pending')
            ->assertSee('Royal Test Courier')
            ->assertSee('WB-ADMIN-1')
            ->assertSee('Oct 22, 2026')
            ->assertDontSee('0775550199')
            ->assertDontSee('888.88')
            ->assertDontSee('313131.31')
            ->assertDontSee('777.77')
            ->assertDontSee('EXT-SECRET-REF')
            ->assertDontSee('data-mock-orders', false)
            ->assertDontSee('Coming soon');

        $queries = DB::getQueryLog();
        $shipmentQueries = 0;

        foreach ($queries as $query) {
            $sql = (string) $query['query'];
            $this->assertStringNotContainsString('reseller_company_id', $sql);

            if (preg_match('/from\s+["`]?shipments["`]?/i', $sql) === 1) {
                $shipmentQueries++;
            }
        }

        $this->assertSame(1, $shipmentQueries);
    }

    public function test_status_filter_limits_rows_and_summary_counts_stay_on_the_same_dataset(): void
    {
        $company = $this->makeCompany('Count Reseller Co');
        $reseller = $this->makeParty($company, 'Count', 'Owner');
        $market = $this->makeMarket('Sri Lanka', 'lk', 'LKR');
        $admin = $this->makeAdmin(['orders.view']);

        $this->makeOrder($reseller, null, $market, OrderStatus::DELIVERED, [
            'order_number' => 'ORD-DELIVERED',
            'customer_name_snapshot' => 'Delivered Customer',
            'customer_payable_amount' => 10,
        ]);
        $this->makeOrder($reseller, null, $market, OrderStatus::PENDING, [
            'order_number' => 'ORD-PENDING',
            'customer_name_snapshot' => 'Pending Customer',
            'customer_payable_amount' => 20,
        ]);

        $this->actingAs($admin)
            ->get(route('orders.index', ['status' => OrderStatus::DELIVERED->value]))
            ->assertOk()
            ->assertSee('ORD-DELIVERED')
            ->assertDontSee('ORD-PENDING')
            ->assertSee('Delivered')
            ->assertSee('Pending')
            ->assertSeeInOrder(['All', '2'])
            ->assertSee('>1<', false);
    }

    public function test_search_matches_order_number_customer_phone_and_waybill_without_showing_the_phone(): void
    {
        $company = $this->makeCompany('Search Reseller Co');
        $reseller = $this->makeParty($company, 'Search', 'Owner');
        $market = $this->makeMarket('Sri Lanka', 'lk', 'LKR');
        $courier = $this->makeCourier('Search Courier');
        $admin = $this->makeAdmin(['orders.view']);

        $matched = $this->makeOrder($reseller, null, $market, OrderStatus::DISPATCHED, [
            'order_number' => 'ORD-FIND',
            'legacy_order_number' => 'LEG-FIND',
            'customer_name_snapshot' => 'Kamal Silva',
            'primary_phone_snapshot' => '0775550199',
            'customer_payable_amount' => 40,
        ]);
        $this->makeShipment($matched, $courier, 'WB-FIND-9', null);
        $this->makeOrder($reseller, null, $market, OrderStatus::PENDING, [
            'order_number' => 'ORD-OTHER',
            'customer_name_snapshot' => 'Other Person',
            'customer_payable_amount' => 40,
        ]);

        $adminUser = $admin;

        $this->actingAs($adminUser)
            ->get(route('orders.index', ['search' => 'ORD-FIND']))
            ->assertOk()
            ->assertSee('ORD-FIND')
            ->assertDontSee('ORD-OTHER');

        $this->actingAs($adminUser)
            ->get(route('orders.index', ['search' => 'Kamal Silva']))
            ->assertOk()
            ->assertSee('ORD-FIND')
            ->assertDontSee('ORD-OTHER');

        $phoneSearch = $this->actingAs($adminUser)
            ->get(route('orders.index', ['search' => '0775550199']));
        $phoneSearch->assertOk()
            ->assertSee('ORD-FIND')
            ->assertDontSee('ORD-OTHER');
        $this->assertSame(1, preg_match('/<tr[^>]*data-order-number="ORD-FIND".*?<\/tr>/s', $phoneSearch->getContent(), $phoneRow));
        $this->assertStringNotContainsString('0775550199', $phoneRow[0]);

        $this->actingAs($adminUser)
            ->get(route('orders.index', ['search' => 'WB-FIND-9']))
            ->assertOk()
            ->assertSee('ORD-FIND')
            ->assertSee('WB-FIND-9')
            ->assertDontSee('ORD-OTHER');

        $this->actingAs($adminUser)
            ->get(route('orders.index', ['search' => 'LEG-FIND']))
            ->assertOk()
            ->assertSee('ORD-FIND')
            ->assertDontSee('ORD-OTHER');
    }

    public function test_market_reseller_and_supplier_filters_are_applied_on_the_server(): void
    {
        $north = $this->makeCompany('Filter North Co');
        $south = $this->makeCompany('Filter South Co');
        $supplierA = $this->makeCompany('Filter Supplier A');
        $supplierB = $this->makeCompany('Filter Supplier B');
        $northReseller = $this->makeParty($north, 'North', 'Filter');
        $southReseller = $this->makeParty($south, 'South', 'Filter');
        $supplierUserA = $this->makeParty($supplierA, 'Supplier', 'A');
        $supplierUserB = $this->makeParty($supplierB, 'Supplier', 'B');
        $lanka = $this->makeMarket('Sri Lanka', 'lk', 'LKR');
        $malaysia = $this->makeMarket('Malaysia', 'my', 'MYR');
        $admin = $this->makeAdmin(['orders.view']);

        $this->makeOrder($northReseller, $supplierUserA, $lanka, OrderStatus::CONFIRMED, [
            'order_number' => 'ORD-NORTH-LK',
            'customer_payable_amount' => 15,
        ]);
        $this->makeOrder($southReseller, $supplierUserB, $malaysia, OrderStatus::CONFIRMED, [
            'order_number' => 'ORD-SOUTH-MY',
            'customer_payable_amount' => 15,
        ]);

        $this->actingAs($admin)
            ->get(route('orders.index', ['market_id' => $lanka->id]))
            ->assertOk()
            ->assertSee('ORD-NORTH-LK')
            ->assertDontSee('ORD-SOUTH-MY');

        $this->actingAs($admin)
            ->get(route('orders.index', ['reseller_id' => $southReseller->id]))
            ->assertOk()
            ->assertSee('ORD-SOUTH-MY')
            ->assertDontSee('ORD-NORTH-LK');

        $this->actingAs($admin)
            ->get(route('orders.index', ['supplier_id' => $supplierUserA->id]))
            ->assertOk()
            ->assertSee('ORD-NORTH-LK')
            ->assertDontSee('ORD-SOUTH-MY');
    }

    public function test_pagination_is_server_side_and_summary_counts_cover_every_page(): void
    {
        $company = $this->makeCompany('Page Reseller Co');
        $reseller = $this->makeParty($company, 'Page', 'Owner');
        $market = $this->makeMarket('Sri Lanka', 'lk', 'LKR');
        $admin = $this->makeAdmin(['orders.view']);

        for ($index = 1; $index <= AdminOrderListService::PER_PAGE + 1; $index++) {
            $this->makeOrder($reseller, null, $market, OrderStatus::PRINT, [
                'order_number' => sprintf('ORD-PAGE-%02d', $index),
                'customer_name_snapshot' => 'Page Customer '.$index,
                'customer_payable_amount' => 5,
                'created_at' => Carbon::parse('2026-10-01 00:00:00')->addMinutes($index),
            ]);
        }

        $first = $this->actingAs($admin)->get(route('orders.index'));
        $first->assertOk()
            ->assertSee('ORD-PAGE-16')
            ->assertDontSee('ORD-PAGE-01')
            ->assertSee('Showing 1 to 15')
            ->assertSee('of 16 entries')
            ->assertSee('page=2', false);

        $second = $this->actingAs($admin)->get(route('orders.index', ['page' => 2]));
        $second->assertOk()
            ->assertSee('ORD-PAGE-01')
            ->assertDontSee('ORD-PAGE-16')
            ->assertSee('Showing 16 to 16')
            ->assertSee('of 16 entries');

        $this->assertGreaterThanOrEqual(2, substr_count($second->getContent(), '>16<'));
    }

    public function test_missing_supplier_shipment_market_and_amount_render_without_invented_values(): void
    {
        $company = $this->makeCompany('Bare Reseller Co');
        $reseller = $this->makeParty($company, 'Bare', 'Owner');
        $draft = $this->makeCourier('Draft Courier');
        $admin = $this->makeAdmin(['orders.view']);

        $this->makeOrder($reseller, null, null, OrderStatus::HOLD, [
            'order_number' => 'ORD-BARE',
            'customer_name_snapshot' => null,
            'customer_payable_amount' => null,
            'market_id' => null,
            'currency_id' => null,
            'market_code_snapshot' => null,
            'currency_code_snapshot' => null,
            'draft_courier_id' => $draft->id,
        ]);

        $response = $this->actingAs($admin)
            ->get(route('orders.index', ['search' => 'ORD-BARE']));

        $response->assertOk()
            ->assertSee('ORD-BARE')
            ->assertSee('Hold')
            ->assertSee('Draft Courier')
            ->assertDontSee('No orders found.');

        $html = $response->getContent();
        $this->assertMatchesRegularExpression(
            '/data-order-number="ORD-BARE"[^>]*data-supplier=""[^>]*data-courier="Draft Courier"[^>]*data-waybill=""[^>]*data-amount=""/',
            $html
        );
        $this->assertStringNotContainsString('data-waybill="WB-', $html);
    }

    public function test_orders_index_requires_authentication_and_orders_view(): void
    {
        $this->get(route('orders.index'))
            ->assertRedirect(route('login'));

        $employee = $this->makeAdmin(['dashboard.view']);

        $this->actingAs($employee)
            ->get(route('orders.index'))
            ->assertForbidden();
    }

    public function test_unknown_status_is_rejected(): void
    {
        $admin = $this->makeAdmin(['orders.view']);

        $this->actingAs($admin)
            ->from(route('orders.index'))
            ->get(route('orders.index', ['status' => 'FULFILLMENT']))
            ->assertRedirect(route('orders.index'))
            ->assertSessionHasErrors('status');
    }

    private function useIsolatedDatabase(): void
    {
        if (extension_loaded('pdo_sqlite')) {
            config([
                'database.default' => 'sqlite',
                'database.connections.sqlite.database' => ':memory:',
                'database.connections.sqlite.prefix' => '',
                'database.connections.sqlite.foreign_key_constraints' => false,
            ]);
            DB::purge('sqlite');
            DB::reconnect('sqlite');
        } else {
            $this->assertNotSame('dropshipping', self::ISOLATED_MYSQL_DATABASE);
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
        }

        $activeDatabase = strtolower((string) DB::connection()->getDatabaseName());

        $this->assertNotSame('dropshipping', $activeDatabase);
        $this->assertNotSame('', $activeDatabase);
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

    private function createSchema(): void
    {
        Schema::dropAllTables();

        Schema::create('portals', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->nullable();
            $table->string('code')->nullable();
            $table->string('name')->nullable();
            $table->timestamps();
        });

        Schema::create('companies', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->nullable();
            $table->unsignedBigInteger('portal_id')->nullable();
            $table->unsignedBigInteger('owner_user_id')->nullable();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->nullable();
            $table->unsignedBigInteger('portal_id')->nullable();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('name')->nullable();
            $table->string('slug')->nullable();
            $table->text('description')->nullable();
            $table->boolean('is_system')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->nullable();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('role_id')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('password')->nullable();
            $table->string('user_type')->nullable();
            $table->string('status')->nullable();
            $table->timestamp('phone_verified_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('user_profiles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->nullable();
            $table->unsignedBigInteger('portal_id')->nullable();
            $table->string('module')->nullable();
            $table->string('group')->nullable();
            $table->string('name')->nullable();
            $table->string('slug')->nullable();
            $table->text('description')->nullable();
            $table->unsignedInteger('sort_order')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('role_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id');
            $table->unsignedBigInteger('permission_id');
            $table->timestamps();
        });

        Schema::create('user_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('permission_id');
            $table->boolean('allowed')->default(true);
            $table->timestamps();
        });

        Schema::create('currencies', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->nullable();
            $table->string('iso_code')->nullable();
            $table->string('symbol')->nullable();
            $table->unsignedTinyInteger('decimal_places')->default(2);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('markets', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->nullable();
            $table->string('name')->nullable();
            $table->string('code')->nullable();
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('couriers', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->nullable();
            $table->string('code')->nullable();
            $table->string('name')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->nullable();
            $table->string('order_number')->nullable();
            $table->string('legacy_order_number')->nullable();
            $table->string('source')->nullable();
            $table->string('order_type')->nullable();
            $table->string('status')->nullable();
            $table->unsignedBigInteger('market_id')->nullable();
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->string('market_code_snapshot')->nullable();
            $table->string('currency_code_snapshot')->nullable();
            $table->unsignedBigInteger('reseller_id')->nullable();
            $table->unsignedBigInteger('reseller_company_id')->nullable();
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('draft_courier_id')->nullable();
            $table->string('customer_name_snapshot')->nullable();
            $table->string('primary_phone_snapshot')->nullable();
            $table->decimal('customer_payable_amount', 15, 2)->nullable();
            $table->decimal('courier_fee_amount', 15, 2)->nullable();
            $table->decimal('company_commission_amount', 15, 2)->nullable();
            $table->timestamps();
        });

        Schema::create('shipments', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->nullable();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->unsignedBigInteger('courier_id')->nullable();
            $table->string('tracking_number')->nullable();
            $table->string('external_booking_ref')->nullable();
            $table->decimal('weight_snapshot', 12, 3)->nullable();
            $table->decimal('courier_fee_snapshot', 15, 2)->nullable();
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->string('status')->nullable();
            $table->timestamp('booked_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * @param  list<string>  $permissionSlugs
     */
    private function makeAdmin(array $permissionSlugs, ?int $companyId = null): User
    {
        $role = Role::query()->create([
            'uuid' => UuidService::generate(),
            'portal_id' => $this->portal->id,
            'company_id' => null,
            'name' => 'Admin Manager',
            'slug' => 'admin-orders-'.Str::lower(Str::random(6)),
            'description' => 'Admin orders test',
            'is_system' => false,
        ]);

        foreach ($permissionSlugs as $index => $slug) {
            $permission = Permission::query()->create([
                'uuid' => UuidService::generate(),
                'portal_id' => $this->portal->id,
                'module' => 'Orders',
                'group' => 'Orders',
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
            'company_id' => $companyId,
            'role_id' => $role->id,
            'email' => 'admin-orders-'.Str::uuid().'@feeder.local',
            'phone' => '071'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::EMPLOYEE->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);
    }

    private function makeCompany(string $name): Company
    {
        return Company::query()->create([
            'uuid' => UuidService::generate(),
            'portal_id' => $this->portal->id,
            'name' => $name,
            'email' => Str::slug($name).'-'.Str::lower(Str::random(4)).'@feeder.local',
            'phone' => '077'.random_int(1000000, 9999999),
            'status' => CompanyStatus::ACTIVE->value,
        ]);
    }

    private function makeParty(Company $company, string $firstName, string $lastName): User
    {
        $user = User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => $company->id,
            'email' => Str::lower($firstName).'-'.Str::uuid().'@feeder.local',
            'phone' => '076'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::OWNER->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);

        UserProfile::query()->create([
            'user_id' => $user->id,
            'first_name' => $firstName,
            'last_name' => $lastName,
        ]);

        return $user;
    }

    private function makeMarket(string $name, string $code, string $currencyCode): Market
    {
        $currency = Currency::query()->create([
            'code' => $currencyCode,
            'iso_code' => $currencyCode,
            'symbol' => $currencyCode,
            'decimal_places' => 2,
        ]);

        return Market::query()->create([
            'uuid' => UuidService::generate(),
            'name' => $name,
            'code' => $code,
            'currency_id' => $currency->id,
            'is_active' => true,
        ]);
    }

    private function makeCourier(string $name): Courier
    {
        return Courier::query()->create([
            'code' => Str::lower(Str::random(8)),
            'name' => $name,
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeOrder(
        User $reseller,
        ?User $supplier,
        ?Market $market,
        OrderStatus $status,
        array $overrides = [],
    ): Order {
        $createdAt = $overrides['created_at'] ?? now();
        unset($overrides['created_at']);

        $order = Order::query()->create(array_merge([
            'order_number' => 'ORD-'.Str::upper(Str::random(6)),
            'source' => OrderSource::MANUAL,
            'status' => $status,
            'market_id' => $market?->id,
            'currency_id' => $market?->currency_id,
            'market_code_snapshot' => $market?->code,
            'currency_code_snapshot' => $market ? Currency::query()->find($market->currency_id)?->iso_code : null,
            'reseller_id' => $reseller->id,
            'reseller_company_id' => $reseller->company_id,
            'supplier_id' => $supplier?->id,
            'customer_name_snapshot' => 'Customer',
            'customer_payable_amount' => 100,
        ], $overrides));

        $order->forceFill([
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ])->save();

        return $order->fresh();
    }

    private function makeShipment(Order $order, Courier $courier, ?string $trackingNumber, ?string $externalRef): Shipment
    {
        return Shipment::query()->create([
            'order_id' => $order->id,
            'supplier_id' => $order->supplier_id,
            'courier_id' => $courier->id,
            'tracking_number' => $trackingNumber,
            'external_booking_ref' => $externalRef,
            'weight_snapshot' => 0.5,
            'courier_fee_snapshot' => 777.77,
            'currency_id' => $order->currency_id,
            'status' => ShipmentStatus::BOOKED,
            'booked_at' => now(),
        ]);
    }
}
