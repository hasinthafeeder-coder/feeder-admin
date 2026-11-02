<?php

namespace Tests\Feature\Settlement;

use App\Services\Settlement\AdminSupplierDailySettlementGenerationService;
use Feeder\Core\Console\Commands\ProcessDailySupplierSettlementBatchesCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Verifies feeder-admin owns the daily supplier settlement schedule and can
 * discover the feeder-core command. Does not configure OS cron or mutate data.
 */
class AdminSupplierSettlementSchedulerTest extends TestCase
{
    public function test_daily_supplier_settlement_command_is_registered(): void
    {
        $this->assertTrue(
            array_key_exists(
                'settlement:process-daily-supplier-batches',
                Artisan::all(),
            ),
        );

        $this->assertInstanceOf(
            ProcessDailySupplierSettlementBatchesCommand::class,
            Artisan::all()['settlement:process-daily-supplier-batches'],
        );
    }

    public function test_daily_supplier_settlement_schedule_uses_feeder_config_timezone_and_overlap(): void
    {
        config([
            'feeder.settlement.schedule_time' => '23:30',
            'feeder.settlement.schedule_timezone' => 'Asia/Colombo',
        ]);

        $events = collect(app(Schedule::class)->events())->filter(
            static fn ($scheduled): bool => str_contains(
                (string) ($scheduled->command ?? ''),
                'settlement:process-daily-supplier-batches',
            ),
        );

        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertNotNull($event);
        $this->assertSame('30 23 * * *', $event->expression);
        $this->assertSame('Asia/Colombo', (string) $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(180, $event->expiresAt);
        $this->assertSame('feeder-settlement-daily-supplier-batches', (string) $event->description);
        $this->assertSame(
            AdminSupplierDailySettlementGenerationService::LOCK_NAME,
            $event->mutexName(),
            'Scheduler withoutOverlapping must share the Admin generation lock name.',
        );
    }

    public function test_command_fails_clearly_when_scheduled_actor_is_missing(): void
    {
        config(['feeder.settlement.scheduled_actor_user_id' => null]);

        $exitCode = Artisan::call('settlement:process-daily-supplier-batches');

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString(
            'FEEDER_SETTLEMENT_SCHEDULED_ACTOR_USER_ID',
            Artisan::output(),
        );
    }
}
