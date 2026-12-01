<?php

declare(strict_types=1);

namespace App\Services\Setup;

use Dotenv\Dotenv;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;
use RuntimeException;
use ZipArchive;

/**
 * Backup and restore for a native CCC install (plan step 6.1, DECISIONS #34): database dump, lab CA
 * (+ proxy interception CA when present) and `.env` in one 0600 zip archive.
 *
 * Security invariants:
 * - No DB password ever appears in argv (passed via MYSQL_PWD env only, I-CCC-20).
 * - Every archive and secret file is written under umask 077 / 0600 via temp-file + atomic rename.
 * - Restore validates every entry (allowlist, no traversal, no symlinks, dump trailer) before writing anything.
 */
final class NativeBackup
{
    public const FORMAT_VERSION = 1;

    private const DB_NAME = '/^[A-Za-z0-9_]{1,32}$/';

    private const DB_HOST = '/^[A-Za-z0-9.\-:]{1,255}$/';

    private const SAFE_FILE = '/^[A-Za-z0-9._-]{1,128}$/';

    private const MAX_SMALL_FILE = 64 * 1024;

    private const SECRET_FILES = [
        '.env' => true,
        'ca/ca.key' => true,
        'ca/server.key' => true,
        'mitmproxy/mitmproxy-ca.pem' => true,
    ];

    /**
     * Writes a backup zip of $dataDir (.env, ca/, optional mitmproxy/, database dump) to $output
     * (either a directory, where a timestamped filename is created, or an explicit .zip path).
     *
     * @return array{path: string, files: list<string>, bytes: int, db_connection: string}
     */
    public function backup(string $dataDir, string $programDir, string $output): array
    {
        $data = $this->cleanDir($dataDir);
        $this->refuseSymlink($data);
        $envPath = "$data/.env";
        if (! is_file($envPath) || is_link($envPath)) {
            throw new RuntimeException("Missing or invalid .env in $data");
        }
        $caDir = "$data/ca";
        if (! is_dir($caDir) || is_link($caDir) || ! is_file("$caDir/ca.crt") || ! is_file("$caDir/ca.key")) {
            throw new RuntimeException("Missing lab CA (ca.crt / ca.key) in $caDir");
        }
        $env = Dotenv::parse((string) file_get_contents($envPath));
        $conn = (string) ($env['DB_CONNECTION'] ?? 'mysql');

        $dest = $this->resolveBackupPath($output);
        $destDir = dirname($dest);
        if (! is_dir($destDir) && ! @mkdir($destDir, 0700, true) && ! is_dir($destDir)) {
            throw new RuntimeException("Cannot create backup directory $destDir");
        }
        $this->refuseSymlink($destDir);
        if (is_link($dest)) {
            throw new RuntimeException("Refusing symlink output path $dest");
        }

        $tmpZip = $dest.'.tmp-'.bin2hex(random_bytes(6));
        $tmpDb = null;
        $oldUmask = umask(0077);
        try {
            $zip = new ZipArchive;
            if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException("Cannot create backup archive $tmpZip");
            }
            $files = [];
            try {
                if ($conn === 'mysql') {
                    $tmpDb = $destDir.'/.xg-dump-'.bin2hex(random_bytes(6)).'.sql';
                    $this->dumpMysql($env, $programDir, $tmpDb);
                    $this->addFile($zip, $tmpDb, 'db.sql');
                    $files[] = 'db.sql';
                } elseif ($conn === 'sqlite') {
                    $sqlitePath = (string) ($env['DB_DATABASE'] ?? '');
                    if ($sqlitePath === '' || $sqlitePath === ':memory:' || ! is_file($sqlitePath) || is_link($sqlitePath)) {
                        throw new RuntimeException("SQLite database file not found: $sqlitePath");
                    }
                    $this->addFile($zip, $sqlitePath, 'db.sqlite');
                    $files[] = 'db.sqlite';
                } else {
                    throw new InvalidArgumentException("Unsupported DB_CONNECTION '$conn' for backup");
                }

                $this->addFile($zip, $envPath, '.env');
                $files[] = '.env';

                foreach (['ca', 'mitmproxy'] as $sub) {
                    $dir = "$data/$sub";
                    if (! is_dir($dir)) {
                        continue;
                    }
                    $this->refuseSymlink($dir);
                    foreach ($this->regularFiles($dir) as $name => $full) {
                        $entry = "$sub/$name";
                        $this->addFile($zip, $full, $entry);
                        $files[] = $entry;
                    }
                }

                sort($files);
                $manifest = json_encode([
                    'format' => self::FORMAT_VERSION,
                    'created_at' => gmdate('c'),
                    'db_connection' => $conn,
                    'files' => $files,
                ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
                if (! $zip->addFromString('manifest.json', $manifest."\n")) {
                    throw new RuntimeException('Cannot write manifest.json into backup archive');
                }
            } finally {
                $zip->close();
            }

            @chmod($tmpZip, 0600);
            if (! rename($tmpZip, $dest)) {
                throw new RuntimeException("Cannot move backup archive into place: $dest");
            }
            $bytes = (int) (filesize($dest) ?: 0);

            return ['path' => $dest, 'files' => $files, 'bytes' => $bytes, 'db_connection' => $conn];
        } catch (\Throwable $e) {
            if (is_file($tmpZip)) {
                @unlink($tmpZip);
            }
            throw $e;
        } finally {
            if ($tmpDb !== null && is_file($tmpDb)) {
                @unlink($tmpDb);
            }
            umask($oldUmask);
        }
    }

    /**
     * Validates $archive completely, then restores .env, ca/, optional mitmproxy/ and the database into $dataDir.
     *
     * @return array{files: list<string>, db_connection: string}
     */
    public function restore(string $archive, string $dataDir, string $programDir, bool $force = false): array
    {
        if (! is_file($archive) || is_link($archive)) {
            throw new RuntimeException("Backup archive not found or is a symlink: $archive");
        }
        $data = $this->cleanDir($dataDir);
        if (is_link($data)) {
            throw new RuntimeException("Refusing symlink data directory: $data");
        }
        if (! $force && (is_file("$data/.env") || is_file("$data/ca/ca.key"))) {
            throw new RuntimeException("$data already contains an install (.env or ca.key); pass --force to overwrite");
        }

        $zip = new ZipArchive;
        if ($zip->open($archive) !== true) {
            throw new RuntimeException("Cannot open backup archive: $archive");
        }
        try {
            $plan = $this->validateArchive($zip);

            // Check target paths for planted symlinks before writing anything.
            foreach ([$data, "$data/.env", "$data/ca", "$data/mitmproxy"] as $p) {
                if (is_link($p)) {
                    throw new RuntimeException("Refusing symlink at target path: $p");
                }
            }
            foreach ($plan['entries'] as $entry) {
                if ($entry === 'manifest.json' || $entry === 'db.sql' || $entry === 'db.sqlite') {
                    continue;
                }
                if (is_link("$data/$entry")) {
                    throw new RuntimeException("Refusing symlink at target path: $data/$entry");
                }
            }

            $existingEnv = is_file("$data/.env") ? Dotenv::parse((string) file_get_contents("$data/.env")) : [];
            $backupEnv = Dotenv::parse($plan['env_text']);
            $conn = $plan['db_connection'];
            $restored = [];

            // Validate SQLite path stays inside $data before creating or touching anything on disk.
            $sqliteTarget = null;
            if ($conn === 'sqlite') {
                $rawTarget = str_replace('\\', '/', (string) ($backupEnv['DB_DATABASE'] ?? ''));
                if ($rawTarget === '' || $rawTarget === ':memory:' || str_contains($rawTarget, '..') || ! str_starts_with($rawTarget, "$data/")) {
                    throw new RuntimeException("Refusing SQLite DB_DATABASE outside data directory ($data): $rawTarget");
                }
                if (is_link($rawTarget)) {
                    throw new RuntimeException("Refusing symlink at SQLite target: $rawTarget");
                }
                $sqliteTarget = $rawTarget;
            }

            // Load MySQL dump before replacing .env / CA so a DB error never leaves half-restored secrets.
            if ($conn === 'mysql') {
                $sql = $zip->getFromName('db.sql');
                if ($sql === false) {
                    throw new RuntimeException('Cannot read db.sql from archive');
                }
                $this->restoreMysql($backupEnv, $existingEnv, $programDir, $sql);
                $restored[] = 'db.sql';
            }

            if (! is_dir($data) && ! @mkdir($data, 0750, true) && ! is_dir($data)) {
                throw new RuntimeException("Cannot create $data");
            }

            foreach ($plan['entries'] as $entry) {
                if ($entry === 'manifest.json' || $entry === 'db.sql' || $entry === 'db.sqlite') {
                    continue;
                }
                $bytes = $zip->getFromName($entry);
                if ($bytes === false) {
                    throw new RuntimeException("Cannot read $entry from archive");
                }
                $mode = isset(self::SECRET_FILES[$entry]) ? 0600 : 0644;
                NativeTemplates::write("$data/$entry", $bytes, $mode);
                $restored[] = $entry;
            }

            if ($conn === 'sqlite' && $sqliteTarget !== null) {
                $sqliteBytes = $zip->getFromName('db.sqlite');
                if ($sqliteBytes === false) {
                    throw new RuntimeException('Cannot read db.sqlite from archive');
                }
                NativeTemplates::write($sqliteTarget, $sqliteBytes, 0600);
                $restored[] = 'db.sqlite';
            }

            sort($restored);

            return ['files' => $restored, 'db_connection' => $conn];
        } finally {
            $zip->close();
        }
    }

    /**
     * Validates every entry of $zip before any file or database is touched.
     *
     * @return array{entries: list<string>, db_connection: string, env_text: string}
     */
    private function validateArchive(ZipArchive $zip): array
    {
        if ($zip->numFiles === 0) {
            throw new RuntimeException('Backup archive is empty');
        }
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (! is_array($stat)) {
                throw new RuntimeException("Unreadable archive entry at index $i");
            }
            $name = (string) $stat['name'];
            if ($this->isZipSymlink($zip, $i)) {
                throw new RuntimeException("Refusing symlink entry in archive: $name");
            }
            if (! $this->isAllowedEntry($name)) {
                throw new RuntimeException("Disallowed entry in backup archive: $name");
            }
            $size = (int) ($stat['size'] ?? 0);
            if ($name !== 'db.sql' && $name !== 'db.sqlite' && $size > self::MAX_SMALL_FILE) {
                throw new RuntimeException("Archive entry $name exceeds size limit");
            }
            $entries[] = $name;
        }

        $set = array_flip($entries);
        foreach (['manifest.json', '.env', 'ca/ca.crt', 'ca/ca.key'] as $req) {
            if (! isset($set[$req])) {
                throw new RuntimeException("Backup archive is missing required file: $req");
            }
        }

        $manifestRaw = $zip->getFromName('manifest.json');
        $manifest = is_string($manifestRaw) ? json_decode($manifestRaw, true) : null;
        if (! is_array($manifest) || ($manifest['format'] ?? null) !== self::FORMAT_VERSION) {
            throw new RuntimeException('Unsupported or invalid backup manifest.json');
        }
        $conn = (string) ($manifest['db_connection'] ?? '');
        if ($conn === 'mysql') {
            if (! isset($set['db.sql'])) {
                throw new RuntimeException('Backup manifest declares mysql but db.sql is missing');
            }
            $sql = $zip->getFromName('db.sql');
            if (! is_string($sql) || ! self::hasDumpCompletedTrailer($sql)) {
                throw new RuntimeException('Database dump in archive is incomplete (missing "-- Dump completed" trailer)');
            }
        } elseif ($conn === 'sqlite') {
            if (! isset($set['db.sqlite'])) {
                throw new RuntimeException('Backup manifest declares sqlite but db.sqlite is missing');
            }
        } else {
            throw new RuntimeException("Unsupported db_connection '$conn' in backup manifest");
        }

        $envText = $zip->getFromName('.env');
        if (! is_string($envText) || trim($envText) === '') {
            throw new RuntimeException('Backup .env is empty or unreadable');
        }

        return ['entries' => $entries, 'db_connection' => $conn, 'env_text' => $envText];
    }

    private function isZipSymlink(ZipArchive $zip, int $index): bool
    {
        $opsys = 0;
        $attr = 0;
        if (! $zip->getExternalAttributesIndex($index, $opsys, $attr)) {
            return false;
        }
        // Unix external attributes encode st_mode in the upper 16 bits; S_IFLNK = 0120000.
        if ($opsys === ZipArchive::OPSYS_UNIX) {
            return (($attr >> 16) & 0170000) === 0120000;
        }

        return false;
    }

    private function isAllowedEntry(string $name): bool
    {
        if ($name === '' || str_contains($name, "\0") || str_contains($name, '\\') || str_starts_with($name, '/') || str_contains($name, '..')) {
            return false;
        }
        if (in_array($name, ['manifest.json', 'db.sql', 'db.sqlite', '.env'], true)) {
            return true;
        }
        if (preg_match('#^(ca|mitmproxy)/([A-Za-z0-9._-]{1,128})$#', $name, $m)) {
            return $m[2] !== '.' && $m[2] !== '..';
        }

        return false;
    }

    /** @param  array<string, string>  $env */
    private function dumpMysql(array $env, string $programDir, string $outSql): void
    {
        [$host, $port, $db, $user, $password] = $this->mysqlCredentials($env);
        $bin = $this->mysqlBinary($programDir, 'mysqldump');
        $argv = [
            $bin,
            "--host=$host",
            "--port=$port",
            "--user=$user",
            '--single-transaction',
            '--routines',
            '--triggers',
            '--hex-blob',
            "--result-file=$outSql",
            $db,
        ];
        $res = Process::timeout(600)->env(['MYSQL_PWD' => $password])->run($argv);
        if ($res->failed()) {
            $err = str_replace($password, '***', trim($res->errorOutput() ?: $res->output()));
            throw new RuntimeException('mysqldump failed: '.$err);
        }
        if (! is_file($outSql) || ! self::fileHasDumpCompletedTrailer($outSql)) {
            throw new RuntimeException('mysqldump produced an incomplete dump (missing "-- Dump completed" trailer)');
        }
    }

    /**
     * @param  array<string, string>  $backupEnv
     * @param  array<string, string>  $existingEnv
     */
    private function restoreMysql(array $backupEnv, array $existingEnv, string $programDir, string $sql): void
    {
        // Use the running host's existing root password when overwriting an active install; fall back to backup's.
        $connEnv = $backupEnv;
        if (($existingEnv['DB_ROOT_PASSWORD'] ?? '') !== '') {
            $connEnv['DB_ROOT_PASSWORD'] = $existingEnv['DB_ROOT_PASSWORD'];
        }
        [$host, $port, $db, $user, $password] = $this->mysqlCredentials($connEnv);
        $bin = $this->mysqlBinary($programDir, 'mysql');
        $argv = [
            $bin,
            "--host=$host",
            "--port=$port",
            "--user=$user",
            $db,
        ];
        $res = Process::timeout(600)->env(['MYSQL_PWD' => $password])->input($sql)->run($argv);
        if ($res->failed()) {
            $err = str_replace($password, '***', trim($res->errorOutput() ?: $res->output()));
            throw new RuntimeException('mysql restore failed: '.$err);
        }
    }

    /**
     * @param  array<string, string>  $env
     * @return array{0: string, 1: int, 2: string, 3: string, 4: string}
     */
    private function mysqlCredentials(array $env): array
    {
        $host = (string) ($env['DB_HOST'] ?? '127.0.0.1');
        $port = (int) ($env['DB_PORT'] ?? 3306);
        $db = (string) ($env['DB_DATABASE'] ?? '');
        if (! preg_match(self::DB_HOST, $host)) {
            throw new InvalidArgumentException("Invalid DB_HOST: $host");
        }
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException("Invalid DB_PORT: $port");
        }
        if (! preg_match(self::DB_NAME, $db)) {
            throw new InvalidArgumentException('Invalid DB_DATABASE name in .env');
        }
        $rootPw = (string) ($env['DB_ROOT_PASSWORD'] ?? '');
        if ($rootPw !== '') {
            return [$host, $port, $db, 'root', $rootPw];
        }
        $user = (string) ($env['DB_USERNAME'] ?? '');
        $pw = (string) ($env['DB_PASSWORD'] ?? '');
        if (! preg_match(self::DB_NAME, $user) || $pw === '') {
            throw new InvalidArgumentException('Missing DB credentials in .env (need DB_ROOT_PASSWORD or DB_USERNAME + DB_PASSWORD)');
        }

        return [$host, $port, $db, $user, $pw];
    }

    private function mysqlBinary(string $programDir, string $name): string
    {
        $base = rtrim(str_replace('\\', '/', $programDir), '/');
        $ext = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
        $bundled = "$base/mysql/bin/{$name}{$ext}";

        return is_file($bundled) ? $bundled : $name.$ext;
    }

    /** @return array<string, string> filename => full path (regular files only, symlinks refused) */
    private function regularFiles(string $dir): array
    {
        $out = [];
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $full = "$dir/$name";
            if (is_link($full)) {
                throw new RuntimeException("Refusing symlink inside $dir: $name");
            }
            if (! is_file($full) || ! preg_match(self::SAFE_FILE, $name)) {
                continue;
            }
            $out[$name] = $full;
        }
        ksort($out);

        return $out;
    }

    private function addFile(ZipArchive $zip, string $diskPath, string $entryName): void
    {
        if (! $zip->addFile($diskPath, $entryName)) {
            throw new RuntimeException("Cannot add $entryName to backup archive");
        }
    }

    private function resolveBackupPath(string $output): string
    {
        $out = rtrim(str_replace('\\', '/', trim($output)), '/');
        if ($out === '') {
            throw new InvalidArgumentException('Backup destination path is required');
        }
        if (str_ends_with(strtolower($out), '.zip') && ! is_dir($out)) {
            return $out;
        }

        return $out.'/xephyguard-backup-'.gmdate('Ymd-His').'.zip';
    }

    private function cleanDir(string $dir): string
    {
        $clean = rtrim(str_replace('\\', '/', trim($dir)), '/');
        if ($clean === '') {
            throw new InvalidArgumentException('Data directory is required');
        }

        return $clean;
    }

    private function refuseSymlink(string $path): void
    {
        if (is_link($path)) {
            throw new RuntimeException("Refusing symlink: $path");
        }
    }

    public static function hasDumpCompletedTrailer(string $sql): bool
    {
        $tail = strlen($sql) > 1024 ? substr($sql, -1024) : $sql;

        return (bool) preg_match('/^-- Dump completed/m', $tail);
    }

    private static function fileHasDumpCompletedTrailer(string $path): bool
    {
        $fp = @fopen($path, 'rb');
        if (! $fp) {
            return false;
        }
        try {
            $size = (int) (filesize($path) ?: 0);
            if ($size > 1024) {
                fseek($fp, $size - 1024);
            }
            $tail = (string) fread($fp, 1024);

            return self::hasDumpCompletedTrailer($tail);
        } finally {
            fclose($fp);
        }
    }
}
