<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Setup\NativeBackup;
use App\Services\Setup\Preflight;
use Illuminate\Console\Command;
use InvalidArgumentException;

/** Native CCC backup (plan step 6.1, DECISIONS #34): DB dump, CA and `.env` into one 0600 zip archive. */
class BackupCommand extends Command
{
    protected $signature = 'xephyguard:backup
        {output : destination .zip file or directory}
        {--data-dir= : data folder (default /var/lib/xephyguard or C:\\ProgramData\\XephyGuard)}
        {--program-dir= : program folder with mysql/bin/ (default: parent of the Laravel app)}';

    protected $description = 'Back up a native CCC install (database dump, lab CA and .env) to a 0600 zip archive';

    public function handle(NativeBackup $backup): int
    {
        $dataDir = (string) ($this->option('data-dir') ?: Preflight::defaultDataDir());
        $programDir = (string) ($this->option('program-dir') ?: dirname(base_path()));
        $output = (string) $this->argument('output');

        try {
            $res = $backup->backup($dataDir, $programDir, $output);
        } catch (\Throwable $e) {
            $this->error('Backup failed: '.$e->getMessage());

            return $e instanceof InvalidArgumentException ? self::INVALID : self::FAILURE;
        }

        $kb = max(1, (int) round($res['bytes'] / 1024));
        $this->info("Backup written to {$res['path']} ({$kb} KB, ".count($res['files'])." files, {$res['db_connection']}).");
        $this->warn('This archive contains the CA private keys, secrets and database dump: store it safely.');

        return self::SUCCESS;
    }
}
