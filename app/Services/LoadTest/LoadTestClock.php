<?php

namespace App\Services\LoadTest;

use Carbon\Carbon;
use Carbon\CarbonImmutable;

/**
 * Moves the application clock for one workflow step, then restores it.
 */
final class LoadTestClock
{
    public function at(string $timezone, string $date, string $time, callable $callback): mixed
    {
        $previous = Carbon::getTestNow();

        try {
            Carbon::setTestNow(CarbonImmutable::parse($date.' '.$time, $timezone)->utc());

            return $callback();
        } finally {
            Carbon::setTestNow($previous);
        }
    }
}
