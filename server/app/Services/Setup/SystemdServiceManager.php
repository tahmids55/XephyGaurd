<?php

namespace App\Services\Setup;

final class SystemdServiceManager implements ServiceManager
{
    public function __construct(private string $unitDir = '/etc/systemd/system') {}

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
}
