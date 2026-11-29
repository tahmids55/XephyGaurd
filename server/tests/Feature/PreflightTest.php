<?php

namespace Tests\Feature;

use App\Services\Setup\HostProbe;
use App\Services\Setup\Preflight;
use Tests\TestCase;

class PreflightTest extends TestCase
{
    /** Healthy Linux host; $o overrides a value per HostProbe method ('tcp' / 'udp' for listeners). */
    private function host(array $o = []): HostProbe
    {
        $v = $o + ['isAdmin' => true, 'osFamily' => 'Linux', 'osVersion' => 'ubuntu 24.04', 'arch' => 'x86_64',
            'ramBytes' => 8_000_000_000, 'diskFreeBytes' => 100_000_000_000, 'tcp' => [22 => 'sshd'], 'udp' => [],
            'dockerInstall' => null, 'usesDhcp' => false];
        $h = $this->createStub(HostProbe::class);
        foreach (['isAdmin', 'osFamily', 'osVersion', 'arch', 'ramBytes', 'diskFreeBytes', 'dockerInstall', 'usesDhcp'] as $m) {
            $h->method($m)->willReturn($v[$m]);
        }
        $h->method('listeners')->willReturnCallback(fn ($p) => $v[$p]);

        return $h;
    }

    /** @return array<string, array{check: string, ok: bool, level: string, detail: string, fix: string}> */
    private function run_(array $o = [], string $dir = '/nonexistent/xg'): array
    {
        return collect((new Preflight($this->host($o)))->run($dir))->keyBy('check')->all();
    }

    public function test_healthy_host_passes_all_checks(): void
    {
        $r = $this->run_();
        $this->assertCount(14, $r);
        $this->assertSame(['ok'], array_values(array_unique(array_column($r, 'level'))));
        $this->assertFalse(Preflight::hasErrors($r));
    }

    public function test_each_hard_requirement_is_an_error(): void
    {
        $cases = [
            'Administrator rights' => ['isAdmin' => false],
            '64-bit system' => ['arch' => 'aarch64'],
            'Memory' => ['ramBytes' => 2_000_000_000],
            'Disk space' => ['diskFreeBytes' => 5_000_000_000],
            'Port 443/TCP' => ['tcp' => [443 => 'apache2']],
            'Port 47474/UDP' => ['udp' => [47474 => '']],
            'No Docker install' => ['dockerInstall' => 'Docker containers: xephyguard-web-1'],
        ];
        foreach ($cases as $check => $o) {
            $r = $this->run_($o);
            $this->assertSame('error', $r[$check]['level'], $check);
            $this->assertNotSame('', $r[$check]['fix'], $check);
            $this->assertTrue(Preflight::hasErrors($r), $check);
        }
    }

    public function test_unknown_values_fail_instead_of_passing(): void
    {
        $r = $this->run_(['ramBytes' => null, 'diskFreeBytes' => null, 'usesDhcp' => null]);
        $this->assertSame('error', $r['Memory']['level']);
        $this->assertSame('error', $r['Disk space']['level']);
        $this->assertSame('warning', $r['Fixed IP address']['level']);
    }

    public function test_soft_checks_are_warnings(): void
    {
        $r = $this->run_(['osVersion' => 'debian 12', 'usesDhcp' => true]);
        $this->assertSame('warning', $r['Operating system']['level']);
        $this->assertSame('warning', $r['Fixed IP address']['level']);
        $this->assertFalse(Preflight::hasErrors($r));
    }

    public function test_windows_version_and_unsupported_os(): void
    {
        $win = ['osFamily' => 'Windows', 'osVersion' => 'windows 10.0.22631'];
        $this->assertSame('ok', $this->run_($win)['Operating system']['level']);
        $this->assertSame('error', $this->run_(['osVersion' => 'windows 6.1.7601'] + $win)['Operating system']['level']);
        $this->assertSame('error', $this->run_(['osFamily' => 'Darwin'])['Operating system']['level']);
    }

    public function test_port_owner_is_named_in_detail(): void
    {
        $r = $this->run_(['tcp' => [80 => 'nginx'], 'udp' => [47474 => '']]);
        $this->assertStringContainsString('nginx', $r['Port 80/TCP']['detail']);
        $this->assertStringContainsString('unknown program', $r['Port 47474/UDP']['detail']);
    }

    public function test_existing_native_install_is_an_error(): void
    {
        $dir = sys_get_temp_dir().'/xg-preflight-'.bin2hex(random_bytes(4));
        mkdir($dir);
        touch("$dir/.env");
        try {
            $this->assertSame('error', $this->run_([], $dir)['No native install']['level']);
        } finally {
            unlink("$dir/.env");
            rmdir($dir);
        }
    }

    public function test_command_json_and_exit_code(): void
    {
        $this->app->instance(HostProbe::class, $this->host());
        $this->artisan('xephyguard:preflight', ['--json' => true, '--data-dir' => '/nonexistent/xg'])
            ->expectsOutputToContain('"ok": true')->assertExitCode(0);

        $this->app->instance(HostProbe::class, $this->host(['tcp' => [8443 => 'java']]));
        $this->artisan('xephyguard:preflight', ['--data-dir' => '/nonexistent/xg'])
            ->expectsOutputToContain('Used by java')->assertExitCode(1);
    }
}
