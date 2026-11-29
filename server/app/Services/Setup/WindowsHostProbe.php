<?php

namespace App\Services\Setup;

use Illuminate\Support\Facades\Process;

/** Not run on real Windows yet (compile-checked only). */
class WindowsHostProbe implements HostProbe
{
    use DetectsDockerInstall;

    public function isAdmin(): bool
    {
        return Process::timeout(10)->run(['net', 'session'])->successful();
    }

    public function osFamily(): string
    {
        return PHP_OS_FAMILY;
    }

    public function osVersion(): string
    {
        return 'windows '.php_uname('r').(preg_match('/build (\d+)/', php_uname('v'), $b) ? '.'.$b[1] : '');
    }

    public function arch(): string
    {
        return php_uname('m');
    }

    public function ramBytes(): ?int
    {
        $out = $this->ps('(Get-CimInstance Win32_ComputerSystem).TotalPhysicalMemory');

        return ctype_digit($out) ? (int) $out : null;
    }

    public function diskFreeBytes(string $path): ?int
    {
        $free = @disk_free_space($path);

        return $free === false ? null : (int) $free;
    }

    public function listeners(string $proto): array
    {
        $r = Process::timeout(10)->run(['netstat', '-ano']);
        $ports = [];
        foreach ($r->successful() ? preg_split('/\R/', $r->output()) : [] as $line) {
            $c = preg_split('/\s+/', trim($line));
            if (count($c) < 4 || strcasecmp($c[0], $proto) !== 0 || ! preg_match('/:(\d+)$/', $c[1], $p)
                || ($proto === 'tcp' && ($c[3] ?? '') !== 'LISTENING')) {
                continue;
            }
            $pid = end($c);
            $t = Process::timeout(10)->run(['tasklist', '/FI', "PID eq $pid", '/FO', 'CSV', '/NH']);
            $ports[(int) $p[1]] = preg_match('/^"([^"]+)"/', trim($t->output()), $n) ? $n[1] : '';
        }

        return $ports;
    }

    public function usesDhcp(): ?bool
    {
        $out = $this->ps('(Get-NetIPInterface -AddressFamily IPv4 -Dhcp Enabled -ConnectionState Connected | Measure-Object).Count');

        return ctype_digit($out) ? (int) $out > 0 : null;
    }

    private function ps(string $cmd): string
    {
        $r = Process::timeout(20)->run(['powershell', '-NoProfile', '-NonInteractive', '-Command', $cmd]);

        return $r->successful() ? trim($r->output()) : '';
    }
}
