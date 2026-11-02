<?php

namespace Tests\Feature\Settlement;

use Feeder\Core\Console\Commands\ProcessDailyResellerSettlementBatchesCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Verifies feeder-admin owns the daily reseller settlement schedule.
 * Does not configure OS cron or mutate shared development data.
 */
class AdminResellerSettlementSchedulerTest extends TestCase
{
    public function test_daily_reseller_settlement_command_is_registered(): void
    {
        $this->assertTrue(
            array_key_exists(
                'settlement:process-daily-reseller-batches',
                Artisan::all(),
            ),
        );

        $this->assertInstanceOf(
            ProcessDailyResellerSettlementBatchesCommand::class,
            Artisan::all()['settlement:process-daily-reseller-batches'],
        );
    }

    public function test_daily_reseller_settlement_schedule_uses_feeder_config_timezone_and_overlap(): void
    {
        config([
            'feeder.settlement.schedule_time' => '23:30',
            'feeder.settlement.schedule_timezone' => 'Asia/Colombo',
        ]);

        $event = collect(app(Schedule::class)->events())->first(
            static fn ($scheduled): bool => str_contains(
                (string) ($scheduled->command ?? ''),
                'settlement:process-daily-reseller-batches',
            ),
        );

        $this->assertNotNull($event);
        $this->assertSame('30 23 * * *', $event->expression);
        $this->assertSame('Asia/Colombo', (string) $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(180, $event->expiresAt);
        $this->assertSame('feeder-settlement-daily-reseller-batches', (string) $event->description);
    }

    public function test_command_fails_clearly_when_scheduled_actor_is_missing(): void
    {
        config(['feeder.settlement.scheduled_actor_user_id' => null]);

        $exitCode = Artisan::call('settlement:process-daily-reseller-batches');

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString(
            'FEEDER_SETTLEMENT_SCHEDULED_ACTOR_USER_ID',
            Artisan::output(),
        );
    }
}
