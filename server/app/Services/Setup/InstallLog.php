<?php

namespace App\Services\Setup;

/**
 * `{data_dir}/install.log` (0600): one timestamped line per install event, with a plain-English fix for each error.
 * Best effort: a log that cannot be written never hides the real error. Secret values from `.env` are masked.
 */
final class InstallLog
{
    /** @var list<string> */
    private array $secrets = [];

    public function __construct(private string $path) {}

    /** @param  array<string, string>  $env  parsed `.env`; values of *PASSWORD / *KEY / *SECRET / *TOKEN keys are masked */
    public function maskFrom(array $env): void
    {
        foreach ($env as $k => $v) {
            if (preg_match('/(PASSWORD|KEY|SECRET|TOKEN)$/', $k) && strlen((string) $v) >= 4) {
                $this->secrets[] = (string) $v;
            }
        }
    }

    public function info(string $msg): void
    {
        $this->write('INFO', $msg);
    }

    public function error(string $msg, string $fix): void
    {
        $this->write('ERROR', $msg);
        $this->write('FIX', $fix);
    }

    public function path(): string
    {
        return $this->path;
    }

    private function write(string $level, string $msg): void
    {
        $msg = str_replace($this->secrets, '***', $msg);
        $msg = preg_replace('/[\x00-\x1f\x7f]+/', ' ', $msg);   // one event per line
        $new = ! is_file($this->path);
        if (@file_put_contents($this->path, gmdate('c')." $level $msg\n", FILE_APPEND | LOCK_EX) !== false && $new) {
            @chmod($this->path, 0600);
        }
    }
}
