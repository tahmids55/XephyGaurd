<?php

namespace Tests\Unit;

use App\Services\Setup\LinuxHostProbe;
use PHPUnit\Framework\TestCase;

class HostProbeParseTest extends TestCase
{
    public function test_parse_ss_output(): void
    {
        $out = "LISTEN 0 511 0.0.0.0:80 0.0.0.0:* users:((\"nginx\",pid=12,fd=6))\n"
            ."LISTEN 0 511 [::]:80 [::]:* users:((\"nginx\",pid=12,fd=7))\n"
            ."LISTEN 0 151 127.0.0.1:3306 0.0.0.0:*\n"
            ."UNCONN 0 0 0.0.0.0:47474 0.0.0.0:* users:((\"python3\",pid=9,fd=3))\n";
        $this->assertSame([80 => 'nginx', 3306 => '', 47474 => 'python3'], LinuxHostProbe::parseSs($out));
        $this->assertSame([], LinuxHostProbe::parseSs(''));
    }

    public function test_parse_docker_ps_matches_xephyguard_projects_only(): void
    {
        $out = "xephyguard-web-1|xephyguard\nxephyguard-local-mysql-1|xephyguard-local\nother-db|shop\nloose|\n";
        $this->assertSame('Docker containers: xephyguard-web-1, xephyguard-local-mysql-1', LinuxHostProbe::parseDockerPs($out));
        $this->assertNull(LinuxHostProbe::parseDockerPs("other-db|shop\n"));
        $this->assertNull(LinuxHostProbe::parseDockerPs(''));
    }
}
