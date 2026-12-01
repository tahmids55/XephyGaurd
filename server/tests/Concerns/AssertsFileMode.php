<?php

declare(strict_types=1);

namespace Tests\Concerns;

/**
 * POSIX permission checks. Windows has no POSIX modes (chmod only toggles read-only, fileperms reports 0666/0777;
 * the Windows install protects files with icacls ACLs instead, see NativeServicesTest), so there only existence is
 * checked. Linux, where CI runs, checks the exact mode.
 */
trait AssertsFileMode
{
    /** $expected as four octal digits, e.g. '0600'. */
    protected function assertFileMode(string $expected, string $path): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->assertFileExists($path);

            return;
        }
        $this->assertSame($expected, substr(sprintf('%o', fileperms($path)), -4), "mode of $path");
    }
}
