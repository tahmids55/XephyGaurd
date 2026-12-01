<?php

namespace App\Services\Setup;

use Illuminate\Support\Facades\Process;
use InvalidArgumentException;
use RuntimeException;

/** Renders ccc-deploy/native/ templates (placeholders and rules: ccc-deploy/native/README.md) and registers the services. */
final class NativeTemplates
{
    /** Linux (systemd): 10 services (DECISIONS #34 + screen #37). Windows (WinSW): +1 native code runner (#41). */
    public const LINUX_SERVICES = 10;

    public const WINDOWS_SERVICES = 11;

    /** @return array<string, string> placeholder => value; paths with forward slashes */
    public static function values(string $kind, string $programDir, string $dataDir, array $env): array
    {
        $slash = fn (string $p) => rtrim(str_replace('\\', '/', $p), '/');
        [$p, $d, $php] = [$slash($programDir), $slash($dataDir), $slash(PHP_BINARY)];
        $win = $kind === 'winsw';
        $db = 'mysql://'.rawurlencode((string) ($env['DB_USERNAME'] ?? '')).':'.rawurlencode((string) ($env['DB_PASSWORD'] ?? ''))
            .'@'.($env['DB_HOST'] ?? '127.0.0.1').':'.($env['DB_PORT'] ?? '3306').'/'.($env['DB_DATABASE'] ?? '');

        return [
            'PROGRAM_DIR' => $p, 'APP_DIR' => $slash(base_path()), 'DATA_DIR' => $d, 'SERVICE_USER' => 'xephyguard',
            'MYSQL_DIR' => "$p/mysql", 'PHP' => $php, 'PHP_FPM' => '/usr/sbin/php-fpm8.3', 'PHP_CGI' => dirname($php).'/php-cgi.exe',
            'NGINX' => $win ? "$p/nginx/nginx.exe" : '/usr/sbin/nginx', 'NGINX_CONF_DIR' => $win ? "$p/nginx/conf" : '/etc/nginx',
            'PYTHON' => $win ? "$p/python/python.exe" : "$p/venv/bin/python",
            'PHP_UPSTREAM' => $win ? '127.0.0.1:9000' : 'unix:/run/xephyguard/php-fpm.sock', 'REVERB_PORT' => '8081',
            'ANALYSIS_DB_URL' => $db, 'INTERNAL_TOKEN' => (string) ($env['XG_INTERNAL_TOKEN'] ?? ''),
            'ANALYSIS_TOKEN' => (string) ($env['XG_ANALYSIS_TOKEN'] ?? ''),
            'CCC_IP' => (string) ($env['XG_CCC_IP'] ?? ''), 'LAB_NAME' => (string) ($env['XG_LAB_NAME'] ?? ''),
            'SCREEN_GATEWAY' => "$p/screen/xephyguard-screen-gateway".($win ? '.exe' : ''),
            'SCREEN_SECRET' => (string) ($env['SCREEN_GATEWAY_SECRET'] ?? ''),
            'RUNNER' => "$p/runner/xephyguard-runner.exe",
        ];
    }

    /**
     * Replaces every @@NAME@@; refuses unknown names, empty values and characters that could break out of the file
     * syntax. A space (e.g. C:/Program Files/...) only where the template keeps the value in one token (spaceOk).
     */
    public static function render(string $text, array $values, bool $xml = false): string
    {
        return preg_replace_callback('/@@([A-Z_]+)@@/', function (array $m) use ($text, $values, $xml) {
            $name = $m[1][0];
            $v = $values[$name] ?? throw new InvalidArgumentException("Template placeholder @@{$name}@@ has no value");
            $bad = '/[;{}"\'$#\\\\\x00-\x1f\x7f]|@@'.($xml ? '|[&<>%]' : '').'/';
            if ($v === '' || preg_match($bad, $v)) {
                throw new InvalidArgumentException("Unsafe or empty value for @@{$name}@@ (no ; { } \" ' \$ # \\)");
            }
            if (str_contains($v, ' ') && ! self::spaceOk($text, $m[0][1], $xml)) {
                throw new InvalidArgumentException("@@{$name}@@ has a space, but the template does not quote it there");
            }

            return $v;
        }, $text, flags: PREG_OFFSET_CAPTURE);
    }

    /**
     * Values hold no quote, # or newline, so they cannot leave a "..." string or a # comment. Inside "..." on the
     * placeholder's line, after a # (nginx / my.cnf comment), or in XML text that is no WinSW command line
     * (<arguments>, <stoparguments>: split at spaces) a space stays part of the value.
     */
    private static function spaceOk(string $text, int $at, bool $xml): bool
    {
        $start = strrpos(substr($text, 0, $at), "\n");
        $before = substr($text, $start === false ? 0 : $start + 1, $at - ($start === false ? 0 : $start + 1));
        if (substr_count($before, '"') % 2 === 1) {
            return true;
        }

        return $xml ? ! preg_match('/arguments>[^<]*$/', $before) : str_contains($before, '#');
    }

    /** Writes the configs into the data folder, then the service files through $m. */
    public static function install(ServiceManager $m, string $root, array $v): string
    {
        $d = $v['DATA_DIR'];
        $win = $m->kind() === 'winsw';
        $configs = ['nginx/nginx.conf.in' => "$d/nginx/nginx.conf", 'nginx/xg-php.conf.in' => "$d/nginx/xg-php.conf",
            'mysql/my.cnf.in' => "$d/mysql.cnf"] + ($win ? [] : ['php/php-fpm.conf.in' => "$d/php/php-fpm.conf"]);
        foreach ($configs as $src => $dst) {
            self::write($dst, self::render(self::read("$root/$src"), $v), 0644);
        }
        // Linux env files with only the secrets each service needs (Windows keeps them in its service XML):
        // analysis its DB URL and own scoring token (I-ANALYSIS-17), the proxy the internal token (I-PROXY-13).
        $win || self::write("$d/analysis.env", self::render("XG_DB_URL=@@ANALYSIS_DB_URL@@\nXG_ANALYSIS_TOKEN=@@ANALYSIS_TOKEN@@\n", $v), 0600);
        $win || self::write("$d/proxy.env", self::render("XG_INTERNAL_TOKEN=@@INTERNAL_TOKEN@@\n", $v), 0600);
        // The screen gateway: its viewer-token key and the internal bearer for the agent-to-PC lookup (DECISIONS #37).
        $win || self::write("$d/screen.env", self::render(
            "SCREEN_GATEWAY_SECRET=@@SCREEN_SECRET@@\nSCREEN_GATEWAY_INTERNAL_TOKEN=@@INTERNAL_TOKEN@@\n", $v), 0600);
        $units = glob("$root/{$m->kind()}/xephyguard-*.in") ?: [];
        $expected = $win ? self::WINDOWS_SERVICES : self::LINUX_SERVICES;
        if (count($units) !== $expected) {
            throw new RuntimeException("Expected $expected service templates in $root/{$m->kind()}, found ".count($units));
        }
        $files = [];
        foreach ($units as $f) {
            $files[basename($f, '.in')] = self::render(self::read($f), $v, $win);
        }
        $win || $files['xephyguard-.service.d/hardening.conf'] = self::read("$root/systemd/xephyguard-.service.d/hardening.conf");

        return 'registered and enabled '.count($m->register($files)).' services (not started)';
    }

    /** Atomic write: temp file + chmod + rename (a symlink at $path is replaced, never followed). */
    public static function write(string $path, string $text, int $mode): void
    {
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new RuntimeException("Cannot create $dir");
        }
        $tmp = $path.'.tmp-'.bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $text, LOCK_EX) === false || ! chmod($tmp, $mode) || ! rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException("Cannot write $path");
        }
    }

    /** @param  list<string>  $argv  run without a shell; throws with stderr on failure */
    public static function run(array $argv): void
    {
        $r = Process::timeout(120)->run($argv);
        if ($r->failed()) {
            throw new RuntimeException(implode(' ', $argv).' failed: '.trim($r->errorOutput() ?: $r->output()));
        }
    }

    private static function read(string $path): string
    {
        $t = @file_get_contents($path);

        return $t === false ? throw new RuntimeException("Template missing: $path") : $t;
    }
}
