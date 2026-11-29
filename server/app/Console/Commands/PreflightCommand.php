<?php

namespace App\Console\Commands;

use App\Services\Setup\HostProbe;
use App\Services\Setup\Preflight;
use Illuminate\Console\Command;

class PreflightCommand extends Command
{
    protected $signature = 'xephyguard:preflight {--data-dir= : data folder the installer will use} {--json}';

    protected $description = 'Check this PC before a native (no Docker) CCC install; changes nothing';

    public function handle(): int
    {
        $host = $this->laravel->bound(HostProbe::class) ? $this->laravel->make(HostProbe::class) : Preflight::forThisOs();
        $res = (new Preflight($host))->run($this->option('data-dir') ?: Preflight::defaultDataDir());
        $failed = Preflight::hasErrors($res);
        if ($this->option('json')) {
            $this->line(json_encode(['ok' => ! $failed, 'checks' => $res], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            foreach ($res as $c) {
                $mark = $c['ok'] ? '<info>✔</info>' : ($c['level'] === 'error' ? '<error>✘</error>' : '<comment>!</comment>');
                $this->line("$mark {$c['check']}: {$c['detail']}");
                if (! $c['ok']) {
                    $this->line("    → {$c['fix']}");
                }
            }
            $this->line($failed ? 'Fix the ✘ items, then run the check again.' : 'Ready to install.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
