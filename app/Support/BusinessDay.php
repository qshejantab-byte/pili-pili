<?php

namespace App\Support;

use App\Models\DayClose;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The venue's business day (POS_REBUILD_PLAN.md §5 step 8), in Africa/Kigali time.
 * A day starts at settings.day_starts_hour (default 05:00), so sales at 01:30 belong to the evening before.
 * Once a day is closed, new activity goes to the next day, even if the clock has not reached the start hour.
 */
final class BusinessDay
{
    public const TIMEZONE = 'Africa/Kigali';

    public static function dateAt(CarbonInterface $moment): string
    {
        $hour = Setting::current()?->day_starts_hour ?? 5;

        return CarbonImmutable::instance($moment)->setTimezone(self::TIMEZONE)->subHours($hour)->toDateString();
    }

    /** The open business day that new orders, bills, payments, voids and reversals belong to. */
    public static function today(): string
    {
        $date = self::dateAt(now());
        $lastClosed = DayClose::query()->max('business_date');
        if ($lastClosed !== null && $date <= $lastClosed) {
            return CarbonImmutable::parse($lastClosed)->addDay()->toDateString();
        }

        return $date;
    }

    /** Start and end (Kigali) of a business date, for display. */
    public static function window(string $date): array
    {
        $hour = Setting::current()?->day_starts_hour ?? 5;
        $start = CarbonImmutable::parse($date, self::TIMEZONE)->setTime($hour, 0);

        return [$start, $start->addDay()];
    }
}
