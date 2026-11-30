<?php

namespace App\Services\Setup;

/** OS service registration for the native CCC (DECISIONS #34): systemd on Linux, WinSW on Windows. */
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

    /** Lets the service account enter the data folder without owning it (Linux group, 0750; Windows: plan 5.3). */
    public function enter(string $dataDir): void;

    /** @param  list<string>  $paths  data folders / files the services must own (Linux chown; Windows ACLs: plan 5.3) */
    public function grant(array $paths): void;

    /** @param  list<string>  $ids  start the services; already running or failed earlier is fine */
    public function start(array $ids): void;

    /** @param  list<string>  $ids  restart running services (e.g. the proxy after a new interception CA) */
    public function restart(array $ids): void;
}
