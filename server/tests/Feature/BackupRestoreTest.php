<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\Concerns\AssertsFileMode;
use Tests\TestCase;
use ZipArchive;

/** Plan step 6.1: native CCC `xephyguard:backup` and `xephyguard:restore` (DB dump, CA, `.env`). */
class BackupRestoreTest extends TestCase
{
    use AssertsFileMode;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = str_replace('\\', '/', sys_get_temp_dir()).'/xg-backup-'.bin2hex(random_bytes(4));
        mkdir($this->dir, 0750, true);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function seedDataDir(string $data, string $env): void
    {
        foreach (["$data/ca", "$data/mitmproxy"] as $d) {
            mkdir($d, 0750, true);
        }
        file_put_contents("$data/.env", $env);
        file_put_contents("$data/ca/ca.crt", "LAB-CA-CERT\n");
        file_put_contents("$data/ca/ca.key", "LAB-CA-PRIVATE-KEY\n");
        file_put_contents("$data/ca/server.crt", "SERVER-CERT\n");
        file_put_contents("$data/ca/server.key", "SERVER-KEY\n");
        file_put_contents("$data/mitmproxy/mitmproxy-ca.pem", "INTERCEPTION-KEY-AND-CERT\n");
    }

    public function test_mysql_backup_and_restore_roundtrip_keeps_passwords_out_of_argv(): void
    {
        $src = "{$this->dir}/src";
        $dst = "{$this->dir}/dst";
        $prog = "{$this->dir}/prog";
        $outDir = "{$this->dir}/backups";
        mkdir("$prog/mysql/bin", 0750, true);
        $ext = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
        touch("$prog/mysql/bin/mysqldump{$ext}");
        touch("$prog/mysql/bin/mysql{$ext}");

        $rootPw = 'RootSecret998877';
        $this->seedDataDir($src, "APP_KEY=base64:secretappkey\nDB_CONNECTION=mysql\nDB_HOST=127.0.0.1\nDB_PORT=3306\nDB_DATABASE=xephyguard\nDB_USERNAME=xephyguard\nDB_PASSWORD=AppUserPw1234\nDB_ROOT_PASSWORD=$rootPw\n");

        $sqlDump = "-- MySQL dump\nCREATE TABLE pcs (id INT);\n-- Dump completed on 2026-12-02 00:00:00\n";
        $restoredSql = null;
        Process::fake([
            '*mysqldump*' => function ($p) use ($sqlDump) {
                foreach ($p->command as $arg) {
                    if (str_starts_with($arg, '--result-file=')) {
                        file_put_contents(substr($arg, strlen('--result-file=')), $sqlDump);
                    }
                }

                return Process::result();
            },
            '*mysql*' => function ($p) use (&$restoredSql) {
                $restoredSql = $p->input;

                return Process::result();
            },
        ]);

        $this->artisan('xephyguard:backup', [
            'output' => $outDir, '--data-dir' => $src, '--program-dir' => $prog,
        ])->expectsOutputToContain('Backup written to')
            ->expectsOutputToContain('store it safely')
            ->doesntExpectOutputToContain($rootPw)
            ->doesntExpectOutputToContain('AppUserPw1234')
            ->assertSuccessful();

        $zips = glob("$outDir/xephyguard-backup-*.zip") ?: [];
        $this->assertCount(1, $zips);
        $archive = $zips[0];
        $this->assertFileMode('0600', $archive);

        // No password in any argv; MYSQL_PWD passed via env only.
        Process::assertRan(fn ($p) => str_contains($p->command[0], 'mysqldump')
            && ($p->environment['MYSQL_PWD'] ?? null) === $rootPw
            && ! str_contains(implode(' ', $p->command), $rootPw)
            && in_array('--single-transaction', $p->command, true));

        // Restore into a clean directory.
        $this->artisan('xephyguard:restore', [
            'archive' => $archive, '--data-dir' => $dst, '--program-dir' => $prog,
        ])->expectsOutputToContain('Restored 7 files (mysql)')
            ->assertSuccessful();

        $this->assertSame($sqlDump, $restoredSql);
        $this->assertSame(file_get_contents("$src/.env"), file_get_contents("$dst/.env"));
        $this->assertSame("LAB-CA-PRIVATE-KEY\n", file_get_contents("$dst/ca/ca.key"));
        $this->assertSame("LAB-CA-CERT\n", file_get_contents("$dst/ca/ca.crt"));
        $this->assertSame("INTERCEPTION-KEY-AND-CERT\n", file_get_contents("$dst/mitmproxy/mitmproxy-ca.pem"));
        $this->assertFileMode('0600', "$dst/.env");
        $this->assertFileMode('0600', "$dst/ca/ca.key");
        $this->assertFileMode('0600', "$dst/ca/server.key");
        $this->assertFileMode('0600', "$dst/mitmproxy/mitmproxy-ca.pem");
        $this->assertFileMode('0644', "$dst/ca/ca.crt");

        Process::assertRan(fn ($p) => str_ends_with($p->command[0], "mysql{$ext}")
            && ($p->environment['MYSQL_PWD'] ?? null) === $rootPw
            && ! str_contains(implode(' ', $p->command), $rootPw));

        // Re-running restore without --force refuses to overwrite an existing install.
        $this->artisan('xephyguard:restore', [
            'archive' => $archive, '--data-dir' => $dst, '--program-dir' => $prog,
        ])->expectsOutputToContain('pass --force')->assertFailed();

        // With --force, uses the target host's current DB_ROOT_PASSWORD to connect to MySQL.
        file_put_contents("$dst/.env", "DB_CONNECTION=mysql\nDB_ROOT_PASSWORD=TargetHostRootPw\n");
        $this->artisan('xephyguard:restore', [
            'archive' => $archive, '--data-dir' => $dst, '--program-dir' => $prog, '--force' => true,
        ])->assertSuccessful();
        Process::assertRan(fn ($p) => str_ends_with($p->command[0], "mysql{$ext}")
            && ($p->environment['MYSQL_PWD'] ?? null) === 'TargetHostRootPw');
    }

    public function test_truncated_or_failed_mysqldump_leaves_no_archive_and_masks_password(): void
    {
        $src = "{$this->dir}/src";
        $archive = "{$this->dir}/out/backup.zip";
        $this->seedDataDir($src, "DB_CONNECTION=mysql\nDB_DATABASE=xephyguard\nDB_ROOT_PASSWORD=TopSecretRootPw\n");

        // Truncated dump (missing "-- Dump completed" trailer).
        Process::fake(['*mysqldump*' => function ($p) {
            foreach ($p->command as $arg) {
                if (str_starts_with($arg, '--result-file=')) {
                    file_put_contents(substr($arg, strlen('--result-file=')), "-- truncated\nCREATE TABLE x (id INT);\n");
                }
            }

            return Process::result();
        }]);
        $this->artisan('xephyguard:backup', ['output' => $archive, '--data-dir' => $src])
            ->expectsOutputToContain('incomplete dump')
            ->assertFailed();
        $this->assertFileDoesNotExist($archive);
        $this->assertSame([], glob("{$this->dir}/out/*"));

        // Non-zero exit masking password in error output.
        Process::fake(['*mysqldump*' => Process::result(errorOutput: 'Access denied using TopSecretRootPw', exitCode: 2)]);
        $this->artisan('xephyguard:backup', ['output' => $archive, '--data-dir' => $src])
            ->expectsOutputToContain('***')
            ->doesntExpectOutputToContain('TopSecretRootPw')
            ->assertFailed();
        $this->assertFileDoesNotExist($archive);
    }

    public function test_failed_mysql_restore_does_not_clobber_existing_env_or_ca(): void
    {
        $src = "{$this->dir}/src";
        $dst = "{$this->dir}/dst";
        $archive = "{$this->dir}/backup.zip";
        $this->seedDataDir($src, "DB_CONNECTION=mysql\nDB_DATABASE=xephyguard\nDB_ROOT_PASSWORD=BackupPw123456\n");
        $this->seedDataDir($dst, "DB_CONNECTION=mysql\nDB_DATABASE=xephyguard\nDB_ROOT_PASSWORD=LiveHostPw1234\n");
        file_put_contents("$dst/ca/ca.key", "LIVE-CA-KEY\n");

        Process::fake([
            '*mysqldump*' => function ($p) {
                foreach ($p->command as $arg) {
                    if (str_starts_with($arg, '--result-file=')) {
                        file_put_contents(substr($arg, strlen('--result-file=')), "-- ok\n-- Dump completed\n");
                    }
                }

                return Process::result();
            },
            '*mysql*' => Process::result(errorOutput: 'MySQL is down', exitCode: 1),
        ]);

        $this->artisan('xephyguard:backup', ['output' => $archive, '--data-dir' => $src])->assertSuccessful();
        $this->artisan('xephyguard:restore', ['archive' => $archive, '--data-dir' => $dst, '--force' => true])
            ->expectsOutputToContain('mysql restore failed')
            ->assertFailed();
        // Existing live .env and ca.key must remain untouched.
        $this->assertStringContainsString('LiveHostPw1234', (string) file_get_contents("$dst/.env"));
        $this->assertSame("LIVE-CA-KEY\n", file_get_contents("$dst/ca/ca.key"));
    }

    public function test_sqlite_backup_and_restore_roundtrip_and_path_confinement(): void
    {
        $data = "{$this->dir}/sqlite-data";
        $archive = "{$this->dir}/sqlite.zip";
        $dbFile = "$data/database.sqlite";
        $this->seedDataDir($data, "DB_CONNECTION=sqlite\nDB_DATABASE=$dbFile\n");
        file_put_contents($dbFile, "SQLite format 3\0test-payload");

        $this->artisan('xephyguard:backup', ['output' => $archive, '--data-dir' => $data])->assertSuccessful();

        File::deleteDirectory($data);
        $this->artisan('xephyguard:restore', ['archive' => $archive, '--data-dir' => $data])->assertSuccessful();
        $this->assertSame("SQLite format 3\0test-payload", file_get_contents($dbFile));
        $this->assertSame("LAB-CA-PRIVATE-KEY\n", file_get_contents("$data/ca/ca.key"));

        // Restoring into a DIFFERENT data dir whose backup .env points DB_DATABASE outside target dir is refused.
        $other = "{$this->dir}/other-data";
        $this->artisan('xephyguard:restore', ['archive' => $archive, '--data-dir' => $other])
            ->expectsOutputToContain('outside data directory')
            ->assertFailed();
        $this->assertDirectoryDoesNotExist($other);
    }

    public function test_restore_rejects_zip_slip_symlinks_unexpected_entries_and_incomplete_dumps(): void
    {
        $makeZip = function (string $name, array $entries, ?string $symlinkEntry = null): string {
            $path = "{$this->dir}/$name.zip";
            $zip = new ZipArchive;
            $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
            foreach ($entries as $k => $v) {
                $zip->addFromString($k, $v);
                if ($symlinkEntry === $k) {
                    $zip->setExternalAttributesName($k, ZipArchive::OPSYS_UNIX, 0120777 << 16);
                }
            }
            $zip->close();

            return $path;
        };

        $validManifest = json_encode(['format' => 1, 'db_connection' => 'mysql', 'files' => ['.env', 'ca/ca.crt', 'ca/ca.key', 'db.sql']]);
        $base = [
            'manifest.json' => $validManifest,
            '.env' => "DB_CONNECTION=mysql\nDB_DATABASE=xephyguard\nDB_ROOT_PASSWORD=Secret123456\n",
            'ca/ca.crt' => "CERT\n",
            'ca/ca.key' => "KEY\n",
            'db.sql' => "SELECT 1;\n-- Dump completed\n",
        ];

        $badArchives = [
            'zip_slip' => [$makeZip('slip', $base + ['../evil.txt' => 'x']), 'Disallowed entry'],
            'nested_subdir' => [$makeZip('nest', $base + ['ca/sub/x.crt' => 'x']), 'Disallowed entry'],
            'unknown_root_file' => [$makeZip('extra', $base + ['shell.php' => '<?php']), 'Disallowed entry'],
            'symlink_entry' => [$makeZip('sym', $base, 'ca/ca.crt'), 'Refusing symlink entry'],
            'missing_ca_key' => [$makeZip('nokey', array_diff_key($base, ['ca/ca.key' => 1])), 'missing required file: ca/ca.key'],
            'truncated_sql' => [$makeZip('trunc', ['db.sql' => "SELECT 1;\n"] + $base), 'incomplete'],
        ];

        Process::fake();
        foreach ($badArchives as $label => [$path, $wantError]) {
            $target = "{$this->dir}/target-$label";
            $this->artisan('xephyguard:restore', ['archive' => $path, '--data-dir' => $target])
                ->expectsOutputToContain($wantError)
                ->assertFailed();
            $this->assertDirectoryDoesNotExist($target, "$label should not create target dir");
        }
        Process::assertNothingRan();
    }
}
