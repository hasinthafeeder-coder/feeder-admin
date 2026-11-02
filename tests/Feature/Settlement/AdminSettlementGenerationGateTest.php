<?php

namespace Tests\Feature\Settlement;

use App\Services\Settlement\AdminSettlementGenerationGate;
use App\Services\Settlement\AdminSupplierDailySettlementGenerationService;
use App\Services\Settlement\AdminSupplierSettlementManualGenerationService;
use Feeder\Core\Services\Settlement\SupplierSettlementDailyBatchProcessor;
use Feeder\Core\Support\MarketBusinessDateResolver;
use Feeder\Core\Support\MoneyNormalizer;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/**
 * Overlap-lock behaviour for Admin settlement generation and the shared
 * scheduler mutex. Uses the array cache only. Does not run settlement
 * processors or touch the shared dropshipping database.
 */
class AdminSettlementGenerationGateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null,
            'cache.default' => 'array',
        ]);

        foreach (array_keys(config('database.connections')) as $name) {
            DB::purge($name);
        }

        Cache::flush();
    }

    public function test_successful_callback_releases_the_lock_for_a_later_attempt(): void
    {
        $gate = new AdminSettlementGenerationGate;
        $name = AdminSupplierDailySettlementGenerationService::LOCK_NAME;

        $first = $gate->attempt($name, 60, fn (): array => $this->ok('first'));
        $second = $gate->attempt($name, 60, fn (): array => $this->ok('second'));

        $this->assertSame('success', $first['outcome']);
        $this->assertSame('first', $first['message']);
        $this->assertSame('success', $second['outcome']);
        $this->assertSame('second', $second['message']);
        $this->assertTrue(Cache::lock($name, 1)->get());
        Cache::lock($name, 1)->forceRelease();
    }

    public function test_exception_inside_callback_still_releases_the_lock(): void
    {
        $gate = new AdminSettlementGenerationGate;
        $name = AdminSupplierDailySettlementGenerationService::LOCK_NAME;

        try {
            $gate->attempt($name, 60, static function (): array {
                throw new RuntimeException('generation exploded');
            });
            $this->fail('Expected the generation exception to bubble after lock release.');
        } catch (RuntimeException $exception) {
            $this->assertSame('generation exploded', $exception->getMessage());
        }

        $retry = $gate->attempt($name, 60, fn (): array => $this->ok('after-exception'));

        $this->assertSame('success', $retry['outcome']);
        $this->assertSame('after-exception', $retry['message']);
    }

    public function test_concurrent_holder_with_live_owner_meta_is_reported_busy(): void
    {
        $gate = new AdminSettlementGenerationGate;
        $name = AdminSupplierDailySettlementGenerationService::LOCK_NAME;
        $lock = Cache::lock($name, 60);

        $this->assertTrue($lock->get());
        AdminSettlementGenerationGate::publishOwnerMeta($name, 60, 'admin-test');

        try {
            $result = $gate->attempt($name, 60, fn (): array => $this->ok('should-not-run'));
        } finally {
            $lock->release();
            AdminSettlementGenerationGate::clearOwnerMeta($name);
        }

        $this->assertSame('busy', $result['outcome']);
        $this->assertStringContainsString('already running', $result['message']);
    }

    public function test_lock_without_owner_meta_is_treated_busy_not_force_released(): void
    {
        $gate = new AdminSettlementGenerationGate;
        $name = AdminSupplierDailySettlementGenerationService::LOCK_NAME;
        $orphan = Cache::lock($name, 60);

        $this->assertTrue($orphan->get());

        try {
            $result = $gate->attempt($name, 60, fn (): array => $this->ok('should-not-run'));

            $this->assertSame('busy', $result['outcome']);
            $this->assertStringContainsString('already running', $result['message']);
            $this->assertFalse(Cache::lock($name, 1)->get(), 'Live lock without meta must not be force-released.');
        } finally {
            $orphan->release();
        }
    }

    public function test_stale_lock_with_dead_owner_pid_is_recovered(): void
    {
        $gate = new AdminSettlementGenerationGate;
        $name = AdminSupplierDailySettlementGenerationService::LOCK_NAME;
        $orphan = Cache::lock($name, 60);

        $this->assertTrue($orphan->get());
        Cache::put(AdminSettlementGenerationGate::ownerMetaKey($name), [
            'owner' => $orphan->owner(),
            'pid' => 2147483646,
            'started_at' => gmdate('c'),
            'source' => 'admin',
        ], 60);

        $result = $gate->attempt($name, 60, fn (): array => $this->ok('pid-recovered'));

        $this->assertSame('success', $result['outcome']);
        $this->assertSame('pid-recovered', $result['message']);
    }

    public function test_supplier_lock_name_is_stable_and_matches_schedule_mutex(): void
    {
        $service = new AdminSupplierDailySettlementGenerationService(
            Mockery::mock(SupplierSettlementDailyBatchProcessor::class),
            Mockery::mock(AdminSupplierSettlementManualGenerationService::class),
            app(MarketBusinessDateResolver::class),
            new AdminSettlementGenerationGate,
            new MoneyNormalizer,
        );

        $this->assertSame(AdminSupplierDailySettlementGenerationService::LOCK_NAME, $service->lockName());

        $event = collect(app(Schedule::class)->events())->first(
            static fn ($scheduled): bool => str_contains(
                (string) ($scheduled->command ?? ''),
                AdminSupplierDailySettlementGenerationService::COMMAND,
            ),
        );

        $this->assertNotNull($event);
        $this->assertSame(AdminSupplierDailySettlementGenerationService::LOCK_NAME, $event->mutexName());
    }

    public function test_admin_generation_is_busy_while_scheduler_mutex_is_held(): void
    {
        $name = AdminSupplierDailySettlementGenerationService::LOCK_NAME;
        $processor = Mockery::mock(SupplierSettlementDailyBatchProcessor::class);
        $processor->shouldReceive('process')->never();
        $service = new AdminSupplierDailySettlementGenerationService(
            $processor,
            Mockery::mock(AdminSupplierSettlementManualGenerationService::class),
            app(MarketBusinessDateResolver::class),
            new AdminSettlementGenerationGate,
            new MoneyNormalizer,
        );

        // Mirror CacheEventMutex / withoutOverlapping: Cache::lock(shared name).
        $scheduleLock = Cache::lock($name, AdminSupplierDailySettlementGenerationService::LOCK_SECONDS);
        $this->assertTrue($scheduleLock->get());
        AdminSettlementGenerationGate::publishOwnerMeta(
            $name,
            AdminSupplierDailySettlementGenerationService::LOCK_SECONDS,
            'schedule',
        );

        try {
            $actor = new \Feeder\Core\Models\User;
            $actor->forceFill(['id' => 7, 'email' => 'gate@example.test', 'user_type' => 'SUPER_ADMIN']);
            $actor->exists = true;

            $daily = $service->generate($actor);
            $eligible = $service->generateEligible($actor);
        } finally {
            $scheduleLock->release();
            AdminSettlementGenerationGate::clearOwnerMeta($name);
        }

        $this->assertSame('busy', $daily['outcome']);
        $this->assertSame('busy', $eligible['outcome']);
        $this->assertStringContainsString('already running', $daily['message']);
        $this->assertStringContainsString('already running', $eligible['message']);
    }

    public function test_scheduler_mutex_cannot_acquire_while_admin_gate_holds_the_lock(): void
    {
        $name = AdminSupplierDailySettlementGenerationService::LOCK_NAME;
        $gate = new AdminSettlementGenerationGate;
        $schedulerAcquiredDuringAdmin = null;

        $gate->attempt($name, 60, function () use ($name, &$schedulerAcquiredDuringAdmin): array {
            $schedulerAcquiredDuringAdmin = Cache::lock($name, 60)->get();

            return $this->ok('admin-running');
        });

        $this->assertFalse($schedulerAcquiredDuringAdmin);
        $this->assertTrue(Cache::lock($name, 1)->get());
        Cache::lock($name, 1)->forceRelease();
    }

    public function test_admin_failure_releases_shared_lock_so_scheduler_can_acquire(): void
    {
        $name = AdminSupplierDailySettlementGenerationService::LOCK_NAME;
        $gate = new AdminSettlementGenerationGate;

        try {
            $gate->attempt($name, 60, static function (): array {
                throw new RuntimeException('admin failed');
            });
        } catch (RuntimeException) {
            // expected
        }

        $scheduleLock = Cache::lock($name, 60);
        $this->assertTrue($scheduleLock->get());
        $scheduleLock->release();
        $this->assertNull(Cache::get(AdminSettlementGenerationGate::ownerMetaKey($name)));
    }

    /**
     * @return array<string, mixed>
     */
    private function ok(string $message): array
    {
        return [
            'outcome' => 'success',
            'message' => $message,
            'success_market_count' => 1,
            'failed_market_count' => 0,
            'skipped_market_count' => 0,
            'markets' => [],
        ];
    }
}
