<?php

use App\Jobs\PurgeRetention;
use App\Lms\Services\AttemptSubmitter;
use App\Services\CertificateAuthority;
use App\Services\HealthChecks;
use App\Services\SessionManager;
use App\Services\SignatureCompiler;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

// Timetable: start/stop sessions on schedule.
Schedule::call(fn () => app(SessionManager::class)->timetableTick())->everyMinute()->name('xg-timetable')->withoutOverlapping();
// "Machine silent" detection (3 missed 5 s heartbeats).
Schedule::call(fn () => app(SessionManager::class)->detectSilent())->everyFiveSeconds()->name('xg-silent')->withoutOverlapping();
// Auto-publish signatures: any rule/blocklist change is compiled within a minute (debounced by the schedule
// interval); publish() is a no-op when the content hash is unchanged and refuses bundles without AI/IDE domains.
Schedule::call(function () {
    if (! CertificateAuthority::fromConfig()->exists()) {
        return;
    }
    try {
        app(SignatureCompiler::class)->publish(null, 'auto');
    } catch (RuntimeException $e) {
        Log::warning('signatures auto-publish skipped: '.$e->getMessage());
    }
})->everyMinute()->name('xg-signatures-autopublish')->withoutOverlapping();
// Scheduler heartbeat for xephyguard:doctor.
Schedule::call(fn () => Cache::forever(HealthChecks::HEARTBEAT_KEY, time()))->everyMinute()->name('xg-heartbeat');
// LMS: grade attempts whose deadline passed while the student's browser did not submit.
Schedule::call(fn () => app(AttemptSubmitter::class)->submitOverdue())->everyMinute()->name('xg-lms-autosubmit')->withoutOverlapping();
// Retention purge of raw events.
Schedule::job(new PurgeRetention)->dailyAt('03:15');
