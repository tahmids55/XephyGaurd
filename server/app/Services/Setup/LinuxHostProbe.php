<?php

namespace App\Services\Setup;

use Illuminate\Support\Facades\Process;

class LinuxHostProbe implements HostProbe
{
    use DetectsDockerInstall;

    public function isAdmin(): bool
    {
        return function_exists('posix_geteuid') && posix_geteuid() === 0;
    }

    public function osFamily(): string
    {
        return PHP_OS_FAMILY;
    }

    public function osVersion(): string
    {
        $f = @parse_ini_file('/etc/os-release') ?: [];

        return trim(($f['ID'] ?? 'linux').' '.($f['VERSION_ID'] ?? ''));
    }

    public function arch(): string
    {
        return php_uname('m');
    }

    public function ramBytes(): ?int
    {
        $m = @file_get_contents('/proc/meminfo') ?: '';

        return preg_match('/^MemTotal:\s+(\d+)\s+kB/m', $m, $x) ? (int) $x[1] * 1024 : null;
    }

    public function diskFreeBytes(string $path): ?int
    {
        $free = @disk_free_space($path);

        return $free === false ? null : (int) $free;
    }

    public function listeners(string $proto): array
    {
        $r = Process::timeout(10)->run(['ss', '-Hln'.($proto === 'udp' ? 'u' : 't').'p']);

        return $r->successful() ? self::parseSs($r->output()) : [];
    }

    /** @return array<int, string> */
    public static function parseSs(string $out): array
    {
        $ports = [];
        foreach (preg_split('/\R/', trim($out)) as $line) {
            $c = preg_split('/\s+/', trim($line));
            if (count($c) < 4 || ! preg_match('/:(\d+)$/', $c[3], $p)) {
                continue;
            }
            $owner = preg_match('/users:\(\("([^"]+)"/', $line, $u) ? $u[1] : '';
            $ports[(int) $p[1]] = ($ports[(int) $p[1]] ?? '') ?: $owner;
        }

        return $ports;
    }

    public function usesDhcp(): ?bool
    {
        $r = Process::timeout(10)->run(['ip', '-o', '-4', 'addr', 'show', 'scope', 'global']);

        return $r->successful() ? str_contains($r->output(), ' dynamic') : null;
    }
}
