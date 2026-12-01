<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Setup\NativeBackup;
use App\Services\Setup\Preflight;
use Illuminate\Console\Command;
use InvalidArgumentException;

/** Native CCC restore (plan step 6.1, DECISIONS #34): validates archive, restores DB dump, CA and `.env`. */
class RestoreCommand extends Command
{
    protected $signature = 'xephyguard:restore
        {archive : path to a .zip backup written by xephyguard:backup}
        {--data-dir= : target data folder (default /var/lib/xephyguard or C:\\ProgramData\\XephyGuard)}
        {--program-dir= : program folder with mysql/bin/ (default: parent of the Laravel app)}
        {--force : overwrite an existing .env / CA / database in the target folder}';

    protected $description = 'Restore a native CCC install (database dump, lab CA and .env) from a backup archive';

    public function handle(NativeBackup $backup): int
    {
        $archive = (string) $this->argument('archive');
        $dataDir = (string) ($this->option('data-dir') ?: Preflight::defaultDataDir());
        $programDir = (string) ($this->option('program-dir') ?: dirname(base_path()));

        try {
            $res = $backup->restore($archive, $dataDir, $programDir, (bool) $this->option('force'));
        } catch (\Throwable $e) {
            $this->error('Restore failed: '.$e->getMessage());

            return $e instanceof InvalidArgumentException ? self::INVALID : self::FAILURE;
        }

        $this->info('Restored '.count($res['files'])." files ({$res['db_connection']}) into $dataDir.");
        $this->line('Next: run xephyguard:install (to refresh templates, ACLs and migrations), then xephyguard:doctor.');

        return self::SUCCESS;
    }
}
