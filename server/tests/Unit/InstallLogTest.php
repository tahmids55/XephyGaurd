<?php

namespace Tests\Unit;

use App\Services\Setup\InstallFix;
use App\Services\Setup\InstallLog;
use InvalidArgumentException;
use PDOException;
use PHPUnit\Framework\TestCase;
use Tests\Concerns\AssertsFileMode;

class InstallLogTest extends TestCase
{
    use AssertsFileMode;

    public function test_log_is_0600_one_line_per_event_and_masks_secrets(): void
    {
        $p = sys_get_temp_dir().'/xg-log-'.bin2hex(random_bytes(4)).'.log';
        $log = new InstallLog($p);
        $log->maskFrom(['DB_PASSWORD' => 's3cretPW', 'APP_KEY' => 'base64:abcd', 'DB_HOST' => '127.0.0.1', 'XG_TOKEN' => 'x']);
        $log->info('[database] ok on 127.0.0.1');
        $log->error("bad s3cretPW\nand base64:abcd", 'do this');
        $lines = file($p, FILE_IGNORE_NEW_LINES);
        $this->assertFileMode('0600', $p);
        $this->assertCount(3, $lines);
        $this->assertStringContainsString('INFO [database] ok on 127.0.0.1', $lines[0]);
        $this->assertStringEndsWith('ERROR bad *** and ***', $lines[1]);
        $this->assertStringEndsWith('FIX do this', $lines[2]);
        unlink($p);
    }

    public function test_unwritable_log_does_not_throw(): void
    {
        (new InstallLog('/nonexistent-xg-dir/install.log'))->error('x', 'y');
        $this->addToAssertionCount(1);
    }

    public function test_fix_messages_by_error(): void
    {
        $pdo = fn (string $m) => new PDOException($m);
        $this->assertStringContainsString('not running', InstallFix::for('database', $pdo('SQLSTATE[HY000] [2002] Connection refused')));
        $this->assertStringContainsString('DB_ROOT_PASSWORD', InstallFix::for('database', $pdo("SQLSTATE[HY000] [1045] Access denied for user 'root'")));
        $this->assertStringContainsString('lacks rights', InstallFix::for('database', $pdo('SQLSTATE[42000] [1044] Access denied')));
        $this->assertStringContainsString('sudo', InstallFix::for('env', new \RuntimeException('Cannot create /var/lib/xephyguard')));
        $this->assertStringContainsString('.env', InstallFix::for('env', new InvalidArgumentException('ccc_ip must be IPv4')));
        $this->assertStringContainsString('XG_CA_DIR', InstallFix::for('ca', new \RuntimeException('xephyguard:ca:init failed')));
        $this->assertStringContainsString('run the installer again', InstallFix::for('other', new \RuntimeException('?')));
    }
}
