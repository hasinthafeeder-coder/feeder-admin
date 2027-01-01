<?php

use App\Services\Settlement\AdminSettlementGenerationGate;
use App\Services\Settlement\AdminSupplierDailySettlementGenerationService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Supplier settlement daily processing
|--------------------------------------------------------------------------
|
| Owned by feeder-admin (finance/settlement operations host). The command
| itself lives in feeder-core and can be run manually from any host app that
| boots FeederCoreServiceProvider.
|
| The command discovers eligible unbatched supplier payables itself, including
| outstanding prior business dates. It does not read a date selected in Admin.
|
| withoutOverlapping uses the same Cache::lock name as Admin manual generation
| (AdminSupplierDailySettlementGenerationService::LOCK_NAME) so HTTP and the
| scheduler cannot run supplier batch generation concurrently. Owner-meta is
| published for the gate's live-owner check; it is cleared after the event.
|
| OS cron (production) must call this app's scheduler, e.g.:
|   * * * * * cd /path/to/feeder-admin && php artisan schedule:run >> /dev/null 2>&1
|
| This registration alone does not make production scheduling live until that
| OS cron entry is configured and verified.
|
*/
Schedule::command('settlement:process-daily-supplier-batches')
    ->dailyAt((string) config('feeder.settlement.schedule_time', '23:30'))
    ->timezone((string) config('feeder.settlement.schedule_timezone', 'Asia/Colombo'))
    ->withoutOverlapping(180)
    ->name('feeder-settlement-daily-supplier-batches')
    ->createMutexNameUsing(fn (): string => AdminSupplierDailySettlementGenerationService::LOCK_NAME)
    ->before(static function (): void {
        AdminSettlementGenerationGate::publishOwnerMeta(
            AdminSupplierDailySettlementGenerationService::LOCK_NAME,
            AdminSupplierDailySettlementGenerationService::LOCK_SECONDS,
            'schedule',
        );
    })
    ->after(static function (): void {
        AdminSettlementGenerationGate::clearOwnerMeta(
            AdminSupplierDailySettlementGenerationService::LOCK_NAME,
        );
    });

/*
|--------------------------------------------------------------------------
| Reseller settlement daily processing
|--------------------------------------------------------------------------
|
| One scheduled command generates Plus Report and Minus Report batches
| independently. It discovers eligible records itself and does not read a date
| selected in Admin. A failure in one report type does not mark the other
| successful.
|
| Application-side schedule registration only. Production OS cron must already
| call this app's scheduler (same entry as supplier settlements):
|   * * * * * cd /path/to/feeder-admin && php artisan schedule:run >> /dev/null 2>&1
|
| Do not treat this registration as a live-server deploy.
|
*/
Schedule::command('settlement:process-daily-reseller-batches')
    ->dailyAt((string) config('feeder.settlement.schedule_time', '23:30'))
    ->timezone((string) config('feeder.settlement.schedule_timezone', 'Asia/Colombo'))
    ->withoutOverlapping(180)
    ->name('feeder-settlement-daily-reseller-batches');

/*
|--------------------------------------------------------------------------
| Daily financial summary notifications
|--------------------------------------------------------------------------
|
| Publishes in-app daily summaries from persisted reseller earning obligations.
| Does not recalculate finance or send email/SMS. Uses the same scheduled actor
| as settlement commands (FEEDER_SETTLEMENT_SCHEDULED_ACTOR_USER_ID).
|
| Application-side schedule registration only. Production OS cron must already
| call this app's scheduler:
|   * * * * * cd /path/to/feeder-admin && php artisan schedule:run >> /dev/null 2>&1
|
*/
Schedule::command('notifications:process-daily-financial-summaries')
    ->dailyAt((string) config('feeder.settlement.schedule_time', '23:30'))
    ->timezone((string) config('feeder.settlement.schedule_timezone', 'Asia/Colombo'))
    ->withoutOverlapping(60)
    ->name('feeder-notifications-daily-financial-summaries');

/*
|--------------------------------------------------------------------------
| Reseller meeting reminders (3-day / 1-day)
|--------------------------------------------------------------------------
|
| Publishes in-app reminders for scheduled monthly reseller meetings.
| Idempotent via notifications.source_event_key. Application-side schedule
| registration only — production OS cron must already call this scheduler.
|
*/
Schedule::command('meetings:process-reminders')
    ->dailyAt('08:00')
    ->timezone((string) config('feeder.settlement.schedule_timezone', 'Asia/Colombo'))
    ->withoutOverlapping(30)
    ->name('feeder-meetings-process-reminders');

/*
|--------------------------------------------------------------------------
| Introducer bonus monthly generation
|--------------------------------------------------------------------------
|
| settlement:process-monthly-introducer-bonus calls
| AdminIntroducerBonusMonthlyGenerationService::generate(), which calls
| IntroducerBonusMonthlySettlementService for the previous completed month in
| each market's business timezone. An existing batch is left unchanged.
|
| The command is due at 00:20 on the 1st and the 2nd in the configured market
| timezone that reaches that local time latest. The 2nd is a retry of the same
| idempotent command. A market is not generated before its own local month ends.
|
| Production OS cron must invoke this app's scheduler every minute. Registering
| the command here does not install or change that cron entry:
|   * * * * * cd /path/to/feeder-admin && php artisan schedule:run >> /dev/null 2>&1
|
| FEEDER_SETTLEMENT_SCHEDULED_ACTOR_USER_ID must identify an existing user.
| Do not point cron at the Admin browser URL.
|
*/

$introducerBonusSchedule = app(\App\Services\Settlement\IntroducerBonusMonthlySchedule::class);

Schedule::command(\App\Services\Settlement\IntroducerBonusMonthlySchedule::COMMAND)
    ->cron(\App\Services\Settlement\IntroducerBonusMonthlySchedule::EXPRESSION)
    ->timezone($introducerBonusSchedule->timezone())
    ->withoutOverlapping(180)
    ->name(\App\Services\Settlement\IntroducerBonusMonthlySchedule::NAME);

/*
|--------------------------------------------------------------------------
| Reseller monthly order-target evaluation
|--------------------------------------------------------------------------
|
| monthly-order-target:evaluate evaluates the previous completed calendar
| month in each market timezone. Grace-period resellers are skipped. Missed
| targets create/update a snapshotted fine obligation and suspend the
| company when attributable. The command is idempotent; the 2nd is a retry.
|
| Production OS cron must already invoke this app's scheduler every minute:
|   * * * * * cd /path/to/feeder-admin && php artisan schedule:run >> /dev/null 2>&1
|
| FEEDER_SETTLEMENT_SCHEDULED_ACTOR_USER_ID must identify an existing user.
|
*/

$monthlyOrderTargetSchedule = app(\App\Services\MonthlyOrderTarget\MonthlyOrderTargetEvaluationSchedule::class);

Schedule::command(\App\Services\MonthlyOrderTarget\MonthlyOrderTargetEvaluationSchedule::COMMAND)
    ->cron(\App\Services\MonthlyOrderTarget\MonthlyOrderTargetEvaluationSchedule::EXPRESSION)
    ->timezone($monthlyOrderTargetSchedule->timezone())
    ->withoutOverlapping(180)
    ->name(\App\Services\MonthlyOrderTarget\MonthlyOrderTargetEvaluationSchedule::NAME);

/*
|--------------------------------------------------------------------------
| Integration API webhook outbox and nonce cleanup
|--------------------------------------------------------------------------
|
| Dispatches due BizBot webhook events every minute and purges expired
| request nonces hourly. Production OS cron must already invoke this
| scheduler every minute:
|   * * * * * cd /path/to/feeder-admin && php artisan schedule:run >> /dev/null 2>&1
|
*/

Schedule::command('integration:dispatch-webhooks')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->name('integration-dispatch-webhooks');

Schedule::command('integration:purge-nonces')
    ->hourly()
    ->withoutOverlapping(10)
    ->name('integration-purge-nonces');
