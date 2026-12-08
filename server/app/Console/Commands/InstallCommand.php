<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Models\User;
use App\Services\Setup\EnvWriter;
use App\Services\Setup\InstallFix;
use App\Services\Setup\InstallLog;
use App\Services\Setup\InstallState;
use App\Services\Setup\MysqlProvisioner;
use App\Services\Setup\NativeRuntime;
use App\Services\Setup\NativeTemplates;
use App\Services\Setup\Preflight;
use App\Services\Setup\ServiceManager;
use App\Services\Setup\SystemdServiceManager;
use App\Services\Setup\WinswServiceManager;
use Dotenv\Dotenv;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use InvalidArgumentException;

/**
 * Native CCC install (DECISIONS #34). Part 1: data-folder `.env` with random secrets. Part 2: render ccc-deploy/native/
 * configs + register and enable the native services (10 Linux / 11 Windows), MySQL datadir init + start, database + user,
 * migrate, proxy_only settings, CA + server cert, bootstrap, mitmproxy's own interception CA + start all services. Safe to re-run: finished steps are recorded in
 * `{data_dir}/install-state.json` and skipped, so a failed run resumes where it stopped; EVERY_RUN steps run each time (upgrades). Every run appends to
 * `{data_dir}/install.log` (0600, secrets masked) with a plain-English fix for each error.
 */
class InstallCommand extends Command
{
    /**
     * Steps that run again on every run, done or not: they are idempotent, and an upgrade needs them (new or changed
     * service files and templates, MySQL up again after the installer stopped it, new migrations, every service running).
     */
    private const EVERY_RUN = ['services', 'mysql', 'migrate', 'start'];

    protected $signature = 'xephyguard:install
        {--data-dir= : data folder (default /var/lib/xephyguard or C:\ProgramData\XephyGuard)}
        {--program-dir= : read-only program folder with server/, ccc-deploy/native/ (default: parent of the Laravel app)}
        {--ccc-ip= : this PC\'s fixed IP on the lab network}
        {--lab-subnet= : lab network, e.g. 192.168.10.0/24}
        {--lab-name=Computer Lab}
        {--timezone=UTC}
        {--env-only : stop after writing the .env (e.g. before MySQL is initialized)}';

    protected $description = 'Install the CCC without Docker (proxy_only): writes the .env with random secrets, keeps existing values';

    private ?InstallLog $log = null;

    private ?array $native = null;

    public function handle(): int
    {
        try {
            $v = EnvWriter::validate([
                'data_dir' => (string) ($this->option('data-dir') ?: Preflight::defaultDataDir()),
                'ccc_ip' => (string) $this->option('ccc-ip'),
                'lab_subnet' => (string) $this->option('lab-subnet'),
                'lab_name' => (string) $this->option('lab-name'),
                'timezone' => (string) $this->option('timezone'),
            ]);
            $path = $v['data_dir'].'/.env';
            $this->log = new InstallLog($v['data_dir'].'/install.log');
            $r = EnvWriter::native()->write($path, $v);
        } catch (\Throwable $e) {
            $fix = InstallFix::for('env', $e);
            $this->error($e->getMessage());
            $this->line('Fix: '.$fix);
            $this->log?->error("[env] {$e->getMessage()}", $fix);   // best effort; the folder may be unwritable

            return $e instanceof InvalidArgumentException ? self::INVALID : self::FAILURE;
        }
        $this->log->info('[env] '.($r['created'] ? 'created' : 'kept existing').' '.$path
            .($r['added'] ? '; added '.implode(', ', $r['added']) : '').($r['filled'] ? '; filled '.implode(', ', $r['filled']) : ''));

        if ($r['created']) {
            $this->info("Wrote $path with new random secrets (owner-only access).");
        } elseif ($r['added'] || $r['filled']) {
            $this->info("Kept existing settings in $path.");
            $r['added'] && $this->line('  added: '.implode(', ', $r['added']));
            $r['filled'] && $this->line('  filled empty secrets: '.implode(', ', $r['filled']));
        } else {
            $this->info("$path is complete; nothing changed.");
        }

        return $this->option('env-only') ? self::SUCCESS : $this->steps($v['data_dir'], $path);
    }

    private function steps(string $dataDir, string $envPath): int
    {
        $e = Dotenv::parse((string) file_get_contents($envPath));
        $state = new InstallState($dataDir.'/install-state.json');
        $this->log->maskFrom($e);
        $step = 'setup';
        $steps = [
            'services' => fn () => NativeTemplates::install(...$this->native($dataDir, $e)),
            'mysql' => function () use ($dataDir, $e) {
                if (($e['DB_CONNECTION'] ?? '') !== 'mysql') {
                    return 'not MySQL; skipped';
                }
                [$m, , $v] = $this->native($dataDir, $e);

                return NativeRuntime::mysql($m, $v, $e, fn () => NativeRuntime::portOpen('127.0.0.1', (int) ($e['DB_PORT'] ?? 3306), 60));
            },
            'database' => fn () => ($e['DB_CONNECTION'] ?? '') === 'mysql' ? MysqlProvisioner::run($e) : 'not MySQL; skipped',
            'migrate' => fn () => $this->sub('migrate', ['--force' => true]),
            'proxy_only' => function () use ($e) {
                foreach (['ccc_ip' => 'XG_CCC_IP', 'lab_subnet' => 'XG_LAB_SUBNET', 'lab_name' => 'XG_LAB_NAME'] as $k => $env) {
                    Setting::get($k) === null && Setting::put($k, (string) $e[$env]);
                }

                return 'lab address and name';
            },
            'ca' => fn () => $this->sub('xephyguard:ca:init', ['--server-ip' => [(string) $e['XG_CCC_IP']]]),
            'bootstrap' => fn () => $this->sub('xephyguard:bootstrap'),
            'interception_ca' => function () use ($dataDir, $e, $state) {
                [$m] = $this->native($dataDir, $e);

                return NativeRuntime::interceptionCa($m, $dataDir, (string) $e['XG_CCC_IP'], $state->isDone('start'));
            },
            'start' => function () use ($dataDir, $e) {
                [$m, $root] = $this->native($dataDir, $e);

                return NativeRuntime::start($m, $root, $dataDir);
            },
        ];
        try {
            $this->useEnv($e);
            foreach ($steps as $step => $run) {
                if ($state->isDone($step) && ! in_array($step, self::EVERY_RUN, true)) {
                    $this->line("[$step] already done");

                    continue;
                }
                $msg = "[$step] ".$run();
                $this->line($msg);
                $this->log->info($msg);
                $state->mark($step);
            }
        } catch (\Throwable $ex) {
            $fix = InstallFix::for($step, $ex);
            $this->error("Install stopped at [$step]: ".$ex->getMessage());
            $this->line('Fix: '.$fix);
            $this->line('Finished steps are skipped on the next run. Log: '.$this->log->path());
            $this->log->error("[$step] ".$ex->getMessage(), $fix);

            return self::FAILURE;
        }
        $this->log->info('install steps complete');
        $this->nextStep($e);

        return self::SUCCESS;
    }

    /** What to do next. The setup token goes to the console only, never to install.log. */
    private function nextStep(array $e): void
    {
        $url = 'https://'.$e['XG_CCC_IP'];
        if (User::query()->where('role', 'admin')->exists()) {
            $this->info("Install steps complete. Open $url and sign in.");

            return;
        }
        $this->info('Install steps complete. Next: create the admin account.');
        $this->line('  On this PC: open https://127.0.0.1/setup');
        $token = (string) ($e['XG_SETUP_TOKEN'] ?? '');
        $token !== '' && $this->line("  From another PC: open $url/setup and enter the setup token $token");
    }

    /** Points this process at the data-folder `.env` (DB, CA, net state, lab values); nothing is printed. */
    private function useEnv(array $e): void
    {
        $conn = (string) ($e['DB_CONNECTION'] ?? 'mysql');
        $cfg = config("database.connections.$conn");
        if (! is_array($cfg)) {
            throw new InvalidArgumentException("DB_CONNECTION=$conn is not a known connection");
        }
        $map = $cfg['driver'] === 'sqlite' ? ['database' => 'DB_DATABASE']
            : ['host' => 'DB_HOST', 'port' => 'DB_PORT', 'database' => 'DB_DATABASE', 'username' => 'DB_USERNAME', 'password' => 'DB_PASSWORD'];
        $new = $cfg;
        foreach ($map as $k => $env) {
            isset($e[$env]) && $new[$k] = $e[$env];
        }
        if ($new !== $cfg || config('database.default') !== $conn) {
            config(["database.connections.$conn" => $new, 'database.default' => $conn]);
            DB::purge($conn);
        }
        foreach (['app.key' => 'APP_KEY', 'xephyguard.ca_dir' => 'XG_CA_DIR', 'xephyguard.net_state_path' => 'XG_NET_STATE',
            'xephyguard.ccc_ip' => 'XG_CCC_IP', 'xephyguard.lab_subnet' => 'XG_LAB_SUBNET', 'xephyguard.lab_name' => 'XG_LAB_NAME'] as $k => $env) {
            isset($e[$env]) && config([$k => $e[$env]]);
        }
        app()->forgetInstance('encrypter');
        Facade::clearResolvedInstance('encrypter');
        Cache::setDefaultDriver('array');   // the cache table does not exist before migrate
    }

    /** @return array{0: ServiceManager, 1: string, 2: array<string, string>} adapter, template root, placeholder values */
    private function native(string $dataDir, array $e): array
    {
        if ($this->native === null) {
            $p = (string) ($this->option('program-dir') ?: dirname(base_path()));
            $m = $this->services($p, $dataDir);
            // Installed packages have ccc-deploy/ in the program folder; the source tree keeps it in misc/.
            $templates = is_dir($p.'/ccc-deploy/native') ? $p.'/ccc-deploy/native' : $p.'/misc/ccc-deploy/native';
            $this->native = [$m, $templates, NativeTemplates::values($m->kind(), $p, $dataDir, $e)];
        }

        return $this->native;
    }

    private function services(string $programDir, string $dataDir): ServiceManager
    {
        if ($this->laravel->bound(ServiceManager::class)) {
            return $this->laravel->make(ServiceManager::class);
        }

        return PHP_OS_FAMILY === 'Windows' ? new WinswServiceManager($programDir.'/winsw/WinSW-x64.exe', $dataDir.'/services', $programDir)
            : new SystemdServiceManager;
    }

    private function sub(string $command, array $args = []): string
    {
        if ($this->call($command, $args) !== self::SUCCESS) {
            throw new \RuntimeException("$command failed");
        }

        return 'ok';
    }
}
