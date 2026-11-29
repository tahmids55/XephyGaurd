<?php

namespace App\Services\Setup;

/** Resume file `{data_dir}/install-state.json`: steps already done are skipped on the next run. No secrets inside. */
final class InstallState
{
    /** @var list<string> */
    private array $done = [];

    public function __construct(private string $path)
    {
        $j = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (is_array($j) && is_array($j['done'] ?? null)) {
            $this->done = array_values(array_filter($j['done'], 'is_string'));
        }
    }

    public function isDone(string $step): bool
    {
        return in_array($step, $this->done, true);
    }

    /** @return list<string> */
    public function done(): array
    {
        return $this->done;
    }

    public function mark(string $step): void
    {
        if (! $this->isDone($step)) {
            $this->done[] = $step;
        }
        $tmp = $this->path.'.tmp-'.bin2hex(random_bytes(4));
        $json = json_encode(['done' => $this->done, 'updated_at' => gmdate('c')], JSON_PRETTY_PRINT);
        if (file_put_contents($tmp, $json."\n", LOCK_EX) === false || ! chmod($tmp, 0600) || ! rename($tmp, $this->path)) {
            @unlink($tmp);
            throw new \RuntimeException("Cannot write {$this->path}");
        }
    }
}
