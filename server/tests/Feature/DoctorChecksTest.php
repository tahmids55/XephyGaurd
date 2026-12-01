<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\CertificateAuthority;
use App\Services\HealthChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsLab;
use Tests\TestCase;

/** Step 1.4 doctor checks: CA key mode, queue worker, scheduler heartbeat, Reverb, PAC, mTLS :8443. */
class DoctorChecksTest extends TestCase
{
    use BuildsLab, RefreshDatabase;

    private ?string $pac = null;

    /** @var array<int, array<string, string>>|int|null */
    private array|int|null $runtimes = 503;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLab();
        Setting::put('ccc_ip', '127.0.0.1');
        Http::fake(['*' => function ($req) {
            if (str_ends_with($req->url(), '/api/v2/runtimes')) {
                return is_array($this->runtimes) ? Http::response($this->runtimes) : Http::response('', $this->runtimes ?? 503);
            }

            return $this->pac === null ? Http::response('', 404) : Http::response($this->pac);
        }]);
    }

    private function check(string $name): ?array
    {
        return collect(app(HealthChecks::class)->run())->firstWhere('check', $name);
    }

    /** A port on 127.0.0.1 that nothing listens on. */
    private function closedPort(): int
    {
        $srv = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($srv, false), ':'), 1);
        fclose($srv);

        return $port;
    }

    public function test_readable_ca_key_is_an_error_and_fails_the_command(): void
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            $this->markTestSkipped('POSIX modes only');
        }
        $key = CertificateAuthority::fromConfig()->keyPath();
        $this->assertTrue($this->check('CA key permissions')['ok']);
        chmod($key, 0644);
        $c = $this->check('CA key permissions');
        $this->assertFalse($c['ok']);
        $this->assertSame('error', $c['level']);
        $this->assertStringContainsString('chmod 600', $c['fix']);
        $this->artisan('xephyguard:doctor', ['--json' => true])->assertExitCode(1);
        chmod($key, 0600);
    }

    public function test_job_waiting_over_five_minutes_flags_the_worker(): void
    {
        $this->assertTrue($this->check('Queue worker')['ok']);
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0,
            'available_at' => time() - 600, 'created_at' => time() - 600]);
        $c = $this->check('Queue worker');
        $this->assertFalse($c['ok']);
        $this->assertSame('warning', $c['level']);
    }

    public function test_scheduler_heartbeat_is_written_by_the_schedule_and_checked_for_age(): void
    {
        $this->assertFalse($this->check('Scheduler')['ok']);
        $event = collect(app(Schedule::class)->events())->firstWhere('description', 'xg-heartbeat');
        $this->assertNotNull($event);
        $event->run($this->app);
        $this->assertTrue($this->check('Scheduler')['ok']);
        Cache::forever(HealthChecks::HEARTBEAT_KEY, time() - 600);
        $this->assertFalse($this->check('Scheduler')['ok']);
    }

    public function test_reverb_check_follows_the_configured_port(): void
    {
        $srv = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($srv, false), ':'), 1);
        config(['reverb.servers.reverb.host' => '0.0.0.0', 'reverb.servers.reverb.port' => $port]);
        $this->assertTrue($this->check('Live updates (Reverb)')['ok']);
        fclose($srv);
        $c = $this->check('Live updates (Reverb)');
        $this->assertFalse($c['ok']);
        $this->assertStringContainsString("127.0.0.1:$port", $c['detail']);
    }

    public function test_pac_is_checked_only_in_proxy_only_mode(): void
    {
        Setting::put('network_mode', 'gateway');
        $this->assertNull($this->check('Proxy auto-config (PAC)'));
        Setting::put('network_mode', 'proxy_only');
        $this->assertFalse($this->check('Proxy auto-config (PAC)')['ok']);
        $this->pac = 'function FindProxyForURL(url, host) { return "DIRECT"; }';
        $this->assertTrue($this->check('Proxy auto-config (PAC)')['ok']);
    }

    public function test_native_install_skips_the_dns_check_and_names_systemd_services(): void
    {
        $this->assertNotNull($this->check('Lab DNS resolver'));
        $this->assertStringContainsString('docker compose', $this->check('Scheduler')['fix']);
        config(['xephyguard.native' => true]);
        $this->assertNull($this->check('Lab DNS resolver'));
        $this->assertStringNotContainsString('docker', $this->check('Scheduler')['fix']);
        $this->assertStringContainsString('xephyguard-scheduler', $this->check('Scheduler')['fix']);
    }

    public function test_native_proxy_holding_the_lab_root_key_is_an_error(): void
    {
        $this->assertNull($this->check('Proxy interception CA'));   // Docker: xephyguard-ccc doctor checks it
        config(['xephyguard.native' => true, 'xephyguard.ca_dir' => ($d = sys_get_temp_dir().'/xg-doc-'.bin2hex(random_bytes(4))).'/ca']);
        $ca = CertificateAuthority::fromConfig();
        $ca->create('Lab');
        mkdir("$d/mitmproxy");
        $this->assertSame('Missing or not published: '."$d/mitmproxy/mitmproxy-ca-cert.pem", $this->check('Proxy interception CA')['detail']);
        copy($ca->certPath(), "$d/mitmproxy/mitmproxy-ca-cert.pem");   // what native installs before plan step 3.6 wrote
        $c = $this->check('Proxy interception CA');
        $this->assertFalse($c['ok']);
        $this->assertSame('error', $c['level']);
        $this->assertSame('The proxy holds the lab root CA key', $c['detail']);
        $this->assertStringContainsString('xephyguard-server setup', $c['fix']);
        $ca->ensureInterceptionCa("$d/mitmproxy", ['IP:192.168.10.1']);
        $this->assertTrue($this->check('Proxy interception CA')['ok']);
        array_map('unlink', [...glob("$d/ca/*"), ...glob("$d/mitmproxy/*")]);
        rmdir("$d/ca");
        rmdir("$d/mitmproxy");
        rmdir($d);
    }

    public function test_mtls_endpoint_down_is_reported_with_a_fix(): void
    {
        config(['xephyguard.agent_port' => $this->closedPort()]);
        $c = $this->check('Agent endpoint (mTLS)');
        $this->assertFalse($c['ok']);
        $this->assertSame('warning', $c['level']);
        $this->assertStringContainsString('nginx', $c['fix']);
        Setting::put('ccc_ip', null);
        $this->assertStringContainsString('CCC IP is not set', $this->check('Agent endpoint (mTLS)')['detail']);
    }

    public function test_code_runner_doctor_check_for_native_windows_linux_and_docker(): void
    {
        Setting::put('ccc_ip', '');   // skip the 1 s TCP probes: this test calls HealthChecks several times
        config([
            'xephyguard.native' => true,
            'xephyguard.piston_url' => 'http://127.0.0.1:2000',
            'xephyguard.piston_versions' => ['c' => '*', 'cpp' => '*', 'python' => '*', 'java' => '*'],
        ]);
        $runFor = fn (string $os) => collect((new HealthChecks($os))->run())->firstWhere('check', 'Code runner');

        // Native Linux (.deb) has no runner (DECISIONS #41).
        $this->assertNull($runFor('Linux'));

        // Native Windows: runner down -> warning naming xephyguard-runner.
        $this->runtimes = 503;
        $down = $runFor('Windows');
        $this->assertSame([false, 'warning'], [$down['ok'], $down['level']]);
        $this->assertStringContainsString('http://127.0.0.1:2000', $down['detail']);
        $this->assertStringContainsString('xephyguard-runner', $down['fix']);

        // Partial languages -> warning listing missing ones.
        $this->runtimes = [
            ['language' => 'c', 'version' => '16.2.0'],
            ['language' => 'c++', 'version' => '16.2.0'],
        ];
        $partial = $runFor('Windows');
        $this->assertFalse($partial['ok']);
        $this->assertSame('Missing languages: Python, Java (has: C (16.2.0), C++ (16.2.0))', $partial['detail']);

        // All 4 languages present -> ok.
        $this->runtimes = [
            ['language' => 'c', 'version' => '16.2.0'],
            ['language' => 'c++', 'version' => '16.2.0'],
            ['language' => 'python', 'version' => '3.13.17'],
            ['language' => 'java', 'version' => '21.0.13'],
        ];
        $ok = $runFor('Windows');
        $this->assertTrue($ok['ok']);
        $this->assertSame('C (16.2.0), C++ (16.2.0), Python (3.13.17), Java (21.0.13)', $ok['detail']);

        // Specific configured version mismatch -> warning naming the missing version.
        config(['xephyguard.piston_versions.java' => '15.0.2']);
        $mismatch = $runFor('Windows');
        $this->assertFalse($mismatch['ok']);
        $this->assertStringContainsString('Java (15.0.2)', $mismatch['detail']);

        // Docker install gets the Docker fix hint.
        config(['xephyguard.native' => false]);
        $this->runtimes = 503;
        $docker = $runFor('Linux');
        $this->assertFalse($docker['ok']);
        $this->assertStringContainsString('xg-piston-packages.sh', $docker['fix']);
    }
}
