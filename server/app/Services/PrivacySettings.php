<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Alert;
use App\Models\Setting;

/**
 * Typed privacy settings with safe defaults (DECISIONS #26, ETHICS "Window titles").
 * The effective title capture is the stricter of the profile value and the per-mode setting,
 * ordered off < app_only < full, so neither source can widen collection on its own.
 */
final class PrivacySettings
{
    /** Strictness order: lower = collects less. */
    public const TITLE_LEVELS = ['off' => 0, 'app_only' => 1, 'full' => 2];

    /** Setting defaults per mode; an unknown mode gets the strictest value. */
    public const TITLE_DEFAULTS = ['always_on' => 'off', 'practice' => 'app_only', 'test' => 'app_only'];

    public static function isTitleLevel(mixed $v): bool
    {
        return is_string($v) && array_key_exists($v, self::TITLE_LEVELS);
    }

    /** The admin setting `privacy.title_capture.<mode>`, or its default; an invalid stored value counts as off. */
    public static function titleCaptureSetting(string $mode): string
    {
        $default = self::TITLE_DEFAULTS[$mode] ?? 'off';
        $v = Setting::get("privacy.title_capture.$mode", $default);

        return self::isTitleLevel($v) ? $v : 'off';
    }

    public static function stricter(string $a, string $b): string
    {
        $a = self::isTitleLevel($a) ? $a : 'off';
        $b = self::isTitleLevel($b) ? $b : 'off';

        return self::TITLE_LEVELS[$a] <= self::TITLE_LEVELS[$b] ? $a : $b;
    }

    /** What the agent receives: stricter of profile and setting; a missing profile value defers to the setting. */
    public static function effectiveTitleCapture(string $mode, mixed $profileValue): string
    {
        $setting = self::titleCaptureSetting($mode);
        if ($profileValue === null) {
            return $setting;
        }

        return self::isTitleLevel($profileValue) ? self::stricter($profileValue, $setting) : 'off';
    }

    /**
     * URL logging in the proxy: host and path only. Query strings (search terms) are never logged, so there is
     * no `query` switch any more (proxy Step 9, S-62); an old stored `query` is ignored.
     *
     * @return array{enabled: bool}
     */
    public static function logUrls(): array
    {
        $v = Setting::get('privacy.log_urls', []);

        return ['enabled' => is_array($v) && (bool) ($v['enabled'] ?? false)];
    }

    /**
     * F123 auto screenshot on alert (DECISIONS #32): off unless an admin turned it on; minimum severity
     * defaults to high, an invalid stored value counts as high. Never in Always-on mode (ETHICS table).
     *
     * @return array{enabled: bool, min_severity: string}
     */
    public static function autoScreenshot(): array
    {
        $sev = Setting::get('evidence.min_severity', 'high');

        return ['enabled' => Setting::get('evidence.auto_screenshot', false) === true,
            'min_severity' => is_string($sev) && isset(Alert::SEVERITY_POINTS[$sev]) && $sev !== 'info' ? $sev : 'high'];
    }
}
