<?php

namespace Tests\Feature;

use App\Services\Setup\NativeRuntime;
use App\Services\Setup\NativeTemplates;
use App\Services\Setup\SystemdServiceManager;
use App\Services\Setup\WinswServiceManager;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;
use Tests\Concerns\AssertsFileMode;
use Tests\TestCase;

/** Renders the real ccc-deploy/native/ templates into a temp dir; systemctl / sc.exe / WinSW are faked. */
class NativeServicesTest extends TestCase
{
    use AssertsFileMode;

    private string $dir;

    private array $env = ['DB_USERNAME' => 'xephyguard', 'DB_PASSWORD' => 'ab12', 'DB_DATABASE' => 'xephyguard',
        'XG_INTERNAL_TOKEN' => 'cd34', 'XG_ANALYSIS_TOKEN' => 'ef56', 'XG_CCC_IP' => '192.168.10.1', 'XG_LAB_NAME' => 'CSE Lab 3',
        'SCREEN_GATEWAY_SECRET' => 'gw78'];

    protected function setUp(): void
    {
        parent::setUp();
        // Forward slashes: the templates write C:/... paths for WinSW and nginx, and the expectations are built from this.
        $this->dir = str_replace('\\', '/', sys_get_temp_dir()).'/xg-native-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function root(): string
    {
        return dirname(base_path()).'/misc/ccc-deploy/native';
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
        Process::fake(['*query*' => Process::result(exitCode: 1060), '*' => Process::result()]);
        touch($this->dir.'/WinSW-x64.exe');
        $data = $this->dir.'/Program Data/XephyGuard Server';
        $v = NativeTemplates::values('winsw', 'C:\\Program Files\\XephyGuard Server', $data, $this->env);
        NativeTemplates::install(new WinswServiceManager($this->dir.'/WinSW-x64.exe', "$data/services"), $this->root(), $v);

        $nginx = simplexml_load_file("$data/services/xephyguard-nginx.xml");
        $this->assertSame('C:/Program Files/XephyGuard Server/nginx/nginx.exe', (string) $nginx->executable);
        $this->assertSame("-p \"$data/\" -c \"$data/nginx/nginx.conf\"", (string) $nginx->arguments);
        $runner = simplexml_load_file("$data/services/xephyguard-runner.xml");
        $this->assertSame('C:/Program Files/XephyGuard Server/runner/xephyguard-runner.exe', (string) $runner->executable);
        $this->assertSame("-addr 127.0.0.1:2000 -slots 8 -work-dir \"$data/runner\"", (string) $runner->arguments);
        $this->assertSame('C:/Program Files/XephyGuard Server/runner/mingw/bin/gcc.exe', (string) $runner->xpath('env[@name="XG_RUNNER_GCC"]')[0]['value']);
        $this->assertStringContainsString("datadir=\"$data/mysql\"\n", (string) file_get_contents("$data/mysql.cnf"));
        $this->assertStringContainsString("ssl_client_certificate \"$data/ca/ca.crt\";", (string) file_get_contents("$data/nginx/nginx.conf"));
    }

    public function test_linux_renders_configs_units_and_enables_nine_services(): void
    {
        Process::fake();
        $data = $this->dir.'/data';
        $v = NativeTemplates::values('systemd', '/opt/xephyguard', $data, $this->env);
        $msg = NativeTemplates::install(new SystemdServiceManager($this->dir.'/units'), $this->root(), $v);

        $this->assertSame('registered and enabled 10 services (not started)', $msg);
        $units = glob($this->dir.'/units/xephyguard-*.service');
        $this->assertCount(10, $units);
        $this->assertFileExists($this->dir.'/units/xephyguard-.service.d/hardening.conf');
        foreach ([...$units, "$data/nginx/nginx.conf", "$data/nginx/xg-php.conf", "$data/mysql.cnf", "$data/php/php-fpm.conf"] as $f) {
            $this->assertStringNotContainsString('@@', (string) file_get_contents($f), $f);
        }
        $this->assertStringContainsString("ExecStart=/opt/xephyguard/venv/bin/python -m xg_analysis serve\n",
            (string) file_get_contents($this->dir.'/units/xephyguard-analysis.service'));
        $this->assertSame("XG_DB_URL=mysql://xephyguard:ab12@127.0.0.1:3306/xephyguard\nXG_ANALYSIS_TOKEN=ef56\n",
            file_get_contents("$data/analysis.env"));
        $this->assertFileMode('0600', "$data/analysis.env");
        // the proxy gets only the internal token (I-PROXY-13), analysis never sees it (I-ANALYSIS-17)
        $this->assertSame("XG_INTERNAL_TOKEN=cd34\n", file_get_contents("$data/proxy.env"));
        $this->assertFileMode('0600', "$data/proxy.env");
        $this->assertStringContainsString("EnvironmentFile=$data/proxy.env\n",
            (string) file_get_contents($this->dir.'/units/xephyguard-proxy.service'));
        Process::assertRan(fn ($p) => $p->command === ['systemctl', 'daemon-reload']);
        // the screen gateway gets only its own key and the internal bearer (DECISIONS #37), never .env
        $this->assertSame("SCREEN_GATEWAY_SECRET=gw78\nSCREEN_GATEWAY_INTERNAL_TOKEN=cd34\n", file_get_contents("$data/screen.env"));
        $this->assertFileMode('0600', "$data/screen.env");
        $screen = (string) file_get_contents($this->dir.'/units/xephyguard-screen.service');
        $this->assertStringContainsString("ExecStart=/opt/xephyguard/screen/xephyguard-screen-gateway -addr 127.0.0.1:8082 -trusted-proxy 127.0.0.1\n", $screen);
        $this->assertStringContainsString("InaccessiblePaths=-$data/.env -$data/ca/ca.key\n", $screen);
        $nginx = (string) file_get_contents("$data/nginx/nginx.conf");
        $this->assertStringContainsString('proxy_pass http://127.0.0.1:8082/screen-gw/view;', $nginx);
        $this->assertStringContainsString('proxy_pass http://127.0.0.1:8082/screen-gw/agent;', $nginx);
        Process::assertRan(fn ($p) => array_slice($p->command, 0, 3) === ['systemctl', 'enable', '--quiet'] && count($p->command) === 13);
    }

    public function test_windows_copies_winsw_installs_missing_services_as_virtual_accounts(): void
    {
        Process::fake(['*query*' => Process::result(exitCode: 1060), '*' => Process::result()]);
        touch($this->dir.'/WinSW-x64.exe');
        $data = $this->dir.'/data';
        $v = NativeTemplates::values('winsw', 'C:\\XephyGuard', $data, $this->env);
        NativeTemplates::install(new WinswServiceManager($this->dir.'/WinSW-x64.exe', "$data/services"), $this->root(), $v);

        $this->assertCount(11, glob("$data/services/xephyguard-*.exe"));
        $runner = simplexml_load_file("$data/services/xephyguard-runner.xml");
        $this->assertSame('C:/XephyGuard/runner/xephyguard-runner.exe', (string) $runner->executable);
        $this->assertSame("-addr 127.0.0.1:2000 -slots 8 -work-dir \"$data/runner\"", (string) $runner->arguments);
        $this->assertSame('C:/XephyGuard/runner/mingw/bin/gcc.exe', (string) $runner->xpath('env[@name="XG_RUNNER_GCC"]')[0]['value']);
        $this->assertSame('C:/XephyGuard/runner/mingw/bin/g++.exe', (string) $runner->xpath('env[@name="XG_RUNNER_GXX"]')[0]['value']);
        $this->assertSame('C:/XephyGuard/runner/python/python.exe', (string) $runner->xpath('env[@name="XG_RUNNER_PYTHON"]')[0]['value']);
        $this->assertSame('C:/XephyGuard/runner/jdk/bin/javac.exe', (string) $runner->xpath('env[@name="XG_RUNNER_JAVAC"]')[0]['value']);
        $this->assertSame('C:/XephyGuard/runner/jdk/bin/java.exe', (string) $runner->xpath('env[@name="XG_RUNNER_JAVA"]')[0]['value']);
        Process::assertRan(fn ($p) => $p->command === ['sc.exe', 'config', 'xephyguard-runner', 'obj=', 'NT SERVICE\\xephyguard-runner']);
        $gw = simplexml_load_file("$data/services/xephyguard-screen.xml");
        $this->assertSame('C:/XephyGuard/screen/xephyguard-screen-gateway.exe', (string) $gw->executable);
        $this->assertSame('gw78', (string) $gw->xpath('env[@name="SCREEN_GATEWAY_SECRET"]')[0]['value']);
        $this->assertFileDoesNotExist("$data/screen.env");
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
        $this->assertDirectoryDoesNotExist($this->dir.'/runner');   // Windows-only native code runner
        clearstatcache();
        $this->assertFileMode('0750', $this->dir);

        touch($this->dir.'/mysql/mysql.ibd');
        $this->assertStringStartsWith('datadir already initialized', NativeRuntime::mysql($m, $v, $env, fn () => true));
        $this->assertThrows(fn () => NativeRuntime::mysql($m, $v, $env, fn () => false), \RuntimeException::class, 'did not answer');
        $this->assertThrows(fn () => NativeRuntime::mysql($m, $v, ['DB_ROOT_PASSWORD' => "x'; DROP USER root; --"], fn () => true),
            InvalidArgumentException::class);
        unlink($this->dir.'/mysql/mysql.ibd');
        touch($this->dir.'/mysql/stray');
        $this->assertThrows(fn () => NativeRuntime::mysql($m, $v, $env, fn () => true), \RuntimeException::class, 'not empty');
    }

    private function win(string $path): string
    {
        return str_replace('/', '\\', $path);
    }

    /** Every header the Docker nginx sets on a mTLS agent location, the native template sets too (Reverb needs Origin). */
    public function test_native_agent_locations_set_every_docker_proxy_header(): void
    {
        $docker = (string) file_get_contents(dirname(base_path()).'/misc/ccc-deploy/nginx/xephyguard.conf');
        $native = (string) file_get_contents($this->root().'/nginx/nginx.conf.in');
        $agentBlock = function (string $conf, string $loc): string {
            preg_match_all('/location '.preg_quote($loc, '/').' \{(.*?)\n\s*\}/s', $conf, $m);
            $hits = array_values(array_filter($m[1], fn ($b) => str_contains($b, '$ssl_client_verify != SUCCESS')));
            $this->assertCount(1, $hits, "one mTLS $loc block");

            return $hits[0];
        };
        foreach (['^~ /app/', '= /screen-gw/agent'] as $loc) {
            preg_match_all('/proxy_set_header \S+ [^;]+;/', $agentBlock($docker, $loc), $want);
            $this->assertNotEmpty($want[0]);
            foreach ($want[0] as $line) {
                $this->assertStringContainsString($line, $agentBlock($native, $loc), "native $loc misses: $line");
            }
        }
    }

    public function test_windows_service_sid_matches_the_known_trustedinstaller_sid(): void
    {
        $this->assertSame('S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464', WinswServiceManager::sid('TrustedInstaller'));
    }

    public function test_windows_acls_give_each_service_only_its_files_and_keep_ca_key_from_nginx(): void
    {
        Process::fake();
        $d = $this->dir;
        $sid = fn (string $id, string $r) => '*'.WinswServiceManager::sid("xephyguard-$id").":$r";
        foreach (['ca', 'mitmproxy', 'logs', 'services'] as $sub) {
            mkdir("$d/$sub");
        }
        foreach (['.env', 'mysql.cnf', 'ca/ca.crt', 'ca/ca.key', 'ca/server.crt', 'ca/server.key', 'services/xephyguard-analysis.exe'] as $f) {
            touch("$d/$f");
        }
        $m = new WinswServiceManager("$d/services/xephyguard-analysis.exe", "$d/services");
        $m->enter($d);
        $m->grant(["$d/ca", "$d/mitmproxy", "$d/logs"]);
        $m->register(['xephyguard-analysis.xml' => '<service/>']);

        $laravel = array_map(fn ($id) => $sid($id, '(OI)(CI)(M)'), ['php', 'reverb', 'queue', 'scheduler']);
        $ran = fn (array $cmd) => Process::assertRan(fn ($p) => $p->command === $cmd);
        $ran(['icacls', $this->win("$d/ca"), '/grant:r', ...$laravel, '/Q']);
        $ran(['icacls', $this->win("$d/ca/ca.crt"), '/grant:r', $sid('nginx', '(R)'), $sid('discovery', '(R)'), '/Q']);
        $ran(['icacls', $this->win("$d/ca/server.key"), '/grant:r', $sid('nginx', '(R)'), '/Q']);
        $ran(['icacls', $this->win("$d/mitmproxy"), '/grant:r', $sid('proxy', '(OI)(CI)(M)'), '/Q']);
        $ran(['icacls', $this->win("$d/.env"), '/grant:r', ...array_map(fn ($id) => $sid($id, '(R)'), ['php', 'reverb', 'queue', 'scheduler']), '/Q']);
        $ran(['icacls', $this->win("$d/mysql.cnf"), '/grant:r', $sid('mysql', '(R)'), '/Q']);
        $ran(['icacls', $this->win("$d/services/xephyguard-analysis.xml"), '/grant:r', $sid('analysis', '(RX)'), '/Q']);
        Process::assertRan(fn ($p) => $p->command[0] === 'icacls' && $p->command[1] === $this->win("$d/logs") && count($p->command) === 15);
        Process::assertRan(fn ($p) => $p->command[1] === $this->win($d) && count($p->command) === 15 && $p->command[3] === $sid('php', '(RX)'));
        Process::assertNotRan(fn ($p) => $p->command[1] === $this->win("$d/ca/ca.key"));
    }

    public function test_windows_appcontainer_sid_matches_windows_derive_output(): void
    {
        // Verified against userenv.dll!DeriveAppContainerSidFromAppContainerName (xephyguard-runner -print-sids).
        $this->assertSame('S-1-15-2-2209117829-3797479929-847492270-3129917471-1799229893-2210273400-4139198265', WinswServiceManager::runnerSlotSid(0));
        $this->assertSame('S-1-15-2-4131983896-1241644563-3116829160-4192026153-2228953976-3854539801-2739771600', WinswServiceManager::runnerSlotSid(1));
        $all = array_map(WinswServiceManager::runnerSlotSid(...), range(0, WinswServiceManager::RUNNER_SLOTS - 1));
        $this->assertCount(WinswServiceManager::RUNNER_SLOTS, array_unique($all));
    }

    public function test_windows_runner_grants_per_slot_container_sids_and_toolchain_rx(): void
    {
        Process::fake();
        $d = $this->dir.'/data';
        $prog = $this->dir.'/prog';
        foreach (["$d/services", "$prog/runner/mingw", "$prog/runner/python", "$prog/runner/jdk"] as $dir) {
            mkdir($dir, 0750, true);
        }
        touch("$d/.env");
        touch("$prog/WinSW-x64.exe");

        $m = new WinswServiceManager("$prog/WinSW-x64.exe", "$d/services", $prog);
        NativeRuntime::prepare($m, $d);

        $runnerSvc = '*'.WinswServiceManager::sid('xephyguard-runner');
        $ran = fn (array $cmd) => Process::assertRan(fn ($p) => $p->command === $cmd);
        $ran(['icacls', $this->win("$d/runner"), '/grant:r', "$runnerSvc:(OI)(CI)(M)", '/Q']);

        $allSlotRx = [];
        for ($i = 0; $i < WinswServiceManager::RUNNER_SLOTS; $i++) {
            $this->assertDirectoryExists("$d/runner/slot-$i");
            $slotSid = '*'.WinswServiceManager::runnerSlotSid($i);
            $ran(['icacls', $this->win("$d/runner/slot-$i"), '/grant:r', "$slotSid:(OI)(CI)(M)", '/Q']);
            $allSlotRx[] = "$slotSid:(OI)(CI)(RX)";
        }
        foreach (['runner/mingw', 'runner/python', 'runner/jdk'] as $sub) {
            $ran(['icacls', $this->win("$prog/$sub"), '/grant:r', ...$allSlotRx, '/Q']);
        }
        // xephyguard-runner must never be granted .env or ca/.
        Process::assertNotRan(fn ($p) => $p->command[1] === $this->win("$d/.env") && in_array("$runnerSvc:(R)", $p->command, true));
        Process::assertNotRan(fn ($p) => $p->command[1] === $this->win("$d/ca") && in_array("$runnerSvc:(OI)(CI)(M)", $p->command, true));
    }

    public function test_windows_acls_refuse_links_and_unknown_folders(): void
    {
        Process::fake();
        mkdir($this->dir.'/logs');
        if (! @symlink('/', $this->dir.'/logs/sys')) {
            $this->markTestSkipped('This host may not create symlinks (Windows without admin or Developer Mode); Linux CI runs it.');
        }
        $m = new WinswServiceManager($this->dir.'/WinSW-x64.exe', $this->dir.'/services');
        $this->assertThrows(fn () => $m->grant([$this->dir.'/logs']), \RuntimeException::class, 'is a link');
        mkdir($this->dir.'/other');
        $this->assertThrows(fn () => $m->grant([$this->dir.'/other']), InvalidArgumentException::class, 'No Windows ACL rule');
        Process::assertNothingRan();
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
