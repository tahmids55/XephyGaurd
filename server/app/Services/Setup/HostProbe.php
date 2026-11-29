<?php

namespace App\Services\Setup;

/**
 * Read-only facts about the host for the native installer (DECISIONS #34).
 * OS-specific code lives only in the implementations; every external call uses argv arrays.
 */
interface HostProbe
{
    public function isAdmin(): bool;

    /** 'Linux' or 'Windows' (PHP_OS_FAMILY) */
    public function osFamily(): string;

    /** e.g. 'ubuntu 24.04' or 'windows 10.0.19045' */
    public function osVersion(): string;

    /** e.g. 'x86_64' / 'AMD64' */
    public function arch(): string;

    public function ramBytes(): ?int;

    public function diskFreeBytes(string $path): ?int;

    /** @return array<int, string> listening port => owning program ('' if unknown); $proto 'tcp' or 'udp' */
    public function listeners(string $proto): array;

    /** Human description of an existing Docker XephyGuard install, or null. */
    public function dockerInstall(): ?string;

    /** true if any connected IPv4 address comes from DHCP, null if unknown. */
    public function usesDhcp(): ?bool;
}
