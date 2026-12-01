<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Setting;

/**
 * The student notice (F33, F98). The admin text says what the lab is about; the sentences about screen
 * access are generated from the features that are really on, so a custom text cannot leave them out
 * (S-25, I-SERVER-12, ETHICS "Transparency"). The same text goes to the agent and to /notice.
 */
class NoticeText
{
    public const BASE = 'This computer is monitored by XephyGuard during lab time. We record which programs and '.
        'websites are used and typing/paste statistics. We never record what you type, your clipboard text or your passwords.';

    /** The screen sentence of the old default text; removed from stored texts so it is not stated twice. */
    private const LEGACY_SCREEN = 'Lab staff can view this screen live and may save a screenshot as evidence; every view is logged.';

    /**
     * Live view needs a screen-gateway signing secret (no secret, no viewer token). A screenshot can only be
     * saved from an open audited live view (S-12), so it is on exactly when live view is.
     *
     * Auto screenshots on alert (F123) do not need live view; they follow their own admin setting.
     *
     * @return array{live_view: bool, screenshots: bool, auto_screenshots: bool}
     */
    public static function features(): array
    {
        $live = (string) config('services.screen_gateway.secret', '') !== '';

        return ['live_view' => $live, 'screenshots' => $live, 'auto_screenshots' => PrivacySettings::autoScreenshot()['enabled']];
    }

    public const AUTO_SENTENCE = ' During a lab session a screenshot is taken automatically when a serious alert is raised; '.
        'saving and viewing it are logged.';

    /** The admin's own text (or the default), without the generated part. */
    public static function adminText(): string
    {
        $text = trim(str_replace(self::LEGACY_SCREEN, '', (string) Setting::get('notice_text', '')));

        return $text !== '' ? $text : self::BASE;
    }

    public static function featureSentences(): string
    {
        $f = self::features();
        $auto = $f['auto_screenshots'] ? self::AUTO_SENTENCE : '';
        if (! $f['live_view']) {
            return 'Live screen viewing is turned off on this lab.'.$auto;
        }
        $s = 'Lab staff can view this screen live; it is not recorded and every view is logged.';
        if ($f['screenshots']) {
            $s .= ' An instructor watching live may save a screenshot as evidence; saving and viewing it are logged.';
        }

        return $s.$auto;
    }

    public static function text(): string
    {
        return self::adminText().' '.self::featureSentences();
    }

    /**
     * For a PC in a session whose profile picks allowlist templates (F135 Step 9, ETHICS.md "Blocked website
     * attempts"): which sites it may reach (template names; /notice lists the domains) and that every refused
     * website name is recorded, including the computer's own background traffic.
     *
     * @param  list<string>  $templateNames
     */
    public static function allowlistSentence(array $templateNames): string
    {
        return 'In this session this computer can reach only these websites: '.implode(', ', $templateNames)
            .' (and the lab server). Other websites are refused, and the name of each refused website is recorded '
            .'(never the page or what you searched for), also for websites this computer contacts by itself in the '
            .'background, for example for updates.';
    }
}
