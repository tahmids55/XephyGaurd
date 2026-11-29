<?php

namespace App\Console\Commands;

use App\Services\Setup\EnvWriter;
use App\Services\Setup\Preflight;
use Illuminate\Console\Command;
use InvalidArgumentException;

/** Native CCC install (DECISIONS #33). Part 1: data-folder `.env` with random secrets; safe to re-run. */
class InstallCommand extends Command
{
    protected $signature = 'xephyguard:install
        {--data-dir= : data folder (default /var/lib/xephyguard or C:\ProgramData\XephyGuard)}
        {--ccc-ip= : this PC\'s fixed IP on the lab network}
        {--lab-subnet= : lab network, e.g. 192.168.10.0/24}
        {--lab-name=Computer Lab}
        {--timezone=UTC}';

    protected $description = 'Install the CCC without Docker (proxy_only): writes the .env with random secrets, keeps existing values';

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
            $r = EnvWriter::native()->write($path, $v);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage().' (run as root / Administrator?)');

            return self::FAILURE;
        }

        if ($r['created']) {
            $this->info("Wrote $path with new random secrets (owner-only access).");
        } elseif ($r['added'] || $r['filled']) {
            $this->info("Kept existing settings in $path.");
            $r['added'] && $this->line('  added: '.implode(', ', $r['added']));
            $r['filled'] && $this->line('  filled empty secrets: '.implode(', ', $r['filled']));
        } else {
            $this->info("$path is complete; nothing changed.");
        }

        return self::SUCCESS;
    }
}
