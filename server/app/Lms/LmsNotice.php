<?php

declare(strict_types=1);

namespace App\Lms;

use App\Models\Setting;

/**
 * The student notice for LMS exams (docs/ETHICS.md "LMS exams"): what the exam editor records, shown on the exam
 * sign-in page before a student enters and in its own section of /notice. The retention days come from the lab's
 * settings, so the text cannot drift from what the purge really does. Keep the wording in step with ETHICS.md.
 */
final class LmsNotice
{
    public const TITLE = 'Exams: what the exam editor records';

    public static function text(): string
    {
        $raw = max(1, (int) Setting::get('retention_days_raw', config('xephyguard.retention_days_raw')));
        $reports = max(1, (int) Setting::get('retention_days_reports', config('xephyguard.retention_days_reports')));

        return 'When you sign in to an exam, the exam server records your roll or student number, the PC you use and the time. '.
            'In a code question, the exam editor sends every change you make to the server, second by second: what you '.
            'type, delete, undo or move, how long you pause, and whether the editor is in front. Anything you paste or '.
            'drag into the editor is recorded with its full text, also when the exam blocks pasting. Every run is '.
            'recorded with its input and output. Only the exam editor is recorded: not other windows, tabs or programs, '.
            'and not your clipboard unless you paste into the editor. Your teachers can replay your work and see your '.
            'pastes to check that it is your own; every look is logged. These checks never change your mark by '.
            'themselves: a person reviews them first. '.
            "The edit and paste record is deleted after {$raw} days; your answers and marks are kept for {$reports} days for appeals.";
    }
}
