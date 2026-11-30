<?php

namespace App\Services\Setup;

use Illuminate\Support\Facades\Process;

final class SystemdServiceManager implements ServiceManager
{
    public function __construct(private string $unitDir = '/etc/systemd/system', private string $user = 'xephyguard') {}

    public function kind(): string
    {
        return 'systemd';
    }

    public function register(array $files): array
    {
        $ids = [];
        foreach ($files as $name => $text) {
            NativeTemplates::write($this->unitDir.'/'.$name, $text, 0644);
            str_ends_with($name, '.service') && $ids[] = basename($name, '.service');
        }
        NativeTemplates::run(['systemctl', 'daemon-reload']);
        NativeTemplates::run(['systemctl', 'enable', '--quiet', ...$ids]);

        return $ids;
    }

    public function enter(string $dataDir): void
    {
        // Owner stays root: the secrets in this folder are 0600 and the service account cannot replace them.
        if (! chmod($dataDir, 0750)) {
            throw new \RuntimeException("Cannot set permissions on $dataDir");
        }
        NativeTemplates::run(['chgrp', '--', $this->user, $dataDir]);
    }

    public function grant(array $paths): void
    {
        // -P: symlinks planted inside are changed themselves, never followed.
        NativeTemplates::run(['chown', '-R', '-P', "{$this->user}:{$this->user}", '--', ...$paths]);
    }

    public function start(array $ids): void
    {
        // A unit that hit its start limit stays failed; clear that. Result ignored: nothing to reset is not an error.
        Process::timeout(60)->run(['systemctl', 'reset-failed', ...$ids]);
        NativeTemplates::run(['systemctl', 'start', ...$ids]);
    }

    public function restart(array $ids): void
    {
        NativeTemplates::run(['systemctl', 'restart', ...$ids]);
    }
}
