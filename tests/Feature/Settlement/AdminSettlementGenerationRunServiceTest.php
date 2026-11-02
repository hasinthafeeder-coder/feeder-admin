<?php

namespace Tests\Feature\Settlement;

use App\Services\Settlement\AdminIntroducerBonusMonthlyGenerationService;
use App\Services\Settlement\AdminResellerDailySettlementGenerationService;
use App\Services\Settlement\AdminResellerSettlementManualGenerationService;
use App\Services\Settlement\AdminSettlementGenerationGate;
use App\Services\Settlement\AdminSupplierDailySettlementGenerationService;
use App\Services\Settlement\AdminSupplierSettlementManualGenerationService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Feeder\Core\Models\IntroducerBonusMonthlyBatch;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\User;
use Feeder\Core\Services\IntroducerBonus\IntroducerBonusMonthlySettlementService;
use Feeder\Core\Services\Settlement\ResellerSettlementDailyBatchProcessor;
use Feeder\Core\Services\Settlement\SupplierSettlementDailyBatchProcessor;
use Feeder\Core\Models\SupplierSettlementBatch;
use Feeder\Core\Support\MarketBusinessDateResolver;
use Feeder\Core\Support\MoneyNormalizer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

/**
 * Delegation tests for the Admin generation runners.
 *
 * Processors and the introducer bonus service are mocked. No settlement or
 * bonus generation is executed and the shared dropshipping database is not used.
 */
class AdminSettlementGenerationRunServiceTest extends TestCase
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

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertNotSame('dropshipping', config('database.connections.sqlite.database'));
        Carbon::setTestNow(Carbon::parse('2026-10-24 12:00:00', 'UTC'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-24 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_supplier_page_read_uses_preview_and_does_not_process(): void
    {
        $processor = Mockery::mock(SupplierSettlementDailyBatchProcessor::class);
        $processor->shouldReceive('process')->never();
        $previews = Mockery::mock(AdminSupplierSettlementManualGenerationService::class);
        $previews->shouldReceive('generate')->never();
        $previews->shouldReceive('listEligibleMarkets')->once()->andReturn(collect([$this->market(4, 'lk')]));
        $previews->shouldReceive('preview')
            ->once()
            ->with(4, '2026-10-24', 'DAILY')
            ->andReturn([
                'eligible_item_count' => 3,
                'eligible_order_count' => 2,
                'supplier_count' => 1,
                'skipped_candidate_count' => 1,
                'payable_totals_by_currency' => [['currency' => 'LKR', 'amount' => '50.00']],
                'existing_open_daily_batch' => null,
                'existing_non_open_daily_batch' => [
                    'batch_number' => 'SS-LK-1',
                    'status' => 'LOCKED',
                ],
            ]);

        $page = $this->supplier($processor, $previews)->describe();

        $this->assertSame('Supplier daily settlement', $page['generation_type']);
        $this->assertSame('settlement:process-daily-supplier-batches', $page['invocation']);
        $this->assertSame('LK', $page['markets'][0]['market_code']);
        $this->assertSame('2026-10-24', $page['markets'][0]['period']);
        $this->assertStringContainsString('SS-LK-1', $page['markets'][0]['existing']);
        $this->assertStringContainsString('LKR 50.00', $page['markets'][0]['summary']);
    }

    public function test_supplier_generation_delegates_to_the_daily_processor_only(): void
    {
        $processor = Mockery::mock(SupplierSettlementDailyBatchProcessor::class);
        $processor->shouldReceive('process')
            ->once()
            ->withArgs(function (User $actor, $at = null, $marketIds = null): bool {
                return (int) $actor->id === 7 && $at === null && $marketIds === null;
            })
            ->andReturn([
                'success_market_count' => 1,
                'failed_market_count' => 1,
                'skipped_market_count' => 1,
                'markets' => [
                    [
                        'status' => 'success',
                        'market_code' => 'lk',
                        'settlement_date' => '2026-10-24',
                        'batch_number' => 'SS-1',
                        'invoice_count' => 2,
                        'payable_line_count' => 4,
                        'payable_totals_by_currency' => ['LKR' => '80.00'],
                        'skipped_candidate_count' => 1,
                        'generation_exceptions' => [[
                            'reason_code' => 'INVALID_UNIT_COST_SNAPSHOT',
                            'reason_detail' => 'cost snapshot is missing',
                        ]],
                    ],
                    [
                        'status' => 'skipped',
                        'market_code' => 'my',
                        'settlement_date' => '2026-10-24',
                        'batch_number' => 'SS-2',
                        'batch_status' => 'LOCKED',
                        'reason' => 'Batch exists but is not OPEN; generation skipped.',
                    ],
                    [
                        'status' => 'failed',
                        'market_code' => 'sg',
                        'settlement_date' => '2026-10-24',
                        'error_code' => 'SETTLEMENT_DAILY_UNEXPECTED',
                        'error_message' => 'currency row is missing',
                        'error_details' => ['market_id' => 9],
                    ],
                ],
            ]);

        $previews = Mockery::mock(AdminSupplierSettlementManualGenerationService::class);
        $previews->shouldReceive('generate')->never();
        $previews->shouldReceive('preview')->never();
        $previews->shouldReceive('listEligibleMarkets')->never();

        $result = $this->supplier($processor, $previews)->generate($this->actor());

        $this->assertSame('partial', $result['outcome']);
        $this->assertSame(1, $result['success_market_count']);
        $this->assertSame(1, $result['failed_market_count']);
        $this->assertSame(1, $result['skipped_market_count']);
        $this->assertSame('skipped', $result['markets'][1]['status']);
        $this->assertStringContainsString('not OPEN', $result['markets'][1]['detail']);
        $this->assertStringContainsString('currency row is missing', $result['markets'][2]['detail']);
        $this->assertSame(
            ['INVALID_UNIT_COST_SNAPSHOT: cost snapshot is missing'],
            $result['markets'][0]['exceptions']
        );
    }

    public function test_supplier_generation_failure_is_returned_without_another_attempt(): void
    {
        $processor = Mockery::mock(SupplierSettlementDailyBatchProcessor::class);
        $processor->shouldReceive('process')->once()->andThrow(new \RuntimeException('processor stopped'));
        $previews = Mockery::mock(AdminSupplierSettlementManualGenerationService::class);
        $previews->shouldReceive('generate')->never();

        $result = $this->supplier($processor, $previews)->generate($this->actor());

        $this->assertSame('failed', $result['outcome']);
        $this->assertStringContainsString('processor stopped', $result['message']);
        $this->assertStringContainsString('you can try again', $result['message']);
        $this->assertSame(0, $result['success_market_count']);
    }

    public function test_supplier_generation_does_not_start_when_the_overlap_lock_is_held(): void
    {
        $processor = Mockery::mock(SupplierSettlementDailyBatchProcessor::class);
        $processor->shouldReceive('process')->never();
        $previews = Mockery::mock(AdminSupplierSettlementManualGenerationService::class);
        $previews->shouldReceive('generate')->never();
        $service = $this->supplier($processor, $previews);
        $lock = Cache::lock($service->lockName(), 60);

        $this->assertTrue($lock->get());
        Cache::put($service->lockName().':owner-meta', [
            'owner' => $lock->owner(),
            'pid' => getmypid(),
            'started_at' => gmdate('c'),
        ], 60);

        try {
            $result = $service->generate($this->actor());
        } finally {
            $lock->release();
            Cache::forget($service->lockName().':owner-meta');
        }

        $this->assertSame('busy', $result['outcome']);
        $this->assertStringContainsString('already running', $result['message']);
    }

    public function test_eligible_generation_delegates_to_the_daily_processor_without_a_date(): void
    {
        $processor = Mockery::mock(SupplierSettlementDailyBatchProcessor::class);
        $processor->shouldReceive('process')
            ->once()
            ->withArgs(function (User $actor, $at, $marketIds, string $source): bool {
                return (int) $actor->id === 7
                    && $at === null
                    && $marketIds === null
                    && $source === SupplierSettlementBatch::GENERATION_SOURCE_MANUAL;
            })
            ->andReturn([
                'success_market_count' => 2,
                'failed_market_count' => 0,
                'skipped_market_count' => 1,
                'markets' => [
                    [
                        'status' => 'success',
                        'market_code' => 'lk',
                        'payable_line_count' => 2,
                        'payable_totals_by_currency' => ['LKR' => '40.00'],
                    ],
                    [
                        'status' => 'success',
                        'market_code' => 'my',
                        'payable_line_count' => 1,
                        'payable_totals_by_currency' => ['MYR' => '15.50'],
                    ],
                    [
                        'status' => 'skipped',
                        'market_code' => 'lk',
                        'payable_line_count' => 0,
                    ],
                ],
            ]);
        $previews = Mockery::mock(AdminSupplierSettlementManualGenerationService::class);
        $previews->shouldReceive('generate')->never();
        $previews->shouldReceive('preview')->never();

        $result = $this->supplier($processor, $previews)->generateEligible($this->actor());

        $this->assertSame('success', $result['outcome']);
        $this->assertSame('success', $result['flash']);
        $this->assertSame(2, $result['batches_generated']);
        $this->assertSame(3, $result['eligible_items_processed']);
        $this->assertStringContainsString('Generated 2 supplier settlement batches and 3 eligible items.', $result['message']);
        $this->assertStringContainsString('LKR 40.00', $result['message']);
        $this->assertStringContainsString('MYR 15.50', $result['message']);
        $this->assertStringNotContainsString('LKR 55.50', $result['message']);
    }

    public function test_eligible_generation_reports_empty_from_the_persisted_result(): void
    {
        $processor = Mockery::mock(SupplierSettlementDailyBatchProcessor::class);
        $processor->shouldReceive('process')->once()->andReturn([
            'success_market_count' => 0,
            'failed_market_count' => 0,
            'skipped_market_count' => 2,
            'markets' => [
                ['status' => 'skipped', 'payable_line_count' => 0],
            ],
        ]);
        $previews = Mockery::mock(AdminSupplierSettlementManualGenerationService::class);
        $previews->shouldReceive('generate')->never();

        $result = $this->supplier($processor, $previews)->generateEligible($this->actor());

        $this->assertSame('empty', $result['outcome']);
        $this->assertSame('warning', $result['flash']);
        $this->assertSame(0, $result['batches_generated']);
        $this->assertSame(0, $result['eligible_items_processed']);
        $this->assertStringContainsString('No eligible supplier payable items were found', $result['message']);
    }

    public function test_eligible_generation_does_not_start_when_the_schedule_lock_is_held(): void
    {
        $processor = Mockery::mock(SupplierSettlementDailyBatchProcessor::class);
        $processor->shouldReceive('process')->never();
        $previews = Mockery::mock(AdminSupplierSettlementManualGenerationService::class);
        $previews->shouldReceive('generate')->never();
        $service = $this->supplier($processor, $previews);
        $lock = Cache::lock($service->lockName(), 60);

        $this->assertTrue($lock->get());
        Cache::put($service->lockName().':owner-meta', [
            'owner' => $lock->owner(),
            'pid' => getmypid(),
            'started_at' => gmdate('c'),
        ], 60);

        try {
            $result = $service->generateEligible($this->actor());
        } finally {
            $lock->release();
            Cache::forget($service->lockName().':owner-meta');
        }

        $this->assertSame('busy', $result['outcome']);
        $this->assertStringContainsString('already running', $result['message']);
    }

    public function test_reseller_generation_delegates_only_to_the_reseller_processor(): void
    {
        $processor = Mockery::mock(ResellerSettlementDailyBatchProcessor::class);
        $processor->shouldReceive('process')
            ->once()
            ->withArgs(function (User $actor, $at = null, $marketIds = null): bool {
                return (int) $actor->id === 7 && $at === null && $marketIds === null;
            })
            ->andReturn([
                'success_market_count' => 0,
                'failed_market_count' => 0,
                'skipped_market_count' => 1,
                'markets' => [[
                    'status' => 'skipped',
                    'market_code' => 'lk',
                    'settlement_date' => '2026-10-24',
                    'batch_number' => 'RS-1',
                    'batch_status' => 'LOCKED',
                    'reason' => 'Batch exists but is not OPEN; generation skipped.',
                ]],
            ]);

        $supplierProcessor = Mockery::mock(SupplierSettlementDailyBatchProcessor::class);
        $supplierProcessor->shouldReceive('process')->never();
        $this->app->instance(SupplierSettlementDailyBatchProcessor::class, $supplierProcessor);

        $previews = Mockery::mock(AdminResellerSettlementManualGenerationService::class);
        $previews->shouldReceive('generate')->never();

        $result = (new AdminResellerDailySettlementGenerationService(
            $processor,
            $previews,
            app(MarketBusinessDateResolver::class),
            new AdminSettlementGenerationGate,
            app(MoneyNormalizer::class),
        ))->generate($this->actor());

        $this->assertSame('skipped', $result['outcome']);
        $this->assertSame(1, $result['skipped_market_count']);
        $this->assertStringContainsString('RS-1', $result['markets'][0]['detail']);
    }

    public function test_introducer_period_follows_each_market_business_timezone(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-30 17:00:00', 'UTC'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-30 17:00:00', 'UTC'));

        $service = new AdminIntroducerBonusMonthlyGenerationService(
            Mockery::mock(IntroducerBonusMonthlySettlementService::class),
            app(MarketBusinessDateResolver::class),
            new AdminSettlementGenerationGate,
        );

        $this->assertSame([2026, 8], $service->applicablePeriod($this->market(1, 'lk')));
        $this->assertSame([2026, 9], $service->applicablePeriod($this->market(2, 'my')));
    }

    public function test_introducer_generation_uses_the_existing_service_and_keeps_markets_separate(): void
    {
        $settlements = Mockery::mock(IntroducerBonusMonthlySettlementService::class);
        $settlements->shouldReceive('rebuild')->never();
        $settlements->shouldReceive('recordFullPayment')->never();
        $settlements->shouldReceive('generate')->twice()->andReturnUsing(
            function (Market $market, int $year, int $month, User $actor, string $generationSource): IntroducerBonusMonthlyBatch {
                $this->assertSame(7, (int) $actor->id);
                $this->assertSame(IntroducerBonusMonthlyBatch::GENERATION_SOURCE_MANUAL, $generationSource);

                if ((int) $market->id === 1) {
                    $this->assertSame([2026, 8], [$year, $month]);

                    $batch = new IntroducerBonusMonthlyBatch;
                    $batch->forceFill([
                        'batch_number' => 'IBM-LK-202608',
                        'line_count' => 2,
                        'payable_total' => '100.00',
                        'currency_code_snapshot' => 'LKR',
                        'status' => IntroducerBonusMonthlyBatch::STATUS_GENERATED,
                    ]);

                    return $batch;
                }

                $this->assertSame(2, (int) $market->id);
                $this->assertSame([2026, 9], [$year, $month]);

                throw ValidationException::withMessages([
                    'batch' => 'An introducer bonus batch already exists for this market and month. Rebuild the unpaid batch instead of generating another one.',
                ]);
            }
        );

        Carbon::setTestNow(Carbon::parse('2026-09-30 17:00:00', 'UTC'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-30 17:00:00', 'UTC'));

        $result = $this->introducer($settlements, collect([
            $this->market(1, 'lk'),
            $this->market(2, 'my'),
        ]))->generate($this->actor());

        $this->assertSame('success', $result['outcome']);
        $this->assertSame(1, $result['success_market_count']);
        $this->assertSame(1, $result['skipped_market_count']);
        $this->assertSame(0, $result['failed_market_count']);
        $this->assertSame('success', $result['markets'][0]['status']);
        $this->assertStringContainsString('IBM-LK-202608', $result['markets'][0]['detail']);
        $this->assertStringContainsString('LKR', $result['markets'][0]['detail']);
        $this->assertSame('skipped', $result['markets'][1]['status']);
        $this->assertStringContainsString('already exists', $result['markets'][1]['detail']);
    }

    public function test_introducer_generation_reports_no_payable_lines_as_skipped_and_other_rejections_as_failed(): void
    {
        $settlements = Mockery::mock(IntroducerBonusMonthlySettlementService::class);
        $settlements->shouldReceive('rebuild')->never();
        $settlements->shouldReceive('recordFullPayment')->never();
        $settlements->shouldReceive('generate')->twice()->andReturnUsing(function (Market $market, ...$arguments): never {
            if ((int) $market->id === 1) {
                throw ValidationException::withMessages([
                    'period' => 'No payable introducer bonus lines were found for this market and month.',
                ]);
            }

            throw ValidationException::withMessages([
                'batch' => 'Another introducer bonus update is in progress for this market and month. Try again.',
            ]);
        });

        $result = $this->introducer($settlements, collect([
            $this->market(1, 'lk'),
            $this->market(2, 'my'),
        ]))->generate($this->actor());

        $this->assertSame('partial', $result['outcome']);
        $this->assertSame(0, $result['success_market_count']);
        $this->assertSame(1, $result['skipped_market_count']);
        $this->assertSame(1, $result['failed_market_count']);
        $this->assertSame('skipped', $result['markets'][0]['status']);
        $this->assertSame('failed', $result['markets'][1]['status']);
        $this->assertStringContainsString('in progress', $result['markets'][1]['error_message']);
    }

    public function test_introducer_preview_does_not_generate_and_shows_an_existing_batch(): void
    {
        $settlements = Mockery::mock(IntroducerBonusMonthlySettlementService::class);
        $settlements->shouldReceive('generate')->never();
        $settlements->shouldReceive('preview')->once()->andReturn([
            'eligible_introducers' => [['introducer_user_id' => 1]],
            'ineligible_introducers' => [],
            'already_generated_introducer_ids' => [],
            'line_count' => 4,
            'payable_total' => '200.00',
            'currency_code' => 'LKR',
        ]);

        $existing = new IntroducerBonusMonthlyBatch;
        $existing->forceFill([
            'batch_number' => 'IBM-LK-202609',
            'status' => IntroducerBonusMonthlyBatch::STATUS_GENERATED,
        ]);

        $page = $this->introducer(
            $settlements,
            collect([$this->market(1, 'lk')]),
            $existing,
        )->describe();

        $this->assertSame('Monthly introducer bonus', $page['generation_type']);
        $this->assertSame('September 2026', $page['markets'][0]['period']);
        $this->assertStringContainsString('1 eligible introducers', $page['markets'][0]['summary']);
        $this->assertStringContainsString('IBM-LK-202609', $page['markets'][0]['existing']);
    }

    public function test_introducer_generation_does_not_start_when_its_own_lock_is_held(): void
    {
        $settlements = Mockery::mock(IntroducerBonusMonthlySettlementService::class);
        $settlements->shouldReceive('generate')->never();
        $service = $this->introducer($settlements, collect([$this->market(1, 'lk')]));
        $lock = Cache::lock($service->lockName(), 60);

        $this->assertTrue($lock->get());
        Cache::put($service->lockName().':owner-meta', [
            'owner' => $lock->owner(),
            'pid' => getmypid(),
            'started_at' => gmdate('c'),
        ], 60);

        try {
            $result = $service->generate($this->actor());
        } finally {
            $lock->release();
            Cache::forget($service->lockName().':owner-meta');
        }

        $this->assertSame('busy', $result['outcome']);
        $this->assertNotSame(
            $this->supplier(
                Mockery::mock(SupplierSettlementDailyBatchProcessor::class),
                Mockery::mock(AdminSupplierSettlementManualGenerationService::class),
            )->lockName(),
            $service->lockName()
        );
    }

    private function supplier(
        SupplierSettlementDailyBatchProcessor $processor,
        AdminSupplierSettlementManualGenerationService $previews,
    ): AdminSupplierDailySettlementGenerationService {
        return new AdminSupplierDailySettlementGenerationService(
            $processor,
            $previews,
            app(MarketBusinessDateResolver::class),
            new AdminSettlementGenerationGate,
            new MoneyNormalizer,
        );
    }

    private function introducer(
        IntroducerBonusMonthlySettlementService $settlements,
        Collection $markets,
        ?IntroducerBonusMonthlyBatch $existing = null,
    ): AdminIntroducerBonusMonthlyGenerationService {
        return new class($settlements, app(MarketBusinessDateResolver::class), new AdminSettlementGenerationGate, $markets, $existing) extends AdminIntroducerBonusMonthlyGenerationService
        {
            public function __construct(
                IntroducerBonusMonthlySettlementService $settlements,
                MarketBusinessDateResolver $businessDates,
                AdminSettlementGenerationGate $gate,
                private readonly Collection $markets,
                private readonly ?IntroducerBonusMonthlyBatch $existing,
            ) {
                parent::__construct($settlements, $businessDates, $gate);
            }

            protected function eligibleMarkets(): Collection
            {
                return $this->markets;
            }

            protected function findExistingBatch(Market $market, int $year, int $month): ?IntroducerBonusMonthlyBatch
            {
                return $this->existing;
            }
        };
    }

    private function market(int $id, string $code): Market
    {
        $market = new Market;
        $market->forceFill([
            'id' => $id,
            'code' => $code,
            'name' => strtoupper($code),
            'is_active' => true,
        ]);
        $market->exists = true;

        return $market;
    }

    private function actor(): User
    {
        $actor = new User;
        $actor->forceFill([
            'id' => 7,
            'email' => 'runner@example.test',
            'user_type' => 'SUPER_ADMIN',
        ]);
        $actor->exists = true;

        return $actor;
    }
}
