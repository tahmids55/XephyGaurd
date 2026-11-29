<?php

namespace App\Services\Setup;

use Illuminate\Support\Facades\Process;

/** Docker CLI is the same on Linux and Windows. No docker / daemon down = no Docker install to clash with. */
trait DetectsDockerInstall
{
    public function dockerInstall(): ?string
    {
        $r = Process::timeout(10)->run(['docker', 'ps', '-a', '--format', '{{.Names}}|{{.Label "com.docker.compose.project"}}']);

        return $r->successful() ? self::parseDockerPs($r->output()) : null;
    }

    /** Containers of any compose project named xephyguard* (install.sh uses "xephyguard", local dev "xephyguard-local"). */
    public static function parseDockerPs(string $out): ?string
    {
        $names = [];
        foreach (preg_split('/\R/', trim($out)) as $line) {
            [$name, $project] = array_pad(explode('|', trim($line), 2), 2, '');
            if (str_starts_with($project, 'xephyguard')) {
                $names[] = $name;
            }
        }

        return $names ? 'Docker containers: '.implode(', ', $names) : null;
    }
}
