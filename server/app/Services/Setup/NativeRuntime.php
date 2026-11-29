<?php

namespace App\Services\Setup;

use InvalidArgumentException;
use RuntimeException;

/** Native CCC first start (DECISIONS #34): data folders, MySQL initialization, mitmproxy CA file, starting services. */
final class NativeRuntime
{
    /** Folders the services write (README: ccc-deploy/native/), handed to the service account. */
    public const WRITABLE = ['mysql', 'logs', 'ca', 'net', 'nginx', 'nginx/tmp', 'php', 'mitmproxy', 'storage',
        'storage/app', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs'];

    public static function prepare(ServiceManager $m, string $dataDir): void
    {
        foreach (self::WRITABLE as $d) {
            if (! is_dir("$dataDir/$d") && ! @mkdir("$dataDir/$d", 0750, true) && ! is_dir("$dataDir/$d")) {
                throw new RuntimeException("Cannot create $dataDir/$d");
            }
        }
        $m->enter($dataDir);
        $m->grant(array_map(fn ($d) => "$dataDir/$d", array_filter(self::WRITABLE, fn ($d) => ! str_contains($d, '/'))));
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

    /** mitmproxy signs with the lab CA (same files as ccc-deploy/install.sh), then every service is started. */
    public static function start(ServiceManager $m, string $root, string $dataDir): string
    {
        $ca = "$dataDir/ca";
        $key = @file_get_contents("$ca/ca.key");
        $crt = @file_get_contents("$ca/ca.crt");
        if ($key === false || $crt === false) {
            throw new RuntimeException("Lab CA missing in $ca (ca step)");
        }
        self::prepare($m, $dataDir);
        NativeTemplates::write("$dataDir/mitmproxy/mitmproxy-ca.pem", $key.$crt, 0600);
        NativeTemplates::write("$dataDir/mitmproxy/mitmproxy-ca-cert.pem", $crt, 0644);
        $m->grant(["$dataDir/mitmproxy"]);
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
