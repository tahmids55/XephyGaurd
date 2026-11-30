<?php

namespace Tests\Feature;

use App\Models\Lab;
use App\Models\Setting;
use App\Models\User;
use App\Services\CertificateAuthority;
use App\Services\Setup\MysqlProvisioner;
use App\Services\Setup\ServiceManager;
use Dotenv\Dotenv;
use Illuminate\Testing\PendingCommand;
use InvalidArgumentException;
use Tests\TestCase;

/** Install part 2 on SQLite: a pre-seeded `.env` keeps DB_CONNECTION=sqlite (EnvWriter never overwrites values). */
class InstallStepsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/xg-steps-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents($this->dir.'/.env', "DB_CONNECTION=sqlite\nDB_DATABASE=:memory:\n");
        $this->app->instance(ServiceManager::class, new class implements ServiceManager
        {
            public function kind(): string
            {
                return 'systemd';
            }

            public function register(array $files): array
            {
                return array_keys($files);
            }

            public array $started = [];

            public function enter(string $dataDir): void {}

            public function grant(array $paths): void {}

            public function start(array $ids): void
            {
                $this->started = [...$this->started, ...$ids];
            }

            public array $restarted = [];

            public function restart(array $ids): void
            {
                $this->restarted = [...$this->restarted, ...$ids];
            }
        });
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() && ! $f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    private function install(): PendingCommand
    {
        return $this->artisan('xephyguard:install', ['--data-dir' => $this->dir, '--ccc-ip' => '192.168.10.1',
            '--lab-subnet' => '192.168.10.0/24', '--lab-name' => 'CSE Lab 3', '--timezone' => 'Asia/Dhaka']);
    }

    private function state(): array
    {
        return json_decode((string) file_get_contents($this->dir.'/install-state.json'), true)['done'];
    }

    public function test_full_install_migrates_creates_ca_bootstraps_proxy_only(): void
    {
        $this->install()->expectsOutputToContain('[database] not MySQL; skipped')
            ->doesntExpectOutputToContain('base64:')->assertSuccessful();
        $this->assertSame(['services', 'mysql', 'database', 'migrate', 'proxy_only', 'ca', 'bootstrap', 'interception_ca', 'start'], $this->state());
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->dir.'/install-state.json')), -4));
        $this->assertSame('proxy_only', Setting::get('network_mode'));
        $this->assertSame('192.168.10.1', Setting::get('ccc_ip'));
        $this->assertSame('CSE Lab 3', Lab::query()->first()->name);
        $this->assertNotNull(Lab::query()->first()->enroll_key_hash);
        foreach (['ca.crt', 'ca.key', 'server.crt', 'server.key'] as $f) {
            $this->assertFileExists($this->dir.'/ca/'.$f);
        }
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->dir.'/ca/ca.key')), -4));
        $net = json_decode((string) file_get_contents($this->dir.'/net/state.json'), true);
        $this->assertSame('proxy_only', $net['network_mode']);
        $this->assertInterceptionCa();
        $this->assertCount(10, $this->app->make(ServiceManager::class)->started);
        $this->assertDirectoryExists($this->dir.'/storage/framework/views');
        $this->assertDirectoryExists($this->dir.'/nginx/tmp');   // nginx creates its temp folders only one level deep
    }

    /** mitmproxy holds its own CA, never the lab root key (DECISIONS #33); agents get its cert (S-75). */
    private function assertInterceptionCa(): void
    {
        $ca = new CertificateAuthority($this->dir.'/ca');
        $bundle = (string) file_get_contents($this->dir.'/mitmproxy/mitmproxy-ca.pem');
        $this->assertStringNotContainsString(trim((string) file_get_contents($this->dir.'/ca/ca.key')), $bundle);
        $this->assertFalse($ca->isLabRootCert($this->dir.'/mitmproxy/mitmproxy-ca.pem'));
        $this->assertTrue(openssl_x509_check_private_key($bundle, openssl_pkey_get_private($bundle)));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->dir.'/mitmproxy/mitmproxy-ca.pem')), -4));
        $crt = (string) file_get_contents($this->dir.'/ca/interception-ca.crt');
        $this->assertSame($crt, file_get_contents($this->dir.'/mitmproxy/mitmproxy-ca-cert.pem'));
        $this->assertSame(openssl_x509_fingerprint($bundle, 'sha256'), $ca->interceptionFingerprint());
        $ext = openssl_x509_parse($crt)['extensions'];
        $this->assertStringContainsString('pathlen:0', $ext['basicConstraints']);
        foreach (['IP:192.168.10.1/255.255.255.255', 'DNS:xephyguard-ccc', 'DNS:localhost'] as $n) {
            $this->assertStringContainsString($n, $ext['nameConstraints']);
        }
    }

    public function test_rerun_replaces_an_old_lab_root_proxy_bundle_and_restarts_the_proxy(): void
    {
        $this->install()->assertSuccessful();
        $m = $this->app->make(ServiceManager::class);
        $fp = (new CertificateAuthority($this->dir.'/ca'))->interceptionFingerprint();
        $this->install()->expectsOutputToContain('[interception_ca] already done')->assertSuccessful();
        $this->assertSame($fp, (new CertificateAuthority($this->dir.'/ca'))->interceptionFingerprint());

        // An install from before this step: lab key in the bundle, a .p12 mitmproxy made from it, no interception_ca.
        file_put_contents($this->dir.'/mitmproxy/mitmproxy-ca.pem', file_get_contents($this->dir.'/ca/ca.key').file_get_contents($this->dir.'/ca/ca.crt'));
        touch($this->dir.'/mitmproxy/mitmproxy-ca.p12');
        unlink($this->dir.'/ca/interception-ca.crt');
        $state = json_decode((string) file_get_contents($this->dir.'/install-state.json'), true);
        $state['done'] = array_values(array_diff($state['done'], ['interception_ca']));
        file_put_contents($this->dir.'/install-state.json', json_encode($state));
        $this->install()->expectsOutputToContain('[interception_ca] interception CA created; xephyguard-proxy restarted')
            ->expectsOutputToContain('[start] started 10 services')->assertSuccessful();
        $this->assertSame(['xephyguard-proxy'], $m->restarted);
        $this->assertFileDoesNotExist($this->dir.'/mitmproxy/mitmproxy-ca.p12');
        $this->assertInterceptionCa();
    }

    public function test_next_step_shows_setup_token_until_an_admin_exists_and_never_logs_it(): void
    {
        $this->install()->assertSuccessful();
        $token = Dotenv::parse((string) file_get_contents($this->dir.'/.env'))['XG_SETUP_TOKEN'];
        $this->install()->expectsOutputToContain('https://127.0.0.1/setup')->expectsOutputToContain("setup token $token")->assertSuccessful();
        $this->assertStringNotContainsString($token, (string) file_get_contents($this->dir.'/install.log'));
        User::factory()->create(['role' => 'admin']);
        $this->install()->expectsOutputToContain('and sign in')->doesntExpectOutputToContain($token)->assertSuccessful();
    }

    public function test_rerun_skips_finished_steps(): void
    {
        $this->install()->assertSuccessful();
        $crt = file_get_contents($this->dir.'/ca/server.crt');
        $this->install()->expectsOutputToContain('[ca] already done')->expectsOutputToContain('[bootstrap] already done')
            ->expectsOutputToContain('[database] already done')->assertSuccessful();
        $this->assertSame($crt, file_get_contents($this->dir.'/ca/server.crt'));
    }

    public function test_rerun_repeats_the_upgrade_steps(): void
    {
        $this->install()->assertSuccessful();
        $m = $this->app->make(ServiceManager::class);
        $m->started = [];
        // An upgrade: services, templates and migrations may be new, and the installer stopped every service.
        $this->install()->expectsOutputToContain('[services] registered and enabled')
            ->expectsOutputToContain('[mysql] not MySQL; skipped')->expectsOutputToContain('[migrate] ok')
            ->expectsOutputToContain('[start] started 10 services')->assertSuccessful();
        $this->assertContains('xephyguard-screen', $m->started);
    }

    public function test_failed_step_stops_and_next_run_resumes(): void
    {
        touch($this->dir.'/ca');                          // a file where the CA folder should go
        $this->install()->expectsOutputToContain('Install stopped at [ca]')->expectsOutputToContain('Fix: Could not create the lab CA')
            ->assertFailed();
        $this->assertSame(['services', 'mysql', 'database', 'migrate', 'proxy_only'], $this->state());
        $log = (string) file_get_contents($this->dir.'/install.log');
        $this->assertMatchesRegularExpression('/ INFO \\[migrate\\] ok\n/', $log);
        $this->assertMatchesRegularExpression('/ ERROR \\[ca\\] .*\n.* FIX Could not create the lab CA/', $log);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->dir.'/install.log')), -4));
        unlink($this->dir.'/ca');
        $this->install()->expectsOutputToContain('[proxy_only] already done')->expectsOutputToContain('[migrate] ok')->assertSuccessful();
        $this->assertSame(['services', 'mysql', 'database', 'migrate', 'proxy_only', 'ca', 'bootstrap', 'interception_ca', 'start'], $this->state());
        $this->assertStringContainsString('INFO install steps complete', (string) file_get_contents($this->dir.'/install.log'));
    }

    public function test_unknown_db_connection_fails_before_any_step(): void
    {
        file_put_contents($this->dir.'/.env', "DB_CONNECTION=oracle\n");
        $this->install()->expectsOutputToContain('not a known connection')->assertFailed();
        $this->assertFileDoesNotExist($this->dir.'/install-state.json');
    }

    public function test_mysql_statements_quote_password_and_reject_bad_names(): void
    {
        $q = fn (string $s) => "'".str_replace("'", "''", $s)."'";
        $sql = MysqlProvisioner::statements('xephyguard', 'xephyguard', "p'w", $q);
        $this->assertSame('CREATE DATABASE IF NOT EXISTS `xephyguard` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci', $sql[0]);
        $this->assertContains("CREATE USER IF NOT EXISTS 'xephyguard'@'127.0.0.1' IDENTIFIED BY 'p''w'", $sql);
        $this->assertContains("GRANT ALL PRIVILEGES ON `xephyguard`.* TO 'xephyguard'@'localhost'", $sql);
        $this->assertCount(7, $sql);
        foreach ([['x`; DROP', 'u', 'p'], ['db', "u'@'%", 'p'], ['db', 'u', ''], ['db', 'u', "p\n"]] as [$d, $u, $p]) {
            try {
                MysqlProvisioner::statements($d, $u, $p, $q);
                $this->fail("accepted $d / $u");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
