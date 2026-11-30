<?php

namespace App\Services\Setup;

use Illuminate\Support\Facades\Process;

/** Each service = a copy of WinSW named {id}.exe beside its {id}.xml in the data folder's services/. */
final class WinswServiceManager implements ServiceManager
{
    public function __construct(private string $winswExe, private string $serviceDir) {}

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
            $ids[] = $id;
        }

        return $ids;
    }

    /** Windows: folder ACLs for the NT SERVICE accounts come from firstrun.ps1 (plan step 5.3). */
    public function enter(string $dataDir): void {}

    public function grant(array $paths): void {}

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
