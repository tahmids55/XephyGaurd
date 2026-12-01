<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Setup\NativeBackup;
use App\Services\Setup\Preflight;
use Illuminate\Console\Command;
use InvalidArgumentException;

/** Plan step 6.2: imports a Docker `xephyguard-ccc backup` directory into a native CCC data folder. */
class ImportDockerCommand extends Command
{
    protected $signature = 'xephyguard:import-docker
        {dir : directory containing xephyguard-{db,ca,storage,mitmproxy,env}-TS from xephyguard-ccc backup}
        {--timestamp= : backup timestamp TS to import (default: latest complete set in dir)}
        {--data-dir= : target data folder (default /var/lib/xephyguard or C:\\ProgramData\\XephyGuard)}
        {--program-dir= : program folder with mysql/bin/ (default: parent of the Laravel app)}
        {--force : overwrite an existing .env / CA / database in the target folder}';

    protected $description = 'Import a Docker xephyguard-ccc backup set into a native CCC install';

    public function handle(NativeBackup $backup): int
    {
        $dir = (string) $this->argument('dir');
        $ts = $this->option('timestamp');
        $dataDir = (string) ($this->option('data-dir') ?: Preflight::defaultDataDir());
        $programDir = (string) ($this->option('program-dir') ?: dirname(base_path()));

        try {
            $res = $backup->importDocker(
                $dir,
                $dataDir,
                $programDir,
                is_string($ts) && $ts !== '' ? $ts : null,
                (bool) $this->option('force'),
            );
        } catch (\Throwable $e) {
            $this->error('Docker backup import failed: '.$e->getMessage());

            return $e instanceof InvalidArgumentException ? self::INVALID : self::FAILURE;
        }

        $this->info("Imported Docker backup {$res['timestamp']} (".count($res['files'])." files) into $dataDir.");
        $this->line('Next: run xephyguard:install (sets proxy_only, permissions/ACLs, interception CA and migrations), then xephyguard:doctor.');

        return self::SUCCESS;
    }
}
