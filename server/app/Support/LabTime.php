<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Setting;
use Carbon\CarbonInterface;
use DateTimeZone;

/**
 * Display times in the lab's timezone (Settings → timezone, e.g. Asia/Dhaka). Times are stored in
 * app.timezone (UTC); only what the dashboard shows is converted, the same way the LMS screens do.
 */
final class LabTime
{
    public static function zone(): string
    {
        $app = (string) config('app.timezone', 'UTC');
        $tz = (string) (Setting::get('timezone') ?: $app);

        return in_array($tz, DateTimeZone::listIdentifiers(), true) ? $tz : $app;
    }

    /** $t in the lab timezone ($zone = a value from zone(), to skip the settings lookup in loops). */
    public static function fmt(?CarbonInterface $t, ?string $zone = null, string $format = 'H:i:s'): ?string
    {
        return $t?->copy()->setTimezone($zone ?? self::zone())->format($format);
    }
}
