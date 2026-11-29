<?php

namespace App\Services\Setup;

use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * Creates the CCC database and its user on the bundled MySQL 8.4 (DECISIONS #34). Idempotent: re-running keeps data
 * and re-syncs the user's password with `.env`. Connects as root over 127.0.0.1 with DB_ROOT_PASSWORD; a freshly
 * initialized server (`mysqld --initialize-insecure`, empty root password) gets DB_ROOT_PASSWORD set first.
 */
final class MysqlProvisioner
{
    private const NAME = '/^[A-Za-z0-9_]{1,32}$/';

    /**
     * @param  \Closure(string): string  $quote  string literal quoting (PDO::quote)
     * @return list<string>
     */
    public static function statements(string $db, string $user, string $password, \Closure $quote): array
    {
        if (! preg_match(self::NAME, $db) || ! preg_match(self::NAME, $user)) {
            throw new InvalidArgumentException('DB_DATABASE and DB_USERNAME: 1-32 letters, digits or _');
        }
        if ($password === '' || preg_match('/[\x00-\x1f]/', $password)) {
            throw new InvalidArgumentException('DB_PASSWORD must be set and printable');
        }
        $pw = $quote($password);
        $out = ["CREATE DATABASE IF NOT EXISTS `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"];
        foreach (['127.0.0.1', 'localhost'] as $host) {
            $out[] = "CREATE USER IF NOT EXISTS '$user'@'$host' IDENTIFIED BY $pw";
            $out[] = "ALTER USER '$user'@'$host' IDENTIFIED BY $pw";
            $out[] = "GRANT ALL PRIVILEGES ON `$db`.* TO '$user'@'$host'";
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $env  parsed data-dir `.env`
     * @return string what was done, no secrets
     */
    public static function run(array $env): string
    {
        $dsn = sprintf('mysql:host=%s;port=%d', $env['DB_HOST'] ?? '127.0.0.1', (int) ($env['DB_PORT'] ?? 3306));
        $root = (string) ($env['DB_ROOT_PASSWORD'] ?? '');
        if ($root === '') {
            throw new InvalidArgumentException('DB_ROOT_PASSWORD is empty in .env');
        }
        $opt = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        $note = '';
        try {
            $pdo = new PDO($dsn, 'root', $root, $opt);
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1045) {   // not "access denied": MySQL down or unreachable
                throw $e;
            }
            $pdo = new PDO($dsn, 'root', '', $opt);         // fresh --initialize-insecure; still fails if root has a password
            $pdo->exec('ALTER USER CURRENT_USER() IDENTIFIED BY '.$pdo->quote($root));
            $note = 'MySQL root password set; ';
        }
        $sql = self::statements((string) ($env['DB_DATABASE'] ?? ''), (string) ($env['DB_USERNAME'] ?? ''),
            (string) ($env['DB_PASSWORD'] ?? ''), fn (string $s) => (string) $pdo->quote($s));
        foreach ($sql as $s) {
            $pdo->exec($s);
        }

        return $note.'database '.$env['DB_DATABASE'].' and user '.$env['DB_USERNAME'].' ready';
    }
}
