<?php

namespace Tests\Support;

use App\Models\User;
use Feeder\Core\Enums\OrderSource;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\Permission;
use Feeder\Core\Models\Portal;
use Feeder\Core\Models\Role;
use Feeder\Core\Services\UuidService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDO;

/**
 * Isolated schema and factories for Admin dashboard tests.
 *
 * Never uses the shared dropshipping database.
 */
trait BuildsAdminDashboardFixtures
{
    private const ISOLATED_MYSQL_DATABASE = 'dropshipping_admin_dashboard_sales_test';

    private Portal $portal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useIsolatedDatabase();
        $this->createSchema();
        config([
            'app.timezone' => 'UTC',
            'cache.default' => 'array',
        ]);
        Cache::flush();
        Carbon::setTestNow(Carbon::parse('2026-06-17 15:30:00', 'UTC'));

        $this->portal = Portal::query()->create([
            'uuid' => UuidService::generate(),
            'code' => PortalCode::ADMIN->value,
            'name' => 'Admin',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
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
        $pdo->exec(
            'CREATE DATABASE IF NOT EXISTS `'.self::ISOLATED_MYSQL_DATABASE.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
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
            $table->string('name')->nullable();
            $table->string('logo_uuid')->nullable();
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
            $table->string('uuid')->nullable();
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('profile_photo')->nullable();
            $table->string('profile_photo_uuid', 10)->nullable();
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

        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->nullable();
            $table->string('order_number')->nullable();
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
            $table->unsignedBigInteger('cca_id')->nullable();
            $table->decimal('customer_payable_amount', 15, 2)->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->timestamps();
        });

        $this->createProductSchema();
        $this->createFinancialSchema();
    }

    private function createProductSchema(): void
    {
        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->nullable();
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('files', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('product_images', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('file_id')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
        });

        Schema::create('order_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedInteger('quantity')->default(1);
            $table->decimal('unit_selling_price', 15, 2)->nullable();
            $table->decimal('unit_cost_snapshot', 15, 2)->nullable();
            $table->decimal('line_selling_total', 15, 2)->nullable();
            $table->timestamps();
        });
    }

    private function createFinancialSchema(): void
    {
        Schema::create('markets', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('currencies', function (Blueprint $table): void {
            $table->id();
            $table->string('iso_code', 3);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('order_status_histories', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->string('to_status', 30);
            $table->text('reason')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('courier_receipt_imports', function (Blueprint $table): void {
            $table->id();
            $table->string('status', 20);
            $table->timestamp('confirmed_at')->nullable();
        });

        Schema::create('courier_remittance_applications', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id')->unique();
            $table->decimal('gross_remittance_amount', 15, 2)->nullable();
            $table->decimal('courier_charge_amount', 15, 2)->nullable();
            $table->decimal('net_remittance_amount', 15, 2)->nullable();
            $table->char('currency_code', 3)->nullable();
            $table->date('business_date')->nullable();
            $table->timestamp('applied_at')->nullable();
        });

        Schema::create('order_payment_submissions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->string('method');
            $table->string('review_status');
            $table->decimal('amount', 15, 2)->nullable();
        });

        foreach (['supplier', 'reseller'] as $side) {
            Schema::create($side.'_settlement_batches', function (Blueprint $table): void {
                $table->id();
                $table->timestamp('voided_at')->nullable();
            });

            Schema::create($side.'_settlement_invoices', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('batch_id');
                $table->string('instruction_status');
                $table->string('payment_status')->nullable();
                $table->unsignedBigInteger('effective_payment_id')->nullable();
                $table->decimal('total', 15, 2);
            });

            Schema::create($side.'_payments', function (Blueprint $table): void {
                $table->id();
                $table->string('entry_type', 20);
                $table->unsignedBigInteger('invoice_id');
                $table->string('currency_code_snapshot', 3);
                $table->decimal('amount', 15, 2);
                $table->timestamp('confirmed_at')->nullable();
            });
        }

        Schema::create('reseller_settlement_invoice_lines', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('invoice_id');
            $table->unsignedBigInteger('order_id');
            $table->decimal('service_charge_snapshot', 15, 2);
            $table->string('currency_code_snapshot', 3);
        });

        Schema::create('introducer_bonus_monthly_batches', function (Blueprint $table): void {
            $table->id();
            $table->decimal('payable_total', 15, 2);
        });

        Schema::create('introducer_bonus_payments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('batch_id')->unique();
            $table->string('currency_code_snapshot', 3);
            $table->decimal('amount', 15, 2);
            $table->date('paid_on');
        });
    }

    /**
     * @param  list<string>  $permissionSlugs
     */
    private function makeAdmin(array $permissionSlugs): User
    {
        $role = Role::query()->create([
            'uuid' => UuidService::generate(),
            'portal_id' => $this->portal->id,
            'company_id' => null,
            'name' => 'Admin Manager',
            'slug' => 'admin-dashboard-'.Str::lower(Str::random(6)),
            'is_system' => false,
        ]);

        foreach ($permissionSlugs as $index => $slug) {
            $permission = Permission::query()->create([
                'uuid' => UuidService::generate(),
                'portal_id' => $this->portal->id,
                'module' => 'Dashboard',
                'group' => 'Dashboard',
                'name' => $slug,
                'slug' => $slug,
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
            'email' => 'admin-dashboard-'.Str::uuid().'@feeder.local',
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
            'status' => 'ACTIVE',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeOrder(OrderStatus $status, string $createdAt, array $overrides = []): Order
    {
        $order = Order::query()->create(array_merge([
            'order_number' => 'ORD-'.Str::upper(Str::random(6)),
            'source' => OrderSource::MANUAL,
            'status' => $status,
            'market_code_snapshot' => 'lk',
            'currency_code_snapshot' => 'LKR',
            'reseller_id' => 1,
            'reseller_company_id' => 1,
            'supplier_id' => 1,
            'customer_payable_amount' => 100,
            'cca_id' => null,
        ], $overrides));

        $order->forceFill([
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ])->save();

        return $order->fresh();
    }
}
