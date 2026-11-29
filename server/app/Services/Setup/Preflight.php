<?php

namespace App\Services\Setup;

/**
 * Checks before the native installer changes anything (DECISIONS #34, docs/plan/ccc-installer.md).
 * Read-only. Same result shape as Doctor: check, ok, level (ok|warning|error), detail, fix.
 */
class Preflight
{
    public const MIN_RAM = 3_758_096_384; // 3.5 GiB: a "4 GB" PC reports a little less to the OS

    public const MIN_DISK = 20_000_000_000;

    /** port => [proto, service] */
    public const PORTS = [
        80 => ['tcp', 'dashboard (HTTP)'], 443 => ['tcp', 'dashboard (HTTPS)'], 8443 => ['tcp', 'agent mTLS'],
        8080 => ['tcp', 'lab proxy'], 3306 => ['tcp', 'MySQL'], 47474 => ['udp', 'agent discovery'],
    ];

    public function __construct(private HostProbe $host) {}

    public static function forThisOs(): HostProbe
    {
        return PHP_OS_FAMILY === 'Windows' ? new WindowsHostProbe : new LinuxHostProbe;
    }

    public static function defaultDataDir(): string
    {
        return PHP_OS_FAMILY === 'Windows' ? 'C:\\ProgramData\\XephyGuard' : '/var/lib/xephyguard';
    }

    /** @return list<array{check: string, ok: bool, level: string, detail: string, fix: string}> */
    public function run(string $dataDir): array
    {
        $r = [];
        $add = function (string $check, bool $ok, string $detail, string $fix = '', string $level = 'error') use (&$r) {
            $r[] = ['check' => $check, 'ok' => $ok, 'level' => $ok ? 'ok' : $level, 'detail' => $detail, 'fix' => $ok ? '' : $fix];
        };
        $win = $this->host->osFamily() === 'Windows';

        $add('Administrator rights', $this->host->isAdmin(), $this->host->isAdmin() ? 'Running as administrator' : 'Not running as administrator',
            $win ? 'Right-click the installer and choose "Run as administrator"' : 'Run with sudo');

        $os = $this->host->osVersion();
        if ($win) {
            $add('Operating system', str_starts_with($os, 'windows 10.0'), $os, 'Use Windows 10 or 11 (64-bit)');
        } elseif ($this->host->osFamily() === 'Linux') {
            $add('Operating system', $os === 'ubuntu 24.04', $os, 'Only Ubuntu 24.04 is tested; other systems may fail', 'warning');
        } else {
            $add('Operating system', false, $this->host->osFamily(), 'Use Ubuntu 24.04 or Windows 10/11');
        }

        $arch = $this->host->arch();
        $add('64-bit system', in_array(strtolower($arch), ['x86_64', 'amd64'], true), $arch, 'Use a 64-bit Intel/AMD PC (x86_64)');

        $ram = $this->host->ramBytes();
        $add('Memory', $ram !== null && $ram >= self::MIN_RAM, $ram === null ? 'Could not read memory size' : self::gb($ram).' GB RAM',
            'The server needs at least 4 GB RAM');

        $probe = $dataDir;
        while (! is_dir($probe) && dirname($probe) !== $probe) {
            $probe = dirname($probe);
        }
        $disk = $this->host->diskFreeBytes($probe);
        $add('Disk space', $disk !== null && $disk >= self::MIN_DISK, $disk === null ? "Could not read free space on $probe" : self::gb($disk)." GB free on $probe",
            'Free at least 20 GB on that drive or choose another data folder');

        $listen = ['tcp' => $this->host->listeners('tcp'), 'udp' => $this->host->listeners('udp')];
        foreach (self::PORTS as $port => [$proto, $what]) {
            $busy = array_key_exists($port, $listen[$proto]);
            $owner = $busy ? ($listen[$proto][$port] ?: 'an unknown program') : '';
            $add("Port $port/".strtoupper($proto), ! $busy, $busy ? "Used by $owner (needed for $what)" : "Free ($what)",
                "Stop or uninstall $owner, or move it to another port, then run the check again");
        }

        $docker = $this->host->dockerInstall();
        $add('No Docker install', $docker === null, $docker ?? 'No XephyGuard Docker containers',
            'This PC already runs the Docker version. Back it up (xephyguard-ccc backup) and remove it first');

        $env = $dataDir.DIRECTORY_SEPARATOR.'.env';
        $native = is_file($env);
        $add('No native install', ! $native, $native ? "Found $env" : 'No existing data folder settings',
            'XephyGuard is already installed here. Use "xephyguard-server doctor", or uninstall first');

        $dhcp = $this->host->usesDhcp();
        $add('Fixed IP address', $dhcp === false, match ($dhcp) {
            true => 'This PC gets its address from DHCP', null => 'Could not check', false => 'Address is fixed'
        }, 'Give this PC a fixed IP (or a DHCP reservation): lab PCs connect to this address', 'warning');

        return $r;
    }

    public static function hasErrors(array $results): bool
    {
        return collect($results)->contains(fn ($c) => $c['level'] === 'error');
    }

    private static function gb(int $bytes): string
    {
        return (string) round($bytes / 1e9, 1);
    }
}
