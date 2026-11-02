<?php

namespace Tests\Feature\LoadTest;

use App\Services\LoadTest\LoadTestActiveAccountGuard;
use App\Services\LoadTest\LoadTestOrderWorkflow;
use App\Services\LoadTest\LoadTestOrdersGenerator;
use App\Services\LoadTest\LoadTestParticipantProvisioner;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\Portal;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Order\OrderService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

/**
 * Active reseller and supplier selection for the load-test generator.
 *
 * The schema exists only in SQLite :memory:. These tests do not open dropshipping.
 */
class LoadTestActiveAccountTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.driver' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null,
            'database.connections.mysql.database' => ':memory:',
            'database.connections.mysql.url' => null,
        ]);

        foreach (array_keys(config('database.connections')) as $name) {
            DB::purge($name);
        }

        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertNotSame('dropshipping', DB::connection()->getDatabaseName());

        Schema::create('portals', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
        });
        Schema::create('companies', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('portal_id')->nullable();
            $table->string('status')->nullable();
            $table->timestamp('deleted_at')->nullable();
        });
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('user_type')->nullable();
            $table->string('status')->nullable();
            $table->string('email')->nullable();
            $table->timestamp('deleted_at')->nullable();
        });
        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->string('legacy_order_number')->nullable();
            $table->string('status')->nullable();
        });
        Schema::create('reseller_market_access', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('market_id');
        });
        Schema::create('reseller_supplier_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('reseller_id');
            $table->unsignedBigInteger('supplier_id');
        });

        DB::table('portals')->insert([
            ['id' => 1, 'code' => 'RESELLER'],
            ['id' => 2, 'code' => 'SUPPLIER'],
        ]);
    }

    public function test_inactive_reseller_is_refused_before_the_order_is_created(): void
    {
        $this->insertCompany(20, 1, 'ACTIVE');
        $this->insertUser(10, 20, 'OWNER', 'SUSPENDED');
        $this->insertCompany(40, 2, 'ACTIVE');
        $this->insertUser(39, 40, 'OWNER', 'ACTIVE');

        $this->expectOrderWasNotCreated();

        try {
            $this->workflow()->advance(
                $this->spec(4001, 39),
                ['lk_filler' => $this->reseller(10, 20)],
                [],
                $this->market(),
                new User,
                'oct2026a',
            );
            $this->fail('An inactive reseller was accepted for a new load-test order.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('order sequence 4001', $exception->getMessage());
            $this->assertStringContainsString('The selected reseller is not active.', $exception->getMessage());
            $this->assertStringContainsString('Refusing to create the order.', $exception->getMessage());
        }

        $this->assertSame(0, DB::table('orders')->count());
    }

    public function test_inactive_supplier_is_refused_before_the_order_is_created(): void
    {
        $this->insertActiveReseller(10, 20);
        $this->insertCompany(40, 2, 'ACTIVE');
        $this->insertUser(39, 40, 'OWNER', 'SUSPENDED');
        DB::table('reseller_supplier_assignments')->insert([
            'reseller_id' => 10,
            'supplier_id' => 39,
        ]);

        $this->expectOrderWasNotCreated();

        try {
            $this->workflow()->advance(
                $this->spec(4002, 39),
                ['lk_filler' => $this->reseller(10, 20)],
                [],
                $this->market(),
                new User,
                'oct2026a',
            );
            $this->fail('An inactive supplier was accepted for a new load-test order.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('order sequence 4002', $exception->getMessage());
            $this->assertStringContainsString('The supplier account is not active.', $exception->getMessage());
            $this->assertStringContainsString('Refusing to create the order.', $exception->getMessage());
        }

        $this->assertSame(0, DB::table('orders')->count());
    }

    public function test_supplier_with_an_inactive_company_is_not_eligible(): void
    {
        $this->insertActiveReseller(10, 20);
        $this->insertCompany(40, 2, 'SUSPENDED');
        $this->insertUser(39, 40, 'OWNER', 'ACTIVE');
        DB::table('reseller_supplier_assignments')->insert([
            'reseller_id' => 10,
            'supplier_id' => 39,
        ]);

        $this->expectOrderWasNotCreated();

        try {
            $this->workflow()->advance(
                $this->spec(4003, 39),
                ['lk_filler' => $this->reseller(10, 20)],
                [],
                $this->market(),
                new User,
                'oct2026a',
            );
            $this->fail('A supplier with an inactive company was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('order sequence 4003', $exception->getMessage());
            $this->assertStringContainsString('The selected supplier is not available for assignment.', $exception->getMessage());
            $this->assertStringContainsString('Refusing to create the order.', $exception->getMessage());
        }

        $this->assertSame(0, DB::table('orders')->count());
    }

    public function test_missing_market_or_assignment_is_refused_before_create(): void
    {
        $this->insertCompany(20, 1, 'ACTIVE');
        $this->insertUser(10, 20, 'OWNER', 'ACTIVE');
        $this->insertCompany(40, 2, 'ACTIVE');
        $this->insertUser(39, 40, 'OWNER', 'ACTIVE');
        $this->expectOrderWasNotCreated();

        try {
            $this->workflow()->advance(
                $this->spec(4004, 39),
                ['lk_filler' => $this->reseller(10, 20)],
                [],
                $this->market(),
                new User,
                'oct2026a',
            );
            $this->fail('A reseller without market access was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('order sequence 4004', $exception->getMessage());
            $this->assertStringContainsString('does not have access to the selected market', $exception->getMessage());
            $this->assertStringContainsString('Refusing to create the order.', $exception->getMessage());
        }

        DB::table('reseller_market_access')->insert(['company_id' => 20, 'market_id' => 1]);

        try {
            $this->workflow()->advance(
                $this->spec(4005, 39),
                ['lk_filler' => $this->reseller(10, 20)],
                [],
                $this->market(),
                new User,
                'oct2026a',
            );
            $this->fail('An unassigned supplier was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('order sequence 4005', $exception->getMessage());
            $this->assertStringContainsString('The selected supplier is not assigned to this reseller.', $exception->getMessage());
            $this->assertStringContainsString('Refusing to create the order.', $exception->getMessage());
        }

        $this->assertSame(0, DB::table('orders')->count());
    }

    public function test_existing_inactive_accounts_block_resume_without_reassignment(): void
    {
        $this->insertCompany(20, 1, 'SUSPENDED');
        $this->insertUser(10, 20, 'OWNER', 'ACTIVE');
        $this->insertCompany(21, 1, 'ACTIVE');
        $this->insertUser(11, 21, 'OWNER', 'ACTIVE');
        $this->insertCompany(40, 2, 'ACTIVE');
        $this->insertUser(35, 40, 'OWNER', 'ACTIVE');
        $this->insertCompany(41, 2, 'SUSPENDED');
        $this->insertUser(39, 41, 'OWNER', 'ACTIVE');

        $resellerOrder = $this->persistedAccountOrder(10, 20, 35);
        $supplierOrder = $this->persistedAccountOrder(11, 21, 39);
        $activeOrder = $this->persistedAccountOrder(11, 21, 35);
        $specs = [
            ['sequence' => 4, 'marker' => 'LOADTEST:oct2026a:00004', 'supplier_id' => 35, 'variant_ids' => [8]],
            ['sequence' => 5, 'marker' => 'LOADTEST:oct2026a:00005', 'supplier_id' => 35, 'variant_ids' => [8]],
            ['sequence' => 9, 'marker' => 'LOADTEST:oct2026a:00009', 'supplier_id' => 39, 'variant_ids' => [9]],
        ];

        try {
            app(LoadTestActiveAccountGuard::class)->assertPersistedAccountsActive($specs, [
                'LOADTEST:oct2026a:00004' => $resellerOrder,
                'LOADTEST:oct2026a:00005' => $activeOrder,
                'LOADTEST:oct2026a:00009' => $supplierOrder,
            ]);
            $this->fail('Resume was approved with inactive persisted accounts.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Load-test orders already exist with an inactive reseller or supplier account. Sequences: 4, 9. Refusing to reassign them or resume.',
                $exception->getMessage()
            );
        }

        $this->assertSame(10, $resellerOrder->reseller_id);
        $this->assertSame(20, $resellerOrder->reseller_company_id);
        $this->assertSame(35, $resellerOrder->supplier_id);
        $this->assertSame(39, $supplierOrder->supplier_id);
        $this->assertSame(35, $specs[0]['supplier_id']);
        $this->assertSame([9], $specs[2]['variant_ids']);
        $this->assertSame(0, DB::table('orders')->count());
    }

    public function test_unpersisted_inactive_supplier_bindings_are_released_and_persisted_bindings_stay(): void
    {
        $persisted = $this->persistedAccountOrder(11, 21, 708);
        $specs = [
            ['sequence' => 6821, 'marker' => 'LOADTEST:oct2026a:06821', 'supplier_id' => 708, 'variant_ids' => [3], 'courier' => 'ROYAL'],
            ['sequence' => 2094, 'marker' => 'LOADTEST:oct2026a:02094', 'supplier_id' => 708, 'variant_ids' => [5], 'courier' => 'ROYAL'],
            ['sequence' => 1, 'marker' => 'LOADTEST:oct2026a:00001', 'supplier_id' => 35, 'variant_ids' => [8], 'courier' => 'ROYAL'],
        ];

        $released = (new ReflectionMethod(LoadTestOrdersGenerator::class, 'releaseInactiveUnpersistedBindings'))
            ->invoke(app(LoadTestOrdersGenerator::class), $specs, [
                'LOADTEST:oct2026a:02094' => $persisted,
            ], [35, 39, 718]);

        $this->assertArrayNotHasKey('supplier_id', $released[0]);
        $this->assertArrayNotHasKey('variant_ids', $released[0]);
        $this->assertSame('ROYAL', $released[0]['courier']);
        $this->assertSame(708, $released[1]['supplier_id']);
        $this->assertSame([5], $released[1]['variant_ids']);
        $this->assertSame(708, $persisted->supplier_id);
        $this->assertSame(35, $released[2]['supplier_id']);
        $this->assertSame([8], $released[2]['variant_ids']);
    }

    public function test_existing_active_enum_status_resumes_without_string_conversion(): void
    {
        $this->insertCompany(20, 1, 'ACTIVE');
        $this->insertUser(10, 20, 'OWNER', 'ACTIVE');
        DB::table('users')->where('id', 10)->update([
            'email' => 'loadtest.oct2026a.lk_aug_parent@example.test',
        ]);
        DB::table('reseller_market_access')->insert([
            'company_id' => 20,
            'market_id' => 1,
        ]);
        $this->insertCompany(40, 2, 'ACTIVE');
        $this->insertUser(39, 40, 'OWNER', 'ACTIVE');
        DB::table('reseller_supplier_assignments')->insert([
            'reseller_id' => 10,
            'supplier_id' => 39,
        ]);

        $loaded = User::query()->find(10);
        $supplier = User::query()->find(39);
        $this->assertInstanceOf(UserStatus::class, $loaded->status);
        $this->assertSame(UserStatus::ACTIVE, $loaded->status);
        $this->assertInstanceOf(UserStatus::class, $supplier->status);
        $this->assertSame(UserStatus::ACTIVE, $supplier->status);

        $resumed = (new ReflectionMethod(LoadTestParticipantProvisioner::class, 'ensureReseller'))
            ->invoke(
                app(LoadTestParticipantProvisioner::class),
                'oct2026a',
                ['key' => 'lk_aug_parent', 'market' => 'lk', 'exception' => false, 'parent' => null],
                1,
                new Market,
                new Portal,
                new User,
            );

        $this->assertInstanceOf(User::class, $resumed);
        $this->assertSame(10, (int) $resumed->id);
        $this->assertSame(UserStatus::ACTIVE, $resumed->status);
        $this->assertSame('ACTIVE', DB::table('users')->where('id', 10)->value('status'));

        app(LoadTestActiveAccountGuard::class)->assertEligibleForNewOrder(
            $this->spec(3951, 39),
            $resumed,
            $supplier,
            $this->market(),
        );

        $this->assertSame([39], app(LoadTestActiveAccountGuard::class)->activeSupplierIds([39, 10]));
        $this->assertSame(0, DB::table('orders')->count());
    }

    private function expectOrderWasNotCreated(): void
    {
        $orders = Mockery::mock(OrderService::class);
        $orders->shouldReceive('create')->never();
        $this->app->instance(OrderService::class, $orders);
    }

    private function workflow(): LoadTestOrderWorkflow
    {
        return app(LoadTestOrderWorkflow::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function spec(int $sequence, int $supplierId): array
    {
        return [
            'sequence' => $sequence,
            'marker' => 'LOADTEST:oct2026a:'.str_pad((string) $sequence, 5, '0', STR_PAD_LEFT),
            'reseller_key' => 'lk_filler',
            'supplier_id' => $supplierId,
            'status' => 'PENDING',
            'market' => 'lk',
        ];
    }

    private function reseller(int $id, int $companyId): User
    {
        $user = new User;
        $user->id = $id;
        $user->company_id = $companyId;
        $user->exists = true;

        return $user;
    }

    private function market(): Market
    {
        $market = new Market;
        $market->id = 1;
        $market->exists = true;

        return $market;
    }

    private function insertActiveReseller(int $userId, int $companyId): void
    {
        $this->insertCompany($companyId, 1, 'ACTIVE');
        $this->insertUser($userId, $companyId, 'OWNER', 'ACTIVE');
        DB::table('reseller_market_access')->insert([
            'company_id' => $companyId,
            'market_id' => 1,
        ]);
    }

    private function insertCompany(int $id, int $portalId, string $status): void
    {
        DB::table('companies')->insert([
            'id' => $id,
            'portal_id' => $portalId,
            'status' => $status,
            'deleted_at' => null,
        ]);
    }

    private function insertUser(int $id, int $companyId, string $type, string $status): void
    {
        DB::table('users')->insert([
            'id' => $id,
            'company_id' => $companyId,
            'user_type' => $type,
            'status' => $status,
            'email' => 'account'.$id.'@example.test',
            'deleted_at' => null,
        ]);
    }

    private function persistedAccountOrder(int $resellerId, int $companyId, int $supplierId): Order
    {
        $order = new Order;
        $order->reseller_id = $resellerId;
        $order->reseller_company_id = $companyId;
        $order->supplier_id = $supplierId;

        return $order;
    }
}
