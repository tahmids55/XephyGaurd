<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Setup\EnvWriter;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\Concerns\AssertsFileMode;
use Tests\TestCase;

/** Plan step 6.2: import a Docker `xephyguard-ccc backup` directory into a native CCC data folder. */
class DockerBackupImportTest extends TestCase
{
    use AssertsFileMode;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = str_replace('\\', '/', sys_get_temp_dir()).'/xg-docker-import-'.bin2hex(random_bytes(4));
        mkdir($this->dir, 0750, true);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /**
     * Builds a valid ustar `.tgz` from entries: `[name => ['data' => string, 'type' => '0'|'5'|'2'|'1', 'link' => string]]`.
     *
     * @param  array<string, array{data?: string, type?: string, link?: string}>  $entries
     */
    private function writeTgz(string $path, array $entries, bool $corruptChecksum = false): void
    {
        $tar = '';
        foreach ($entries as $name => $spec) {
            $type = $spec['type'] ?? '0';
            $data = $type === '0' ? ($spec['data'] ?? '') : '';
            $link = $spec['link'] ?? '';
            $hdr = str_repeat("\0", 512);
            $write = function (int $off, string $val) use (&$hdr): void {
                for ($i = 0; $i < strlen($val); $i++) {
                    $hdr[$off + $i] = $val[$i];
                }
            };
            $write(0, substr($name, 0, 100));
            $write(100, sprintf("%07o\0", $type === '5' ? 0755 : 0644));
            $write(108, sprintf("%07o\0", 0));
            $write(116, sprintf("%07o\0", 0));
            $write(124, sprintf("%011o\0", strlen($data)));
            $write(136, sprintf("%011o\0", 1_700_000_000));
            $write(148, '        ');
            $hdr[156] = $type;
            $write(157, substr($link, 0, 100));
            $write(257, "ustar\0");
            $write(263, '00');

            $sum = 0;
            for ($i = 0; $i < 512; $i++) {
                $sum += ord($hdr[$i]);
            }
            if ($corruptChecksum) {
                $sum ^= 0x55;
            }
            $write(148, sprintf("%06o\0 ", $sum));

            $tar .= $hdr.$data;
            $rem = strlen($data) % 512;
            if ($rem !== 0) {
                $tar .= str_repeat("\0", 512 - $rem);
            }
        }
        $tar .= str_repeat("\0", 1024);
        file_put_contents($path, gzencode($tar));
    }

    private function seedDockerBackup(string $dir, string $ts, string $labName = "'CSE Lab 3'", string $sql = "-- ok\nCREATE TABLE pcs (id INT);\n-- Dump completed on 2026-12-02\n"): void
    {
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        file_put_contents("$dir/xephyguard-db-$ts.sql.gz", gzencode($sql));
        file_put_contents("$dir/xephyguard-env-$ts", implode("\n", [
            'APP_NAME=XephyGuard',
            'APP_ENV=production',
            'APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
            'APP_DEBUG=false',
            'APP_URL=https://192.168.10.1',
            'APP_TIMEZONE=Asia/Dhaka',
            'DB_CONNECTION=mysql',
            'DB_HOST=127.0.0.1',
            'DB_PORT=3306',
            'DB_DATABASE=xephyguard',
            'DB_USERNAME=xephyguard',
            'DB_PASSWORD=DockerDbUserPw12',
            'DB_ROOT_PASSWORD=DockerRootPw99',
            "XG_LAB_NAME=$labName",
            'XG_CCC_IP=192.168.10.1',
            'XG_LAB_SUBNET=192.168.10.0/24',
            'XG_LAN_IF=eth0',
            'XG_WAN_IF=eth1',
            'XG_NETWORK_MODE=gateway',
            'XG_CA_DIR=/var/lib/xephyguard/ca',
            'XG_NET_STATE=/var/lib/xephyguard/net/state.json',
            'XG_INTERNAL_TOKEN=111111111111111111111111111111111111111111111111',
            'XG_ANALYSIS_TOKEN=222222222222222222222222222222222222222222222222',
            'XG_SETUP_TOKEN=333333333333333333333333333333333333333333333333',
            'SCREEN_GATEWAY_SECRET=4444444444444444444444444444444444444444444444444444444444444444',
        ])."\n");
        $this->writeTgz("$dir/xephyguard-ca-$ts.tgz", [
            'ca/' => ['type' => '5'],
            'ca/ca.crt' => ['data' => "DOCKER-CA-CERT-$ts\n"],
            'ca/ca.key' => ['data' => "DOCKER-CA-KEY-$ts\n"],
            'ca/server.crt' => ['data' => "DOCKER-SRV-CERT\n"],
            'ca/server.key' => ['data' => "DOCKER-SRV-KEY\n"],
        ]);
        $this->writeTgz("$dir/xephyguard-mitmproxy-$ts.tgz", [
            'mitmproxy/' => ['type' => '5'],
            'mitmproxy/mitmproxy-ca.pem' => ['data' => "DOCKER-MITM-KEY-CERT\n"],
        ]);
        $this->writeTgz("$dir/xephyguard-storage-$ts.tgz", [
            'storage/' => ['type' => '5'],
            'storage/app/evidence/shot.png' => ['data' => 'PNG-BYTES'],
        ]);
    }

    public function test_imports_docker_backup_migrates_env_restores_archives_and_loads_mysql(): void
    {
        $src = "{$this->dir}/docker-bak";
        $dst = "{$this->dir}/Program Data/XephyGuard";
        $prog = "{$this->dir}/prog";
        mkdir("$prog/mysql/bin", 0750, true);
        $ext = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
        touch("$prog/mysql/bin/mysql{$ext}");

        $this->seedDockerBackup($src, '20261201-0900');

        $loadedSql = null;
        Process::fake([
            '*mysql*' => function ($p) use (&$loadedSql) {
                $loadedSql = $p->input;

                return Process::result();
            },
        ]);

        $this->artisan('xephyguard:import-docker', [
            'dir' => $src, '--data-dir' => $dst, '--program-dir' => $prog,
        ])->expectsOutputToContain('Imported Docker backup 20261201-0900')
            ->doesntExpectOutputToContain('DockerRootPw99')
            ->doesntExpectOutputToContain('DockerDbUserPw12')
            ->assertSuccessful();

        $this->assertStringContainsString('CREATE TABLE pcs', (string) $loadedSql);
        Process::assertRan(fn ($p) => str_ends_with($p->command[0], "mysql{$ext}")
            && ($p->environment['MYSQL_PWD'] ?? null) === 'DockerRootPw99'
            && ! str_contains(implode(' ', $p->command), 'DockerRootPw99'));

        $env = EnvWriter::entries((string) file_get_contents("$dst/.env"));
        $this->assertSame('proxy_only', $env['XG_NETWORK_MODE']);
        $this->assertSame('true', $env['XG_NATIVE']);
        $this->assertSame("\"$dst/ca\"", $env['XG_CA_DIR']);
        $this->assertSame("\"$dst/net/state.json\"", $env['XG_NET_STATE']);
        $this->assertSame('"CSE Lab 3"', $env['XG_LAB_NAME']);
        $this->assertSame('DockerRootPw99', $env['DB_ROOT_PASSWORD']);
        $this->assertSame('base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=', $env['APP_KEY']);
        $this->assertSame('http://127.0.0.1:2000', $env['XG_PISTON_URL']);
        $this->assertSame('*', $env['XG_PISTON_VERSION_C']);
        $this->assertArrayNotHasKey('XG_LAN_IF', $env);
        $this->assertArrayNotHasKey('XG_WAN_IF', $env);

        $this->assertSame("DOCKER-CA-KEY-20261201-0900\n", file_get_contents("$dst/ca/ca.key"));
        $this->assertSame("DOCKER-MITM-KEY-CERT\n", file_get_contents("$dst/mitmproxy/mitmproxy-ca.pem"));
        $this->assertSame('PNG-BYTES', file_get_contents("$dst/storage/app/evidence/shot.png"));
        $this->assertFileMode('0600', "$dst/.env");
        $this->assertFileMode('0600', "$dst/ca/ca.key");
        $this->assertFileMode('0600', "$dst/mitmproxy/mitmproxy-ca.pem");
        $this->assertFileMode('0644', "$dst/ca/ca.crt");
    }

    public function test_selects_latest_timestamp_by_default_and_supports_explicit_timestamp_and_force(): void
    {
        $src = "{$this->dir}/docker-bak";
        $dst = "{$this->dir}/native-data";
        $this->seedDockerBackup($src, '20261130-0800');
        $this->seedDockerBackup($src, '20261202-1030');

        Process::fake(['*mysql*' => Process::result()]);
        $this->artisan('xephyguard:import-docker', ['dir' => $src, '--data-dir' => $dst])->assertSuccessful();
        $this->assertSame("DOCKER-CA-KEY-20261202-1030\n", file_get_contents("$dst/ca/ca.key"));

        // Without --force, refuses to overwrite.
        $this->artisan('xephyguard:import-docker', [
            'dir' => $src, '--timestamp' => '20261130-0800', '--data-dir' => $dst,
        ])->expectsOutputToContain('pass --force')->assertFailed();
        $this->assertSame("DOCKER-CA-KEY-20261202-1030\n", file_get_contents("$dst/ca/ca.key"));

        // With --force, imports older timestamp explicitly.
        $this->artisan('xephyguard:import-docker', [
            'dir' => $src, '--timestamp' => '20261130-0800', '--data-dir' => $dst, '--force' => true,
        ])->expectsOutputToContain('20261130-0800')->assertSuccessful();
        $this->assertSame("DOCKER-CA-KEY-20261130-0800\n", file_get_contents("$dst/ca/ca.key"));
    }

    public function test_rejects_symlinks_traversal_bad_tar_and_truncated_sql_before_touching_disk(): void
    {
        Process::fake();
        $cases = [
            'symlink' => function (string $d): void {
                $this->seedDockerBackup($d, '20261202-0100');
                $this->writeTgz("$d/xephyguard-ca-20261202-0100.tgz", [
                    'ca/ca.crt' => ['data' => 'CERT'],
                    'ca/ca.key' => ['type' => '2', 'link' => '/etc/shadow'],
                ]);
            },
            'hardlink' => function (string $d): void {
                $this->seedDockerBackup($d, '20261202-0100');
                $this->writeTgz("$d/xephyguard-ca-20261202-0100.tgz", [
                    'ca/ca.crt' => ['data' => 'CERT'],
                    'ca/ca.key' => ['type' => '1', 'link' => '/etc/passwd'],
                ]);
            },
            'traversal' => function (string $d): void {
                $this->seedDockerBackup($d, '20261202-0100');
                $this->writeTgz("$d/xephyguard-storage-20261202-0100.tgz", [
                    'storage/../../evil.php' => ['data' => '<?php'],
                ]);
            },
            'wrong_root' => function (string $d): void {
                $this->seedDockerBackup($d, '20261202-0100');
                $this->writeTgz("$d/xephyguard-mitmproxy-20261202-0100.tgz", [
                    'etc/passwd' => ['data' => 'x'],
                ]);
            },
            'bad_checksum' => function (string $d): void {
                $this->seedDockerBackup($d, '20261202-0100');
                $this->writeTgz("$d/xephyguard-ca-20261202-0100.tgz", [
                    'ca/ca.crt' => ['data' => 'CERT'],
                    'ca/ca.key' => ['data' => 'KEY'],
                ], corruptChecksum: true);
            },
            'truncated_sql' => function (string $d): void {
                $this->seedDockerBackup($d, '20261202-0100', "'Lab'", "-- truncated\nSELECT 1;\n");
            },
            'missing_ca_key' => function (string $d): void {
                $this->seedDockerBackup($d, '20261202-0100');
                $this->writeTgz("$d/xephyguard-ca-20261202-0100.tgz", [
                    'ca/ca.crt' => ['data' => 'CERT'],
                ]);
            },
        ];

        foreach ($cases as $label => $setup) {
            $src = "{$this->dir}/bad-$label";
            $dst = "{$this->dir}/dst-$label";
            $setup($src);
            $this->artisan('xephyguard:import-docker', ['dir' => $src, '--data-dir' => $dst])->assertFailed();
            $this->assertDirectoryDoesNotExist($dst, "$label must not create target dir");
        }
        Process::assertNothingRan();
    }
}
