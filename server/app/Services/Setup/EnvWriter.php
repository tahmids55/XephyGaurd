<?php

namespace App\Services\Setup;

use InvalidArgumentException;

/**
 * Writes the native CCC `.env` from resources/setup/native.env (DECISIONS #33).
 * Idempotent: an existing file keeps every value; only missing keys are appended and empty secrets filled.
 * Secrets: {{hex:N}} = N random bytes as hex, {{appkey}} = Laravel base64 key. Values never leave this class.
 */
final class EnvWriter
{
    private const VARS = ['ccc_ip', 'lab_subnet', 'lab_name', 'timezone', 'data_dir'];

    public function __construct(private string $template) {}

    public static function native(): self
    {
        return new self(resource_path('setup/native.env'));
    }

    /**
     * Rejects anything that could break out of a dotenv value. Returns the values to use (data_dir with '/').
     *
     * @param  array<string, string>  $v
     * @return array<string, string>
     */
    public static function validate(array $v): array
    {
        foreach (self::VARS as $k) {
            if (! isset($v[$k]) || $v[$k] === '') {
                throw new InvalidArgumentException("$k is required");
            }
        }
        if (! filter_var($v['ccc_ip'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            throw new InvalidArgumentException('ccc_ip must be an IPv4 address, e.g. 192.168.10.1');
        }
        [$net, $bits] = array_pad(explode('/', $v['lab_subnet'], 2), 2, '');
        if (! filter_var($net, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || ! ctype_digit($bits) || (int) $bits < 8 || (int) $bits > 32) {
            throw new InvalidArgumentException('lab_subnet must look like 192.168.10.0/24 (prefix 8-32)');
        }
        if (! preg_match('/^[\p{L}\p{N} ._()\-]{1,64}$/u', $v['lab_name'])) {
            throw new InvalidArgumentException('lab_name: 1-64 letters, digits, spaces or . _ ( ) -');
        }
        if (! in_array($v['timezone'], timezone_identifiers_list(), true)) {
            throw new InvalidArgumentException('timezone must be a name like Asia/Dhaka or UTC');
        }
        $dir = rtrim(str_replace('\\', '/', $v['data_dir']), '/');
        if (! preg_match('#^(/|[A-Za-z]:/)[A-Za-z0-9 ._/\-]*$#', $dir.'/') || str_contains($dir, '..')) {
            throw new InvalidArgumentException('data_dir must be an absolute path of letters, digits, space . _ - /');
        }

        return ['data_dir' => $dir] + $v;
    }

    /**
     * @param  array<string, string>  $vars  already validated
     * @return array{created: bool, added: list<string>, filled: list<string>}
     */
    public function write(string $path, array $vars): array
    {
        $tpl = self::entries((string) file_get_contents($this->template));
        $old = is_file($path) ? (string) file_get_contents($path) : null;
        if ($old === null) {
            $text = preg_replace_callback('/^([A-Z][A-Z0-9_]*)=(.*)$/m', fn ($m) => $m[1].'='.$this->render($m[2], $vars),
                (string) file_get_contents($this->template));
            $this->save($path, $text);

            return ['created' => true, 'added' => [], 'filled' => []];
        }
        $have = self::entries($old);
        $added = $filled = [];
        $text = rtrim($old, "\n")."\n";
        foreach ($tpl as $key => $raw) {
            if (! array_key_exists($key, $have)) {
                $text .= $key.'='.$this->render($raw, $vars)."\n";
                $added[] = $key;
            } elseif (self::isSecret($raw) && in_array(trim($have[$key]), ['', '""', "''", 'null'], true)) {
                $text = preg_replace('/^'.$key.'=.*$/m', $key.'='.$this->render($raw, $vars), $text, 1);
                $filled[] = $key;
            }
        }
        if ($added || $filled) {
            $this->save($path, $text);
        }

        return ['created' => false, 'added' => $added, 'filled' => $filled];
    }

    /** @return array<string, string> KEY => raw value, first occurrence wins */
    public static function entries(string $text): array
    {
        preg_match_all('/^([A-Z][A-Z0-9_]*)=(.*)$/m', $text, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as [, $k, $v]) {
            $out[$k] ??= $v;
        }

        return $out;
    }

    private static function isSecret(string $raw): bool
    {
        return str_contains($raw, '{{hex:') || str_contains($raw, '{{appkey}}');
    }

    /** @param array<string, string> $vars */
    private function render(string $raw, array $vars): string
    {
        $out = preg_replace_callback('/\{\{([a-z_]+)(?::(\d+))?\}\}/', function ($m) use ($vars) {
            return match ($m[1]) {
                'appkey' => 'base64:'.base64_encode(random_bytes(32)),
                'hex' => bin2hex(random_bytes(max(8, (int) ($m[2] ?? 24)))),
                default => $vars[$m[1]] ?? throw new InvalidArgumentException("template variable {$m[1]} missing"),
            };
        }, $raw);

        return preg_match('/\s/', $out) ? '"'.$out.'"' : $out;
    }

    private function save(string $path, string $text): void
    {
        $dir = dirname($path);
        if (! is_dir($dir) && ! mkdir($dir, 0750, true) && ! is_dir($dir)) {
            throw new \RuntimeException("Cannot create $dir");
        }
        $tmp = $path.'.tmp-'.bin2hex(random_bytes(4));
        $old = umask(0077);
        try {
            if (file_put_contents($tmp, $text, LOCK_EX) === false) {
                throw new \RuntimeException("Cannot write $tmp");
            }
            chmod($tmp, 0600);  // Windows: no-op; ACLs are set by firstrun.ps1 (plan step 5.3)
            if (! rename($tmp, $path)) {
                throw new \RuntimeException("Cannot replace $path");
            }
        } finally {
            umask($old);
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }
}
