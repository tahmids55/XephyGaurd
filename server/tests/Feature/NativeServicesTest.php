<?php

namespace Tests\Feature;

use App\Services\Setup\NativeRuntime;
use App\Services\Setup\NativeTemplates;
use App\Services\Setup\SystemdServiceManager;
use App\Services\Setup\WinswServiceManager;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;
use Tests\TestCase;

/** Renders the real ccc-deploy/native/ templates into a temp dir; systemctl / sc.exe / WinSW are faked. */
class NativeServicesTest extends TestCase
{
    private string $dir;

    private array $env = ['DB_USERNAME' => 'xephyguard', 'DB_PASSWORD' => 'ab12', 'DB_DATABASE' => 'xephyguard',
        'XG_INTERNAL_TOKEN' => 'cd34', 'XG_ANALYSIS_TOKEN' => 'ef56', 'XG_CCC_IP' => '192.168.10.1', 'XG_LAB_NAME' => 'CSE Lab 3'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/xg-native-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function root(): string
    {
        return dirname(base_path()).'/ccc-deploy/native';
    }

    public function test_render_refuses_unknown_names_and_unsafe_values(): void
    {
        $this->assertSame('a /x/y b', NativeTemplates::render('a @@P@@ b', ['P' => '/x/y']));
        $this->assertSame('<e v="CSE Lab 3"/>', NativeTemplates::render('<e v="@@LAB_NAME@@"/>', ['LAB_NAME' => 'CSE Lab 3'], true));
        foreach (['/x;y', '/x y', "/x\ny", '/x"', '$X', 'a\\b', '', 'x@@P@@'] as $bad) {
            $this->assertThrows(fn () => NativeTemplates::render('@@P@@', ['P' => $bad]), InvalidArgumentException::class);
        }
        foreach (['a&b', 'a<b', '%PATH%'] as $bad) {
            $this->assertThrows(fn () => NativeTemplates::render('@@P@@', ['P' => $bad], true), InvalidArgumentException::class);
        }
        $this->assertThrows(fn () => NativeTemplates::render('@@P@@ @@Q@@', ['P' => 'x']), InvalidArgumentException::class);
        $this->assertThrows(fn () => NativeTemplates::render('@@LAB_NAME@@', ['LAB_NAME' => 'CSE Lab']), InvalidArgumentException::class);
    }

    public function test_render_allows_a_space_only_where_the_template_keeps_it_one_token(): void
    {
        $p = ['P' => 'C:/Program Files/X'];
        $this->assertSame('root "C:/Program Files/X/public";', NativeTemplates::render('root "@@P@@/public";', $p));
        $this->assertSame("# in C:/Program Files/X\nx", NativeTemplates::render("# in @@P@@\nx", $p));
        $this->assertSame('<executable>C:/Program Files/X</executable>', NativeTemplates::render('<executable>@@P@@</executable>', $p, true));
        $this->assertSame('<arguments>-p "C:/Program Files/X/"</arguments>', NativeTemplates::render('<arguments>-p "@@P@@/"</arguments>', $p, true));
        foreach (['root @@P@@/public;', "\"a\"\nroot @@P@@;", 'x "a" @@P@@'] as $t) {
            $this->assertThrows(fn () => NativeTemplates::render($t, $p), InvalidArgumentException::class, 'does not quote');
        }
        foreach (['<arguments>-p @@P@@</arguments>', '<stoparguments>-s @@P@@</stoparguments>'] as $t) {
            $this->assertThrows(fn () => NativeTemplates::render($t, $p, true), InvalidArgumentException::class, 'does not quote');
        }
    }

    public function test_windows_default_folders_with_spaces_render_every_template(): void
    {
        Process::fake(["*'query'*" => Process::result(exitCode: 1060), '*' => Process::result()]);
        touch($this->dir.'/WinSW-x64.exe');
        $data = $this->dir.'/Program Data/XephyGuard Server';
        $v = NativeTemplates::values('winsw', 'C:\\Program Files\\XephyGuard Server', $data, $this->env);
        NativeTemplates::install(new WinswServiceManager($this->dir.'/WinSW-x64.exe', "$data/services"), $this->root(), $v);

        $nginx = simplexml_load_file("$data/services/xephyguard-nginx.xml");
        $this->assertSame('C:/Program Files/XephyGuard Server/nginx/nginx.exe', (string) $nginx->executable);
        $this->assertSame("-p \"$data/\" -c \"$data/nginx/nginx.conf\"", (string) $nginx->arguments);
        $this->assertStringContainsString("datadir=\"$data/mysql\"\n", (string) file_get_contents("$data/mysql.cnf"));
        $this->assertStringContainsString("ssl_client_certificate \"$data/ca/ca.crt\";", (string) file_get_contents("$data/nginx/nginx.conf"));
    }

    public function test_linux_renders_configs_units_and_enables_nine_services(): void
    {
        Process::fake();
        $data = $this->dir.'/data';
        $v = NativeTemplates::values('systemd', '/opt/xephyguard', $data, $this->env);
        $msg = NativeTemplates::install(new SystemdServiceManager($this->dir.'/units'), $this->root(), $v);

        $this->assertSame('registered and enabled 9 services (not started)', $msg);
        $units = glob($this->dir.'/units/xephyguard-*.service');
        $this->assertCount(9, $units);
        $this->assertFileExists($this->dir.'/units/xephyguard-.service.d/hardening.conf');
        foreach ([...$units, "$data/nginx/nginx.conf", "$data/nginx/xg-php.conf", "$data/mysql.cnf", "$data/php/php-fpm.conf"] as $f) {
            $this->assertStringNotContainsString('@@', (string) file_get_contents($f), $f);
        }
        $this->assertStringContainsString("ExecStart=/opt/xephyguard/venv/bin/python -m xg_analysis serve\n",
            (string) file_get_contents($this->dir.'/units/xephyguard-analysis.service'));
        $this->assertSame("XG_DB_URL=mysql://xephyguard:ab12@127.0.0.1:3306/xephyguard\nXG_ANALYSIS_TOKEN=ef56\n",
            file_get_contents("$data/analysis.env"));
        $this->assertSame('0600', substr(sprintf('%o', fileperms("$data/analysis.env")), -4));
        // the proxy gets only the internal token (I-PROXY-13), analysis never sees it (I-ANALYSIS-17)
        $this->assertSame("XG_INTERNAL_TOKEN=cd34\n", file_get_contents("$data/proxy.env"));
        $this->assertSame('0600', substr(sprintf('%o', fileperms("$data/proxy.env")), -4));
        $this->assertStringContainsString("EnvironmentFile=$data/proxy.env\n",
            (string) file_get_contents($this->dir.'/units/xephyguard-proxy.service'));
        Process::assertRan(fn ($p) => $p->command === ['systemctl', 'daemon-reload']);
        Process::assertRan(fn ($p) => array_slice($p->command, 0, 3) === ['systemctl', 'enable', '--quiet'] && count($p->command) === 12);
    }

    public function test_windows_copies_winsw_installs_missing_services_as_virtual_accounts(): void
    {
        Process::fake(["*'query'*" => Process::result(exitCode: 1060), '*' => Process::result()]);
        touch($this->dir.'/WinSW-x64.exe');
        $data = $this->dir.'/data';
        $v = NativeTemplates::values('winsw', 'C:\\XephyGuard', $data, $this->env);
        NativeTemplates::install(new WinswServiceManager($this->dir.'/WinSW-x64.exe', "$data/services"), $this->root(), $v);

        $this->assertCount(9, glob("$data/services/xephyguard-*.exe"));
        $xml = simplexml_load_file("$data/services/xephyguard-discovery.xml");
        $this->assertSame('C:/XephyGuard/python/python.exe', (string) $xml->executable);
        $this->assertSame('CSE Lab 3', (string) $xml->xpath('env[@name="XG_LAB_NAME"]')[0]['value']);
        $this->assertFileDoesNotExist("$data/analysis.env");
        $this->assertFileDoesNotExist("$data/proxy.env");
        $proxy = simplexml_load_file("$data/services/xephyguard-proxy.xml");
        $this->assertSame('cd34', (string) $proxy->xpath('env[@name="XG_INTERNAL_TOKEN"]')[0]['value']);
        $analysis = simplexml_load_file("$data/services/xephyguard-analysis.xml");
        $this->assertSame('ef56', (string) $analysis->xpath('env[@name="XG_ANALYSIS_TOKEN"]')[0]['value']);
        $this->assertSame([], $analysis->xpath('env[@name="XG_INTERNAL_TOKEN"]'));
        $this->assertStringContainsString('upstream php    { server 127.0.0.1:9000; }', (string) file_get_contents("$data/nginx/nginx.conf"));
        Process::assertRan(fn ($p) => $p->command === ["$data/services/xephyguard-mysql.exe", 'install']);
        Process::assertRan(fn ($p) => $p->command === ['sc.exe', 'config', 'xephyguard-mysql', 'obj=', 'NT SERVICE\\xephyguard-mysql']);
    }

    public function test_mysql_init_sets_root_passwords_once_then_starts_mysql(): void
    {
        $m = new SystemdServiceManager($this->dir.'/units', 'xgtest');
        $v = NativeTemplates::values('systemd', '/opt/xephyguard', $this->dir, $this->env);
        $env = ['DB_ROOT_PASSWORD' => str_repeat('a1', 16)];
        $init = null;
        Process::fake(['*mysqld*' => function ($p) use (&$init) {
            $init = (string) file_get_contents($this->dir.'/mysql-init.sql');

            return Process::result();
        }, '*' => Process::result()]);

        $this->assertSame('datadir initialized; xephyguard-mysql running', NativeRuntime::mysql($m, $v, $env, fn () => true));
        $this->assertStringContainsString("CREATE USER 'root'@'127.0.0.1' IDENTIFIED BY '".str_repeat('a1', 16)."';", $init);
        $this->assertFileDoesNotExist($this->dir.'/mysql-init.sql');
        Process::assertRan(fn ($p) => $p->command === ['/opt/xephyguard/mysql/bin/mysqld', "--defaults-file={$this->dir}/mysql.cnf",
            '--initialize-insecure', "--init-file={$this->dir}/mysql-init.sql", '--user=xephyguard']);
        Process::assertRan(fn ($p) => array_slice($p->command, 0, 5) === ['chown', '-R', '-P', 'xgtest:xgtest', '--']);
        Process::assertRan(fn ($p) => $p->command === ['systemctl', 'start', 'xephyguard-mysql']);
        Process::assertRan(fn ($p) => $p->command === ['systemctl', 'reset-failed', 'xephyguard-mysql']);
        // The service account must be able to enter the data folder, without owning it.
        Process::assertRan(fn ($p) => $p->command === ['chgrp', '--', 'xgtest', $this->dir]);
        clearstatcache();
        $this->assertSame('0750', substr(sprintf('%o', fileperms($this->dir)), -4));

        touch($this->dir.'/mysql/mysql.ibd');
        $this->assertStringStartsWith('datadir already initialized', NativeRuntime::mysql($m, $v, $env, fn () => true));
        $this->assertThrows(fn () => NativeRuntime::mysql($m, $v, $env, fn () => false), \RuntimeException::class, 'did not answer');
        $this->assertThrows(fn () => NativeRuntime::mysql($m, $v, ['DB_ROOT_PASSWORD' => "x'; DROP USER root; --"], fn () => true),
            InvalidArgumentException::class);
        unlink($this->dir.'/mysql/mysql.ibd');
        touch($this->dir.'/mysql/stray');
        $this->assertThrows(fn () => NativeRuntime::mysql($m, $v, $env, fn () => true), \RuntimeException::class, 'not empty');
    }

    public function test_windows_start_accepts_already_running_and_fails_otherwise(): void
    {
        $m = new WinswServiceManager($this->dir.'/WinSW-x64.exe', $this->dir);
        Process::fake(['*' => Process::result(exitCode: 1056)]);
        $m->start(['xephyguard-mysql']);
        Process::fake(['*' => Process::result(output: 'access denied', exitCode: 5)]);
        $this->assertThrows(fn () => $m->start(['xephyguard-mysql']), \RuntimeException::class, 'access denied');
    }
}
