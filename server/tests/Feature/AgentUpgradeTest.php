<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Command;
use App\Services\CommandBus;
use App\Services\Ingest\EventSchema;
use App\Services\ReleaseService;
use App\Services\SessionManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\BuildsLab;
use Tests\TestCase;

class AgentUpgradeTest extends TestCase
{
    use BuildsLab, RefreshDatabase;

    private string $downloadsDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->downloadsDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'xg-dl-'.Str::random(8);
        mkdir($this->downloadsDir, 0755, true);
        config(['xephyguard.downloads_dir' => $this->downloadsDir]);
    }

    protected function tearDown(): void
    {
        if ($this->downloadsDir !== '' && is_dir($this->downloadsDir)) {
            foreach (glob($this->downloadsDir.DIRECTORY_SEPARATOR.'*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->downloadsDir);
        }
        parent::tearDown();
    }

    /**
     * Stages a signed release bundle in the temporary downloads directory and returns its metadata.
     *
     * @return array{version: string, exe: string, exe_sha: string, deb: string, deb_sha: string, manifest: string, sig: string}
     */
    private function stageRelease(string $version = '0.2.0', bool $withWin = true, bool $withLinux = true): array
    {
        $files = [];
        $exe = "XephyGuard-Setup-{$version}.exe";
        $deb = "xephyguard-agent_{$version}_amd64.deb";
        $exeBytes = "MZ-fake-nsis-installer-{$version}-payload";
        $debBytes = "!<arch>\nfake-deb-package-{$version}-payload";
        $exeSha = hash('sha256', $exeBytes);
        $debSha = hash('sha256', $debBytes);

        if ($withWin) {
            file_put_contents($this->downloadsDir.DIRECTORY_SEPARATOR.$exe, $exeBytes);
            $files[$exe] = ['sha256' => $exeSha, 'size' => strlen($exeBytes), 'platform' => 'windows', 'arch' => 'x64'];
        }
        if ($withLinux) {
            file_put_contents($this->downloadsDir.DIRECTORY_SEPARATOR.$deb, $debBytes);
            $files[$deb] = ['sha256' => $debSha, 'size' => strlen($debBytes), 'platform' => 'linux', 'arch' => 'amd64'];
        }

        $manifest = json_encode([
            'version' => $version,
            'built' => '2026-12-02T00:00:00Z',
            'files' => $files,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
        $sig = base64_encode('test-ecdsa-signature-bytes-'.$version);

        file_put_contents($this->downloadsDir.DIRECTORY_SEPARATOR.'manifest.json', $manifest);
        file_put_contents($this->downloadsDir.DIRECTORY_SEPARATOR.'manifest.json.sig', $sig."\n");

        return compact('version', 'exe', 'exeSha', 'deb', 'debSha', 'manifest', 'sig');
    }

    public function test_agent_release_endpoint_enforces_mtls_filename_allowlist_and_streams_file(): void
    {
        $this->bootLab();
        [$pc, $token, $cert] = $this->enrolledPc();
        [, , $otherCert] = $this->enrolledPc('192.168.10.22', 'PC-02');
        $rel = $this->stageRelease('0.2.0');
        $h = $this->agentHeaders($token, $cert);

        // Unauthenticated or wrong mTLS cert refused.
        $this->get("/api/agent/v1/releases/{$rel['exe']}")->assertUnauthorized();
        $this->withHeaders(['Authorization' => "Bearer $token"])->get("/api/agent/v1/releases/{$rel['exe']}")->assertForbidden();
        $this->withHeaders($this->agentHeaders($token, $otherCert))->get("/api/agent/v1/releases/{$rel['exe']}")->assertForbidden();

        // Non-allowlisted filenames refused with 422 (never serves manifest, keys, arbitrary files).
        $this->withHeaders($h)->get('/api/agent/v1/releases/manifest.json')->assertStatus(422);
        $this->withHeaders($h)->get('/api/agent/v1/releases/evil.exe')->assertStatus(422);
        $this->withHeaders($h)->get('/api/agent/v1/releases/..hidden.deb')->assertStatus(422);

        // Allow-listed filename not on disk returns 404.
        $this->withHeaders($h)->get('/api/agent/v1/releases/XephyGuard-Setup-9.9.9.exe')->assertNotFound();

        // Valid staged installer streams exact bytes over mTLS.
        $res = $this->withHeaders($h)->get("/api/agent/v1/releases/{$rel['exe']}");
        $res->assertOk();
        $this->assertSame('application/octet-stream', $res->headers->get('Content-Type'));
        $this->assertSame(file_get_contents($this->downloadsDir.DIRECTORY_SEPARATOR.$rel['exe']), $res->streamedContent());
    }

    public function test_command_bus_validates_upgrade_args_and_restricts_to_admin(): void
    {
        $this->bootLab();
        [$pc] = $this->enrolledPc();
        $rel = $this->stageRelease('0.2.0');
        $bus = app(CommandBus::class);
        $valid = [
            'version' => '0.2.0',
            'file' => $rel['exe'],
            'sha256' => $rel['exeSha'],
            'manifest' => $rel['manifest'],
            'manifest_sig' => $rel['sig'],
            'extra_ignored' => 'drop-me',
        ];

        // Instructor and assistant cannot send upgrade via CommandBus.
        foreach (['instructor', 'assistant'] as $role) {
            try {
                $bus->send($pc, 'upgrade', $valid, $this->user($role));
                $this->fail("{$role} should not be allowed to dispatch upgrade");
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }

        // Admin succeeds and unknown fields are stripped.
        $cmd = $bus->send($pc, 'upgrade', $valid, $this->user('admin'));
        $this->assertSame('upgrade', $cmd->type);
        $this->assertArrayNotHasKey('extra_ignored', $cmd->args);
        $this->assertSame('0.2.0', $cmd->args['version']);

        // Invalid payloads rejected.
        $badPayloads = [
            ['version' => 'v0.2.0'] + $valid,
            ['file' => 'evil.exe'] + $valid,
            ['sha256' => 'not-a-sha'] + $valid,
            ['manifest' => str_repeat('a', 16385)] + $valid,
            ['manifest_sig' => ''] + $valid,
        ];
        foreach ($badPayloads as $bad) {
            try {
                $bus->send($pc, 'upgrade', $bad);
                $this->fail('Invalid upgrade payload was accepted');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_event_schema_preserves_upgrade_command_result_stage_and_version(): void
    {
        $cleaned = EventSchema::clean('command_result', [
            'command_id' => '42',
            'status' => 'ok',
            'detail' => [
                'stage' => 'launching',
                'version' => '0.2.0',
                'reason' => 'ok',
                'evil' => 'dropped',
            ],
        ]);
        $this->assertSame(['reason' => 'ok', 'stage' => 'launching', 'version' => '0.2.0'], $cleaned['detail']);
    }

    public function test_cli_upgrade_agents_matches_os_skips_unsafe_pcs_and_audits(): void
    {
        $lab = $this->bootLab();
        $rel = $this->stageRelease('0.2.0');

        // PC-01: online Windows 0.1.0 -> eligible (.exe)
        [$winPc] = $this->enrolledPc('192.168.10.21', 'WIN-01');
        $winPc->update(['os' => 'Windows 11', 'mode' => 'always_on', 'last_seen_at' => now()]);
        $winPc->agent->update(['version' => '0.1.0']);

        // PC-02: online Linux 0.1.0 -> eligible (.deb)
        [$linPc] = $this->enrolledPc('192.168.10.22', 'LIN-01');
        $linPc->update(['os' => 'Ubuntu 24.04 Linux', 'mode' => 'always_on', 'last_seen_at' => now()]);
        $linPc->agent->update(['version' => '0.1.0']);

        // PC-03: already on 0.2.0 -> skipped (up_to_date)
        [$upToDate] = $this->enrolledPc('192.168.10.23', 'WIN-02');
        $upToDate->update(['os' => 'Windows 11', 'mode' => 'always_on', 'last_seen_at' => now()]);
        $upToDate->agent->update(['version' => '0.2.0']);

        // PC-04: offline -> skipped (offline)
        [$offline] = $this->enrolledPc('192.168.10.24', 'WIN-03');
        $offline->update(['os' => 'Windows 11', 'mode' => 'always_on', 'last_seen_at' => now()->subMinutes(5)]);
        $offline->agent->update(['version' => '0.1.0']);

        // PC-05: in test mode -> skipped (test_mode)
        [$examPc] = $this->enrolledPc('192.168.10.25', 'WIN-04');
        $examPc->update(['os' => 'Windows 11', 'mode' => 'test', 'last_seen_at' => now()]);
        $examPc->agent->update(['version' => '0.1.0']);

        // Dry run sends nothing.
        $this->artisan('xephyguard:upgrade-agents --dry-run')->assertExitCode(0);
        $this->assertSame(0, Command::where('type', 'upgrade')->count());

        // Version mismatch fails cleanly.
        $this->artisan('xephyguard:upgrade-agents --release=9.9.9')->assertExitCode(1);
        $this->assertSame(0, Command::where('type', 'upgrade')->count());

        // Real dispatch with --batch=1 sends to WIN-01 (.exe) and LIN-01 (.deb) only.
        $this->artisan('xephyguard:upgrade-agents --release=0.2.0 --batch=1')->assertExitCode(0);

        $cmds = Command::where('type', 'upgrade')->orderBy('pc_id')->get();
        $this->assertCount(2, $cmds);
        $this->assertSame($winPc->id, $cmds[0]->pc_id);
        $this->assertSame($rel['exe'], $cmds[0]->args['file']);
        $this->assertSame($rel['exeSha'], $cmds[0]->args['sha256']);
        $this->assertSame($linPc->id, $cmds[1]->pc_id);
        $this->assertSame($rel['deb'], $cmds[1]->args['file']);
        $this->assertSame($rel['debSha'], $cmds[1]->args['sha256']);

        $audit = AuditLog::where('action', 'agent.upgrade_dispatch')->first();
        $this->assertNotNull($audit);
        $this->assertSame('0.2.0', $audit->details['version']);
        $this->assertSame(2, $audit->details['sent_count']);

        // Active Test session also blocks PCs whose heartbeat still says always_on.
        Command::query()->delete();
        app(SessionManager::class)->start($lab, $this->profile('Test: AI blocked'), 'CS101');
        $this->artisan('xephyguard:upgrade-agents --pc=WIN-01')->assertExitCode(0);
        $this->assertSame(0, Command::where('type', 'upgrade')->count());
    }

    public function test_release_service_rejects_corrupted_file_hash_on_disk(): void
    {
        $this->bootLab();
        $rel = $this->stageRelease('0.2.0');
        // Tamper with staged installer after manifest creation.
        file_put_contents($this->downloadsDir.DIRECTORY_SEPARATOR.$rel['exe'], 'corrupted-bytes');

        [$winPc] = $this->enrolledPc('192.168.10.21', 'WIN-01');
        $winPc->update(['os' => 'Windows 11', 'mode' => 'always_on', 'last_seen_at' => now()]);
        $winPc->agent->update(['version' => '0.1.0']);

        $plan = app(ReleaseService::class)->plan([$winPc]);
        $this->assertSame([], $plan['eligible']);
        $this->assertCount(1, $plan['skipped']);
        $this->assertSame('no_matching_package', $plan['skipped'][0]['reason']);
    }
}
