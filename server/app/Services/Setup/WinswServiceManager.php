<?php

namespace App\Services\Setup;

use Illuminate\Support\Facades\Process;

/**
 * Each service = a copy of WinSW named {id}.exe beside its {id}.xml in the data folder's services/, running as its own
 * virtual account NT SERVICE\{id}; file rights per account with icacls (THREAT_MODEL #42).
 */
final class WinswServiceManager implements ServiceManager
{
    public const RUNNER_SLOTS = 8;

    public const RUNNER_PROFILE_PREFIX = 'XephyGuard.CodeRunner.Slot';

    private const LARAVEL = ['xephyguard-php', 'xephyguard-reverb', 'xephyguard-queue', 'xephyguard-scheduler'];

    private const ALL = [...self::LARAVEL, 'xephyguard-mysql', 'xephyguard-nginx', 'xephyguard-analysis',
        'xephyguard-proxy', 'xephyguard-discovery', 'xephyguard-screen', 'xephyguard-runner'];

    /** Data sub-folder => services with Modify rights (NativeRuntime::WRITABLE top level + Windows runner). */
    private const WRITERS = ['mysql' => ['xephyguard-mysql'], 'logs' => self::ALL, 'ca' => self::LARAVEL,
        'net' => [...self::LARAVEL, 'xephyguard-proxy'], 'nginx' => ['xephyguard-nginx'], 'php' => self::LARAVEL,
        'mitmproxy' => ['xephyguard-proxy'], 'storage' => self::LARAVEL, 'runner' => ['xephyguard-runner']];

    /** Bundled runner toolchain folders under programDir granted read/execute to the slot LPAC SIDs (THREAT_MODEL #54). */
    private const RUNNER_TOOLCHAINS = ['runner/mingw', 'runner/python', 'runner/jdk'];

    public function __construct(private string $winswExe, private string $serviceDir, private ?string $programDir = null) {}

    public function kind(): string
    {
        return 'winsw';
    }

    public function register(array $files): array
    {
        if (! is_file($this->winswExe)) {
            throw new \RuntimeException("WinSW not found: {$this->winswExe}");
        }
        $ids = [];
        foreach ($files as $name => $xml) {
            $id = basename($name, '.xml');
            $exe = "{$this->serviceDir}/$id.exe";
            NativeTemplates::write("{$this->serviceDir}/$id.xml", $xml, 0600);
            if (! is_file($exe) && ! copy($this->winswExe, $exe)) {
                throw new \RuntimeException("Cannot copy WinSW to $exe");
            }
            if (Process::timeout(60)->run(['sc.exe', 'query', $id])->failed()) {   // 1060: not installed yet
                NativeTemplates::run([$exe, 'install']);
            }
            // WinSW installs as LocalSystem; every service runs as its own virtual account instead (THREAT_MODEL #42).
            NativeTemplates::run(['sc.exe', 'config', $id, 'obj=', "NT SERVICE\\$id"]);
            // Only this service may read its XML (analysis and proxy hold secrets) and run its WinSW copy.
            $this->acl(["{$this->serviceDir}/$id.xml", $exe], [$id], 'RX', false);
            $ids[] = $id;
        }

        return $ids;
    }

    /** Lets every service list the data folder (this folder only); .env for the Laravel services, mysql.cnf for MySQL. */
    public function enter(string $dataDir): void
    {
        // firstrun.ps1 has already left only SYSTEM + Administrators on the folder (plan step 5.3).
        $this->acl([$dataDir], self::ALL, 'RX', false);
        $this->acl(["$dataDir/.env"], self::LARAVEL, 'R', false);
        is_file("$dataDir/mysql.cnf") && $this->acl(["$dataDir/mysql.cnf"], ['xephyguard-mysql'], 'R', false);
    }

    /**
     * Modify rights, inherited by everything below, for the services that write a data sub-folder (the Linux units'
     * ReadWritePaths); ca/ only for the Laravel services, so ca.key stays out of reach of nginx and discovery, which get
     * read rights on the public CA files only. mysql-init.sql: read for MySQL.
     */
    public function grant(array $paths): void
    {
        foreach ($paths as $path) {
            $name = basename($path);
            if ($name === 'mysql-init.sql') {
                $this->acl([$path], ['xephyguard-mysql'], 'R', false);

                continue;
            }
            $this->acl([$path], self::WRITERS[$name] ?? throw new \InvalidArgumentException("No Windows ACL rule for $path"), 'M', true);
            if ($name === 'ca') {
                $this->acl(array_filter(["$path/ca.crt"], 'is_file'), ['xephyguard-nginx', 'xephyguard-discovery'], 'R', false);
                $this->acl(array_filter(["$path/server.crt", "$path/server.key"], 'is_file'), ['xephyguard-nginx'], 'R', false);
            }
            if ($name === 'runner') {
                $this->grantRunnerSlots($path);
                $this->grantRunnerToolchains();
            }
        }
    }

    /** NT SERVICE\{id} SID: S-1-5-80- and the SHA-1 of the upper-case name (UTF-16LE) as five little-endian words. */
    public static function sid(string $id): string
    {
        $utf16 = implode('', array_map(fn ($c) => $c."\0", str_split(strtoupper($id))));

        return 'S-1-5-80-'.implode('-', unpack('V5', sha1($utf16, true)));
    }

    /** Windows AppContainer SID (DeriveAppContainerSidFromAppContainerName): S-1-15-2- and 7 little-endian words of SHA-256(lowercase UTF-16LE). */
    public static function appContainerSid(string $name): string
    {
        $utf16 = implode('', array_map(fn ($c) => $c."\0", str_split(strtolower($name))));

        return 'S-1-15-2-'.implode('-', unpack('V7', hash('sha256', $utf16, true)));
    }

    public static function runnerSlotSid(int $slot): string
    {
        return self::appContainerSid(self::RUNNER_PROFILE_PREFIX.".$slot");
    }

    /** Grants each slot-0..N folder Modify rights to its own LPAC AppContainer SID only (DECISIONS #41, THREAT_MODEL #54). */
    private function grantRunnerSlots(string $runnerDir): void
    {
        for ($i = 0; $i < self::RUNNER_SLOTS; $i++) {
            $slot = "$runnerDir/slot-$i";
            if (! is_link($slot) && ! is_dir($slot) && ! @mkdir($slot, 0750, true) && ! is_dir($slot)) {
                throw new \RuntimeException("Cannot create $slot");
            }
            $this->aclSids([$slot], [self::runnerSlotSid($i)], 'M', true);
        }
    }

    /** Grants read/execute on bundled toolchain folders (when present) to the runner's slot LPAC SIDs. */
    private function grantRunnerToolchains(): void
    {
        if ($this->programDir === null || $this->programDir === '') {
            return;
        }
        $sids = array_map(self::runnerSlotSid(...), range(0, self::RUNNER_SLOTS - 1));
        $base = rtrim(str_replace('\\', '/', $this->programDir), '/');
        if (is_link("$base/runner")) {
            throw new \RuntimeException("$base/runner is a link; remove it and run setup again");
        }
        foreach (self::RUNNER_TOOLCHAINS as $sub) {
            $dir = "$base/$sub";
            if (is_link($dir) || is_dir($dir)) {
                $this->aclSids([$dir], $sids, 'RX', true);
            }
        }
    }

    /**
     * icacls with SIDs (the services need not exist yet). A link anywhere in a path is refused: icacls follows it, and
     * a service could plant a junction in its own folder to get rights on a system folder at the next re-run.
     */
    private function acl(array $paths, array $ids, string $right, bool $inherit): void
    {
        $this->aclSids($paths, array_map(self::sid(...), $ids), $right, $inherit);
    }

    /** @param  list<string>  $sids */
    private function aclSids(array $paths, array $sids, string $right, bool $inherit): void
    {
        foreach ($paths as $path) {
            $this->refuseLinks($path);
            $grants = array_map(fn ($sid) => '*'.$sid.':'.($inherit ? '(OI)(CI)' : '')."($right)", $sids);
            NativeTemplates::run(['icacls', str_replace('/', '\\', $path), '/grant:r', ...$grants, '/Q']);
        }
    }

    private function refuseLinks(string $path): void
    {
        if (is_link($path) || ! file_exists($path)) {
            throw new \RuntimeException("$path is a link or missing; remove it and run setup again");
        }
        if (is_dir($path)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST);
            foreach ($it as $f) {
                if ($f->isLink()) {
                    throw new \RuntimeException("{$f->getPathname()} is a link; remove it and run setup again");
                }
            }
        }
    }

    public function start(array $ids): void
    {
        foreach ($ids as $id) {
            $r = Process::timeout(60)->run(['sc.exe', 'start', $id]);
            if ($r->failed() && $r->exitCode() !== 1056) {   // 1056: already running
                throw new \RuntimeException("sc.exe start $id failed: ".trim($r->output()));
            }
        }
    }

    /** sc.exe stop returns before the service has stopped, so start is retried for up to 30 s. */
    public function restart(array $ids): void
    {
        foreach ($ids as $id) {
            Process::timeout(60)->run(['sc.exe', 'stop', $id]);   // 1062 (not started) is fine
            for ($i = 0; ; $i++) {
                $r = Process::timeout(60)->run(['sc.exe', 'start', $id]);
                if ($r->successful() || $i >= 30) {
                    break;
                }
                usleep(1_000_000);
            }
            if ($r->failed()) {
                throw new \RuntimeException("sc.exe start $id failed after stop: ".trim($r->output()));
            }
        }
    }
}
