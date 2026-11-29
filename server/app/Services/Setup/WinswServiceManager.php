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
            // WinSW installs as LocalSystem; every service runs as its own virtual account instead (THREAT_MODEL #39).
            NativeTemplates::run(['sc.exe', 'config', $id, 'obj=', "NT SERVICE\\$id"]);
            $ids[] = $id;
        }

        return $ids;
    }
}
