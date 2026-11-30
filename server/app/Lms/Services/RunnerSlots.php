<?php

declare(strict_types=1);

namespace App\Lms\Services;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;

/**
 * The run queue in front of Piston: at most `xephyguard.piston_slots` (8) runs at once across all PHP
 * workers, held as cache locks. A run that finds every slot taken waits up to `piston_wait_s` for one,
 * so a whole lab pressing Run at once queues instead of tying up every web worker inside Piston.
 */
class RunnerSlots
{
    /** A slot frees itself after this long even if its worker died (above PistonClient::HTTP_TIMEOUT_S). */
    public const LOCK_TTL_S = PistonClient::HTTP_TIMEOUT_S + 15;

    private const POLL_US = 250_000;

    /**
     * Takes a free slot, waiting for one if needed. The caller must release() it when the run is over.
     *
     * @throws RunnerBusy when no slot freed up in time
     */
    public function acquire(): Lock
    {
        $slots = max(1, (int) config('xephyguard.piston_slots', 8));
        $waitUntil = microtime(true) + max(0, (int) config('xephyguard.piston_wait_s', 20));
        while (true) {
            // Start at a random slot so waiting workers do not all poll slot 0 first.
            $first = random_int(0, $slots - 1);
            for ($i = 0; $i < $slots; $i++) {
                $lock = Cache::lock('lms-piston-slot:'.(($first + $i) % $slots), self::LOCK_TTL_S);
                if ($lock->get()) {
                    return $lock;
                }
            }
            if (microtime(true) >= $waitUntil) {
                throw new RunnerBusy('every code runner slot is in use');
            }
            usleep(self::POLL_US);
        }
    }
}
