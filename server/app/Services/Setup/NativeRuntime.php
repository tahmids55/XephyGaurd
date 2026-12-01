<?php

namespace App\Services\Setup;

use App\Services\CertificateAuthority;
use InvalidArgumentException;
use RuntimeException;

/** Native CCC first start (DECISIONS #34): data folders, MySQL initialization, mitmproxy interception CA, starting services. */
final class NativeRuntime
{
    /** Folders the services write (README: ccc-deploy/native/), handed to the service account. */
    public const WRITABLE = ['mysql', 'logs', 'ca', 'net', 'nginx', 'nginx/tmp', 'php', 'mitmproxy', 'storage',
        'storage/app', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs'];

    public static function prepare(ServiceManager $m, string $dataDir): void
    {
        $dirs = self::WRITABLE;
        if ($m->kind() === 'winsw') {
            $dirs[] = 'runner';
            for ($i = 0; $i < WinswServiceManager::RUNNER_SLOTS; $i++) {
                $dirs[] = "runner/slot-$i";
            }
        }
        foreach ($dirs as $d) {
            $path = "$dataDir/$d";
            if (! is_link($path) && ! is_dir($path) && ! @mkdir($path, 0750, true) && ! is_dir($path)) {
                throw new RuntimeException("Cannot create $path");
            }
        }
        $m->enter($dataDir);
        $m->grant(array_map(fn ($d) => "$dataDir/$d", array_filter($dirs, fn ($d) => ! str_contains($d, '/'))));
    }

    /**
     * Initializes an empty MySQL datadir with root@localhost and root@127.0.0.1 already on DB_ROOT_PASSWORD (the
     * server runs with skip-name-resolve, so TCP logins match only the 127.0.0.1 account), then starts MySQL.
     */
    public static function mysql(ServiceManager $m, array $v, array $env, \Closure $ready): string
    {
        $d = $v['DATA_DIR'];
        $pw = (string) ($env['DB_ROOT_PASSWORD'] ?? '');
        if (! preg_match('/^[\x21-\x7e]{12,}$/', $pw) || strpbrk($pw, "'\\`") !== false) {
            throw new InvalidArgumentException('DB_ROOT_PASSWORD must be 12+ printable characters without quotes or backslashes');
        }
        self::prepare($m, $d);
        $note = 'datadir already initialized';
        if (! is_file("$d/mysql/mysql.ibd")) {
            if ((scandir("$d/mysql") ?: []) !== ['.', '..']) {
                throw new RuntimeException("$d/mysql is not empty but holds no MySQL data; move it away and run again");
            }
            $init = "$d/mysql-init.sql";   // read by mysqld as the service account, removed right after
            NativeTemplates::write($init, "ALTER USER 'root'@'localhost' IDENTIFIED BY '$pw';\n"
                ."CREATE USER 'root'@'127.0.0.1' IDENTIFIED BY '$pw';\n"
                ."GRANT ALL PRIVILEGES ON *.* TO 'root'@'127.0.0.1' WITH GRANT OPTION;\n", 0600);
            try {
                $m->grant([$init]);
                NativeTemplates::run([$v['MYSQL_DIR'].'/bin/mysqld'.($m->kind() === 'winsw' ? '.exe' : ''),
                    "--defaults-file=$d/mysql.cnf", '--initialize-insecure', "--init-file=$init",
                    ...($m->kind() === 'winsw' ? [] : ['--user='.$v['SERVICE_USER']])]);
            } finally {
                @unlink($init);
            }
            $note = 'datadir initialized';
        }
        $m->start(['xephyguard-mysql']);
        if (! $ready()) {
            throw new RuntimeException("MySQL did not answer on 127.0.0.1:3306 within 60 s; see $d/logs/mysql-error.log");
        }

        return "$note; xephyguard-mysql running";
    }

    /**
     * mitmproxy gets its own interception CA, never the lab root key (DECISIONS #33): the CCC IP and the server
     * certificate's names (ca:init defaults) are excluded name constraints. Replaces the lab-root bundle older native
     * installs wrote; a proxy already running ($running) is restarted so it drops the old key.
     */
    public static function interceptionCa(ServiceManager $m, string $dataDir, string $cccIp, bool $running): string
    {
        $ca = new CertificateAuthority("$dataDir/ca");
        if (! is_file($ca->certPath())) {
            throw new RuntimeException("Lab CA missing in {$ca->dir()} (ca step)");
        }
        self::prepare($m, $dataDir);
        $state = $ca->ensureInterceptionCa("$dataDir/mitmproxy", ["IP:$cccIp", 'DNS:xephyguard-ccc', 'DNS:localhost']);
        $m->grant(["$dataDir/mitmproxy"]);
        if ($state === 'created' && $running) {
            $m->restart(['xephyguard-proxy']);

            return 'interception CA created; xephyguard-proxy restarted';
        }

        return "interception CA $state";
    }

    /** Starts every service (after interceptionCa, so mitmproxy never makes a CA of its own). */
    public static function start(ServiceManager $m, string $root, string $dataDir): string
    {
        self::prepare($m, $dataDir);
        $ids = array_map(fn ($f) => basename(basename($f, '.in'), $m->kind() === 'winsw' ? '.xml' : '.service'),
            glob("$root/{$m->kind()}/xephyguard-*.in") ?: []);
        $m->start($ids);

        return 'started '.count($ids).' services';
    }

    public static function portOpen(string $host, int $port, int $seconds): bool
    {
        for ($end = time() + $seconds; ; usleep(500_000)) {
            if ($s = @fsockopen($host, $port, $errno, $err, 1)) {
                fclose($s);

                return true;
            }
            if (time() >= $end) {
                return false;
            }
        }
    }
}
