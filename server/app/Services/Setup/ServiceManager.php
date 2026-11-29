<?php

namespace App\Services\Setup;

/** OS service registration for the native CCC (DECISIONS #33): systemd on Linux, WinSW on Windows. */
interface ServiceManager
{
    /** Template folder under ccc-deploy/native/: 'systemd' or 'winsw'. */
    public function kind(): string;

    /**
     * Writes the rendered service files and registers + enables every service; does not start them. Idempotent.
     *
     * @param  array<string, string>  $files  file name (e.g. xephyguard-mysql.service) => content
     * @return list<string> service ids
     */
    public function register(array $files): array;
}
