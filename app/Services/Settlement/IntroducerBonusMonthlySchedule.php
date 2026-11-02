<?php

namespace App\Services\Settlement;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * When the monthly introducer bonus command is due.
 *
 * The Artisan command is registered twice in the month (the 1st and the 2nd)
 * and both invocations call AdminIntroducerBonusMonthlyGenerationService.
 * The 2nd is an idempotent retry of the same generation, not a second process.
 *
 * The schedule timezone is the configured market timezone that reaches 00:20
 * on the 1st latest in UTC. Every other configured market is already in the
 * new month at that instant, so no market is generated before its local month
 * ends. Sri Lanka and Malaysia do not observe daylight saving time.
 */
final class IntroducerBonusMonthlySchedule
{
    public const COMMAND = 'settlement:process-monthly-introducer-bonus';

    public const EXPRESSION = '20 0 1,2 * *';

    public const NAME = 'feeder-settlement-monthly-introducer-bonus';

    public const RUN_MINUTE = 20;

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
