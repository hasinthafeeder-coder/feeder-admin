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
