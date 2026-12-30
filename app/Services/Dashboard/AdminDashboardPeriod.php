<?php

namespace App\Services\Dashboard;

use Carbon\CarbonImmutable;

/**
 * Periods offered by the Admin dashboard ranking and supplier tables.
 *
 * Each period is the current calendar day, week (from Monday), month, or year in
 * the application timezone, the same boundaries as the Total Sales chart.
 */
enum AdminDashboardPeriod: string
{
    case THIS_DAY = 'this_day';
    case THIS_WEEK = 'this_week';
    case THIS_MONTH = 'this_month';
    case THIS_YEAR = 'this_year';

    public const DEFAULT = self::THIS_WEEK;

    public function label(): string
    {
        return match ($this) {
            self::THIS_DAY => 'This Day',
            self::THIS_WEEK => 'This Week',
            self::THIS_MONTH => 'This Month',
            self::THIS_YEAR => 'This Year',
        };
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable} Inclusive start and exclusive end.
     */
    public function range(): array
    {
        $now = CarbonImmutable::now((string) config('app.timezone', 'UTC'));

        return match ($this) {
            self::THIS_DAY => [$now->startOfDay(), $now->startOfDay()->addDay()],
            self::THIS_WEEK => [
                $now->startOfWeek(CarbonImmutable::MONDAY),
                $now->startOfWeek(CarbonImmutable::MONDAY)->addWeek(),
            ],
            self::THIS_MONTH => [$now->startOfMonth(), $now->startOfMonth()->addMonth()],
            self::THIS_YEAR => [$now->startOfYear(), $now->startOfYear()->addYear()],
        };
    }
}
