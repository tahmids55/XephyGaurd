<?php

namespace Tests\Feature;

use App\Services\Setup\EnvWriter;
use Illuminate\Testing\PendingCommand;
use Tests\Concerns\AssertsFileMode;
use Tests\TestCase;

class InstallEnvTest extends TestCase
{
    use AssertsFileMode;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = str_replace('\\', '/', sys_get_temp_dir()).'/xg-install-'.bin2hex(random_bytes(4));   // as the writer normalizes paths
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/{,.}*', GLOB_BRACE) ?: [] as $f) {
            is_file($f) && unlink($f);
        }
        is_dir($this->dir) && rmdir($this->dir);
        parent::tearDown();
    }

    private function install(array $o = []): PendingCommand
    {
        return $this->artisan('xephyguard:install', $o + ['--env-only' => true, '--data-dir' => $this->dir, '--ccc-ip' => '192.168.10.1',
            '--lab-subnet' => '192.168.10.0/24', '--lab-name' => 'CSE Lab 3', '--timezone' => 'Asia/Dhaka']);
    }

    private function env(): array
    {
        return EnvWriter::entries((string) file_get_contents($this->dir.'/.env'));
    }

    public function test_fresh_install_writes_owner_only_env_with_random_secrets(): void
    {
        $this->install()->assertSuccessful();
        $e = $this->env();
        $this->assertFileMode('0600', $this->dir.'/.env');
        $this->assertSame('proxy_only', $e['XG_NETWORK_MODE']);
        $this->assertSame('http://127.0.0.1:2000', $e['XG_PISTON_URL']);
        foreach (['XG_PISTON_VERSION_C', 'XG_PISTON_VERSION_CPP', 'XG_PISTON_VERSION_PYTHON', 'XG_PISTON_VERSION_JAVA'] as $k) {
            $this->assertSame('*', $e[$k], $k);
        }
        $this->assertSame('"CSE Lab 3"', $e['XG_LAB_NAME']);
        $this->assertSame($this->dir.'/ca', $e['XG_CA_DIR']);
        $this->assertSame('https://192.168.10.1', $e['APP_URL']);
        $this->assertSame(32, strlen(base64_decode(substr($e['APP_KEY'], 7), true)));
        foreach (['DB_PASSWORD' => 32, 'DB_ROOT_PASSWORD' => 32, 'REVERB_APP_SECRET' => 48, 'XG_INTERNAL_TOKEN' => 48, 'XG_ANALYSIS_TOKEN' => 48,
            'XG_SETUP_TOKEN' => 48, 'SCREEN_GATEWAY_SECRET' => 64] as $k => $len) {
            $this->assertMatchesRegularExpression("/^[0-9a-f]{{$len}}$/", $e[$k], $k);
        }
        $this->assertNotSame($e['DB_PASSWORD'], $e['DB_ROOT_PASSWORD']);
        $this->assertStringNotContainsString('{{', (string) file_get_contents($this->dir.'/.env'));
    }

    public function test_rerun_changes_nothing(): void
    {
        $this->install()->assertSuccessful();
        $before = file_get_contents($this->dir.'/.env');
        $this->install(['--ccc-ip' => '10.0.0.9'])->expectsOutputToContain('nothing changed')->assertSuccessful();
        $this->assertSame($before, file_get_contents($this->dir.'/.env'));
    }

    public function test_existing_values_kept_missing_keys_added_empty_secrets_filled(): void
    {
        mkdir($this->dir);
        file_put_contents($this->dir.'/.env', "APP_KEY=base64:keepme\nDB_PASSWORD=mine\nXG_SETUP_TOKEN=\nSCREEN_GATEWAY_URL=\nXG_LAB_NAME=Old\n");
        $this->install()->expectsOutputToContain('added:')->assertSuccessful();
        $e = $this->env();
        $this->assertSame('base64:keepme', $e['APP_KEY']);
        $this->assertSame('mine', $e['DB_PASSWORD']);
        $this->assertSame('Old', $e['XG_LAB_NAME']);
        $this->assertSame('', $e['SCREEN_GATEWAY_URL']);          // empty non-secret left alone
        $this->assertMatchesRegularExpression('/^[0-9a-f]{48}$/', $e['XG_SETUP_TOKEN']);
        $this->assertArrayHasKey('DB_ROOT_PASSWORD', $e);
        $this->assertSame(1, substr_count((string) file_get_contents($this->dir.'/.env'), 'XG_SETUP_TOKEN='));
    }

    public function test_output_never_shows_secrets(): void
    {
        $this->install()->doesntExpectOutputToContain('base64:')->assertSuccessful();
    }

    public function test_bad_input_is_rejected_and_nothing_written(): void
    {
        foreach ([['--ccc-ip' => '192.168.10'], ['--ccc-ip' => null], ['--lab-subnet' => '192.168.10.0'],
            ['--lab-subnet' => '10.0.0.0/4'], ['--lab-name' => "Lab\nAPP_DEBUG=true"], ['--lab-name' => 'Lab "x"'],
            ['--lab-name' => 'Lab $HOME'], ['--timezone' => 'Mars/Base'], ['--data-dir' => 'relative/dir'],
            ['--data-dir' => '/var/lib/../etc']] as $bad) {
            $this->install($bad)->assertExitCode(2);
        }
        $this->assertFileDoesNotExist($this->dir.'/.env');
    }

    public function test_windows_data_dir_uses_forward_slashes(): void
    {
        $v = EnvWriter::validate(['data_dir' => 'C:\\ProgramData\\XephyGuard\\', 'ccc_ip' => '10.0.0.1',
            'lab_subnet' => '10.0.0.0/24', 'lab_name' => 'Lab', 'timezone' => 'UTC']);
        $this->assertSame('C:/ProgramData/XephyGuard', $v['data_dir']);
    }
}
