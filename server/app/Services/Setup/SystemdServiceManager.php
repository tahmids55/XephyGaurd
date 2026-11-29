<?php

namespace App\Services\Setup;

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

    public function grant(array $paths): void
    {
        // -P: symlinks planted inside are changed themselves, never followed.
        NativeTemplates::run(['chown', '-R', '-P', "{$this->user}:{$this->user}", '--', ...$paths]);
    }

    public function start(array $ids): void
    {
        NativeTemplates::run(['systemctl', 'start', ...$ids]);
    }
}
