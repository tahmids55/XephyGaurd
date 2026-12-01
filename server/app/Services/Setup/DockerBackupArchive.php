<?php

declare(strict_types=1);

namespace App\Services\Setup;

use RuntimeException;

/**
 * Reads and validates a Docker `xephyguard-ccc backup` directory (`xephyguard-db-<TS>.sql.gz`,
 * `xephyguard-ca-<TS>.tgz`, optional `xephyguard-storage-<TS>.tgz` / `xephyguard-mitmproxy-<TS>.tgz`,
 * and `xephyguard-env-<TS>`) without shell calls or extracting symlinks/traversal entries.
 */
final class DockerBackupArchive
{
    private const TIMESTAMP = '/^[A-Za-z0-9._-]{1,64}$/';

    private const MAX_ENV_BYTES = 128 * 1024;

    private const MAX_ARCHIVE_FILE_BYTES = 64 * 1024 * 1024;

    /**
     * Resolves the backup set in $dir (matching $timestamp, or the latest complete timestamp).
     *
     * @return array{timestamp: string, db: string, env: string, ca: string, storage: ?string, mitmproxy: ?string}
     */
    public static function locate(string $dir, ?string $timestamp = null): array
    {
        $clean = rtrim(str_replace('\\', '/', trim($dir)), '/');
        if ($clean === '' || is_link($clean) || ! is_dir($clean)) {
            throw new RuntimeException("Docker backup directory not found or is a symlink: $dir");
        }

        if ($timestamp !== null && $timestamp !== '') {
            if (! preg_match(self::TIMESTAMP, $timestamp)) {
                throw new RuntimeException("Invalid backup timestamp: $timestamp");
            }
            $ts = $timestamp;
        } else {
            $candidates = [];
            foreach (scandir($clean) ?: [] as $name) {
                if (preg_match('/^xephyguard-db-([A-Za-z0-9._-]+)\.sql\.gz$/', $name, $m)) {
                    $t = $m[1];
                    if (is_file("$clean/xephyguard-env-$t") && is_file("$clean/xephyguard-ca-$t.tgz")) {
                        $candidates[] = $t;
                    }
                }
            }
            if ($candidates === []) {
                throw new RuntimeException("No complete Docker backup (xephyguard-db-TS.sql.gz, xephyguard-ca-TS.tgz, xephyguard-env-TS) found in $clean");
            }
            rsort($candidates, SORT_STRING);
            $ts = $candidates[0];
        }

        $files = [
            'timestamp' => $ts,
            'db' => "$clean/xephyguard-db-$ts.sql.gz",
            'env' => "$clean/xephyguard-env-$ts",
            'ca' => "$clean/xephyguard-ca-$ts.tgz",
            'storage' => is_file("$clean/xephyguard-storage-$ts.tgz") ? "$clean/xephyguard-storage-$ts.tgz" : null,
            'mitmproxy' => is_file("$clean/xephyguard-mitmproxy-$ts.tgz") ? "$clean/xephyguard-mitmproxy-$ts.tgz" : null,
        ];
        foreach (['db', 'env', 'ca', 'storage', 'mitmproxy'] as $k) {
            $p = $files[$k];
            if ($p === null) {
                continue;
            }
            if (is_link($p) || ! is_file($p)) {
                throw new RuntimeException("Docker backup file missing or is a symlink: $p");
            }
        }
        if ((int) (filesize($files['env']) ?: 0) > self::MAX_ENV_BYTES) {
            throw new RuntimeException("Docker backup .env exceeds size limit: {$files['env']}");
        }

        return $files;
    }

    /** Decompresses a `.sql.gz` dump to $outSql and verifies the `-- Dump completed` trailer. */
    public static function decompressSqlGz(string $gzPath, string $outSql): void
    {
        if (is_link($gzPath) || ! is_file($gzPath)) {
            throw new RuntimeException("Database dump not found: $gzPath");
        }
        $gz = @gzopen($gzPath, 'rb');
        if (! $gz) {
            throw new RuntimeException("Cannot open gzipped database dump: $gzPath");
        }
        $out = @fopen($outSql, 'wb');
        if (! $out) {
            gzclose($gz);
            throw new RuntimeException("Cannot create temporary SQL file: $outSql");
        }
        try {
            while (! gzeof($gz)) {
                $chunk = gzread($gz, 65536);
                if ($chunk === false) {
                    throw new RuntimeException("Corrupt gzipped database dump: $gzPath");
                }
                if ($chunk !== '' && fwrite($out, $chunk) === false) {
                    throw new RuntimeException("Failed writing temporary SQL file: $outSql");
                }
            }
        } finally {
            gzclose($gz);
            fclose($out);
        }

        $fp = @fopen($outSql, 'rb');
        $tail = '';
        if ($fp) {
            $size = (int) (filesize($outSql) ?: 0);
            if ($size > 1024) {
                fseek($fp, $size - 1024);
            }
            $tail = (string) fread($fp, 1024);
            fclose($fp);
        }
        if (! NativeBackup::hasDumpCompletedTrailer($tail)) {
            @unlink($outSql);
            throw new RuntimeException("Database dump in $gzPath is incomplete (missing \"-- Dump completed\" trailer)");
        }
    }

    /**
     * Reads and validates every entry in a `.tgz` created by `tar -czf ... -C /var/lib/xephyguard <rootDir>`.
     * Refuses symlinks, hardlinks, device nodes, traversal, checksum mismatches and entries outside `<rootDir>/`.
     *
     * @return array<string, string> relative path (e.g. `ca/ca.crt`) => raw file bytes
     */
    public static function readTgz(string $tgzPath, string $expectedRoot): array
    {
        if (is_link($tgzPath) || ! is_file($tgzPath)) {
            throw new RuntimeException("Archive missing or symlink: $tgzPath");
        }
        $gz = @gzopen($tgzPath, 'rb');
        if (! $gz) {
            throw new RuntimeException("Cannot open tar.gz archive: $tgzPath");
        }

        $files = [];
        $nextLongName = null;
        $nextPaxPath = null;

        try {
            while (true) {
                $hdr = self::readExact($gz, 512);
                if ($hdr === '' || $hdr === str_repeat("\0", 512)) {
                    break;
                }
                if (strlen($hdr) !== 512) {
                    throw new RuntimeException("Truncated tar header in $tgzPath");
                }
                self::assertHeaderChecksum($hdr, $tgzPath);

                $type = $hdr[156];
                $size = self::parseOctal(substr($hdr, 124, 12), $tgzPath);
                $rawName = self::cstr(substr($hdr, 0, 100));
                $prefix = self::cstr(substr($hdr, 345, 155));
                $name = $prefix !== '' ? "$prefix/$rawName" : $rawName;
                if ($nextLongName !== null) {
                    $name = $nextLongName;
                    $nextLongName = null;
                }
                if ($nextPaxPath !== null) {
                    $name = $nextPaxPath;
                    $nextPaxPath = null;
                }

                if ($size > self::MAX_ARCHIVE_FILE_BYTES) {
                    throw new RuntimeException("Archive entry exceeds size limit in $tgzPath: $name");
                }
                $data = $size > 0 ? self::readExact($gz, $size) : '';
                if (strlen($data) !== $size) {
                    throw new RuntimeException("Truncated tar entry in $tgzPath: $name");
                }
                $pad = (512 - ($size % 512)) % 512;
                if ($pad > 0 && strlen(self::readExact($gz, $pad)) !== $pad) {
                    throw new RuntimeException("Truncated tar padding in $tgzPath");
                }

                if ($type === 'L') {   // GNU tar long filename
                    $nextLongName = rtrim($data, "\0");

                    continue;
                }
                if ($type === 'x') {   // PAX extended header for next entry
                    $nextPaxPath = self::parsePaxPath($data) ?? $nextPaxPath;

                    continue;
                }
                if ($type === 'g') {   // PAX global header
                    continue;
                }
                if ($type === '5') {   // directory: validate name, nothing to extract yet
                    self::normalizeEntryPath($name, $expectedRoot, true);

                    continue;
                }
                if ($type !== '0' && $type !== "\0") {
                    throw new RuntimeException("Refusing non-regular tar entry (type '$type') in $tgzPath: $name");
                }

                $rel = self::normalizeEntryPath($name, $expectedRoot, false);
                $files[$rel] = $data;
            }
        } finally {
            gzclose($gz);
        }

        return $files;
    }

    private static function normalizeEntryPath(string $name, string $expectedRoot, bool $isDir): string
    {
        $norm = preg_replace('#^(\./)+#', '', $name) ?? $name;
        if ($isDir) {
            $norm = rtrim($norm, '/');
        }
        if ($norm === '' || str_contains($norm, "\0") || str_contains($norm, '\\') || str_starts_with($norm, '/')) {
            throw new RuntimeException("Disallowed archive path: $name");
        }
        $parts = explode('/', $norm);
        if (in_array('', $parts, true) || in_array('.', $parts, true) || in_array('..', $parts, true)) {
            throw new RuntimeException("Path traversal in archive entry: $name");
        }
        if ($parts[0] !== $expectedRoot) {
            throw new RuntimeException("Unexpected root folder in archive entry (expected $expectedRoot): $name");
        }
        if (! $isDir && count($parts) < 2) {
            throw new RuntimeException("Expected file inside $expectedRoot/, got: $name");
        }

        return $norm;
    }

    /** @param resource $gz */
    private static function readExact($gz, int $len): string
    {
        $buf = '';
        while (strlen($buf) < $len && ! gzeof($gz)) {
            $chunk = gzread($gz, $len - strlen($buf));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $buf .= $chunk;
        }

        return $buf;
    }

    private static function assertHeaderChecksum(string $hdr, string $tgzPath): void
    {
        $want = self::parseOctal(substr($hdr, 148, 8), $tgzPath);
        $sum = 0;
        for ($i = 0; $i < 512; $i++) {
            $sum += ($i >= 148 && $i < 156) ? 32 : ord($hdr[$i]);
        }
        if ($sum !== $want) {
            throw new RuntimeException("Corrupt tar header checksum in $tgzPath");
        }
    }

    private static function parseOctal(string $raw, string $tgzPath): int
    {
        $clean = trim(str_replace("\0", '', $raw));
        if ($clean === '') {
            return 0;
        }
        if (! preg_match('/^[0-7]+$/', $clean)) {
            throw new RuntimeException("Invalid octal field in tar header of $tgzPath");
        }

        return (int) octdec($clean);
    }

    private static function cstr(string $raw): string
    {
        $pos = strpos($raw, "\0");

        return $pos === false ? $raw : substr($raw, 0, $pos);
    }

    private static function parsePaxPath(string $data): ?string
    {
        $pos = 0;
        $len = strlen($data);
        while ($pos < $len) {
            $sp = strpos($data, ' ', $pos);
            if ($sp === false) {
                break;
            }
            $recLen = (int) substr($data, $pos, $sp - $pos);
            if ($recLen <= 0 || $pos + $recLen > $len) {
                break;
            }
            $record = substr($data, $sp + 1, $pos + $recLen - $sp - 2);
            if (str_starts_with($record, 'path=')) {
                return substr($record, 5);
            }
            $pos += $recLen;
        }

        return null;
    }
}
