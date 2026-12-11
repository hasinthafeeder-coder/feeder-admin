<?php

namespace Tests\Feature\MonthlyOrderTarget;

use App\Services\MonthlyOrderTarget\MonthlyOrderTargetEvaluationSchedule;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Feeder\Core\Console\Commands\ProcessMonthlyOrderTargetEvaluationCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Schedule registration for monthly order-target evaluation.
 * Does not configure OS cron or write obligations.
 */
class MonthlyOrderTargetEvaluationScheduleTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_monthly_order_target_command_is_registered(): void
    {
        $this->assertTrue(array_key_exists(
            MonthlyOrderTargetEvaluationSchedule::COMMAND,
            Artisan::all(),
        ));

        $this->assertInstanceOf(
            ProcessMonthlyOrderTargetEvaluationCommand::class,
            Artisan::all()[MonthlyOrderTargetEvaluationSchedule::COMMAND],
        );
    }

    public function test_schedule_runs_on_the_first_and_second_in_the_westernmost_market_timezone(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(
            static fn ($scheduled): bool => str_contains(
                (string) ($scheduled->command ?? ''),
                MonthlyOrderTargetEvaluationSchedule::COMMAND,
            ),
        );

        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertNotNull($event);
        $this->assertSame(MonthlyOrderTargetEvaluationSchedule::EXPRESSION, $event->expression);
        $this->assertSame('40 0 1,2 * *', $event->expression);
        $this->assertSame('Asia/Colombo', (string) $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(180, $event->expiresAt);
        $this->assertSame(MonthlyOrderTargetEvaluationSchedule::NAME, (string) $event->description);
    }

    public function test_schedule_timezone_waits_for_the_market_that_enters_the_month_last(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 12:00:00', 'UTC'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC'));

        $schedule = new MonthlyOrderTargetEvaluationSchedule;

        $this->assertSame('Asia/Colombo', $schedule->timezone([
            'lk' => 'Asia/Colombo',
            'my' => 'Asia/Kuala_Lumpur',
        ]));
        $this->assertSame('America/New_York', $schedule->timezone([
            'lk' => 'Asia/Colombo',
            'us' => 'America/New_York',
        ]));
        $this->assertSame('Asia/Colombo', $schedule->timezone([]));
    }

    public function test_command_fails_clearly_when_scheduled_actor_is_missing(): void
    {
        config(['feeder.settlement.scheduled_actor_user_id' => null]);

        $exitCode = Artisan::call(MonthlyOrderTargetEvaluationSchedule::COMMAND);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString(
            'FEEDER_SETTLEMENT_SCHEDULED_ACTOR_USER_ID',
            Artisan::output(),
        );
    }
}
