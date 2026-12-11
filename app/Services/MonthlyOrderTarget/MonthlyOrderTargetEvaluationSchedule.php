<?php

namespace App\Services\MonthlyOrderTarget;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * When the monthly order-target evaluation command is due.
 *
 * Registered on the 1st and 2nd at 00:40 in the latest-ending configured market
 * timezone (same strategy as introducer bonus). The 2nd is an idempotent retry.
 *
 * Production OS cron must already invoke feeder-admin's scheduler every minute:
 *   * * * * * cd /path/to/feeder-admin && php artisan schedule:run >> /dev/null 2>&1
 */
final class MonthlyOrderTargetEvaluationSchedule
{
    public const COMMAND = 'monthly-order-target:evaluate';

    public const EXPRESSION = '40 0 1,2 * *';

    public const NAME = 'feeder-monthly-order-target-evaluation';

    public const RUN_MINUTE = 40;

    /**
     * @param  array<string, string>|null  $timezones
     */
    public function timezone(?array $timezones = null): string
    {
        $candidates = $this->candidates($timezones);
        $chosen = 'Asia/Colombo';
        $latestUtc = null;

        foreach ($candidates as $timezone) {
            try {
                $localStart = CarbonImmutable::now($timezone)
                    ->startOfMonth()
                    ->addMonth()
                    ->addMinutes(self::RUN_MINUTE);
            } catch (Throwable) {
                continue;
            }

            $utc = $localStart->utc();

            if ($latestUtc === null || $utc->greaterThan($latestUtc)) {
                $latestUtc = $utc;
                $chosen = $timezone;
            }
        }

        return $chosen;
    }

    /**
     * @param  array<string, string>|null  $timezones
     * @return list<string>
     */
    private function candidates(?array $timezones): array
    {
        $configured = $timezones ?? config('feeder.markets.timezones', []);
        $values = [];

        if (is_array($configured)) {
            foreach ($configured as $timezone) {
                if (is_string($timezone) && $timezone !== '') {
                    $values[] = $timezone;
                }
            }
        }

        if ($values === []) {
            $values = ['Asia/Colombo', 'Asia/Kuala_Lumpur'];
        }

        return array_values(array_unique($values));
    }
}
