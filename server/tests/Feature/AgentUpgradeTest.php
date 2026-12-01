<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Command;
use App\Models\Pc;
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

    /** Online Windows PC on 0.1.0, eligible for the staged 0.2.0 .exe. */
    private function winPc(string $ip, string $name): Pc
    {
        [$pc] = $this->enrolledPc($ip, $name);
        $pc->update(['os' => 'Windows 11', 'mode' => 'always_on', 'last_seen_at' => now()]);
        $pc->agent->update(['version' => '0.1.0']);

        return $pc;
    }

    public function test_upgrade_page_is_admin_only(): void
    {
        $this->bootLab();
        $this->stageRelease('0.2.0');
        $this->winPc('192.168.10.21', 'WIN-01');

        foreach (['assistant', 'instructor'] as $role) {
            $u = $this->user($role);
            $this->actingAs($u)->get('/upgrades')->assertForbidden();
            $this->actingAs($u)->getJson('/upgrades.json')->assertForbidden();
            $this->actingAs($u)->post('/upgrades/canary', ['pc' => 1, 'version' => '0.2.0'])->assertForbidden();
            $this->actingAs($u)->post('/upgrades/rollout', ['version' => '0.2.0', 'batch' => 10])->assertForbidden();
        }
        $this->assertSame(0, Command::where('type', 'upgrade')->count());

        $admin = $this->user('admin');
        $this->actingAs($admin)->get('/upgrades')->assertOk()->assertSee('v0.2.0')->assertSee('WIN-01')
            ->assertSee('XephyGuard-Setup-0.2.0.exe')->assertDontSee($this->stageRelease('0.2.0')['sig']);
        $this->actingAs($admin)->getJson('/upgrades.json')->assertOk()
            ->assertJsonPath('version', '0.2.0')->assertJsonPath('rows.0.state', 'none')->assertJsonPath('rows.0.eligible', true);
    }

    public function test_upgrade_page_without_staged_release_shows_error_and_no_actions(): void
    {
        $this->bootLab();
        $this->actingAs($this->user('admin'))->get('/upgrades')->assertOk()
            ->assertSee('Staged release manifest not found')->assertDontSee('Upgrade canary PC');
    }

    public function test_canary_upgrades_one_pc_and_status_follows_command_result_and_heartbeat(): void
    {
        $this->bootLab();
        $this->stageRelease('0.2.0');
        $canary = $this->winPc('192.168.10.21', 'WIN-01');
        $this->winPc('192.168.10.22', 'WIN-02');
        $admin = $this->user('admin');

        $this->actingAs($admin)->post('/upgrades/canary', ['pc' => $canary->id, 'version' => '0.2.0'])
            ->assertRedirect()->assertSessionHas('status');
        $cmd = Command::where('type', 'upgrade')->sole();
        $this->assertSame($canary->id, $cmd->pc_id);
        $this->assertSame($admin->id, $cmd->user_id);

        // A second click while in flight sends nothing.
        $this->actingAs($admin)->post('/upgrades/canary', ['pc' => $canary->id, 'version' => '0.2.0'])->assertSessionHas('error');
        $this->assertSame(1, Command::where('type', 'upgrade')->count());

        $svc = app(ReleaseService::class);
        $this->assertSame('sent', $svc->rolloutStatus([$canary->fresh('agent')], '0.2.0')[$canary->id]['state']);
        $cmd->update(['status' => 'ok', 'result' => ['stage' => 'launching', 'version' => '0.2.0']]);
        $this->assertSame('launching', $svc->rolloutStatus([$canary->fresh('agent')], '0.2.0')[$canary->id]['state']);
        $canary->agent->update(['version' => '0.2.0']);
        $this->assertSame('done', $svc->rolloutStatus([$canary->fresh('agent')], '0.2.0')[$canary->id]['state']);

        // Stale in-flight commands become stalled and stop blocking.
        $cmd->update(['status' => 'sent']);
        $canary->agent->update(['version' => '0.1.0']);
        Command::whereKey($cmd->id)->update(['created_at' => now()->subMinutes(ReleaseService::IN_FLIGHT_MINUTES + 1)]);
        $this->assertSame('stalled', $svc->rolloutStatus([$canary->fresh('agent')], '0.2.0')[$canary->id]['state']);

        // Canary on a test-mode PC is refused with a readable reason.
        $canary->update(['mode' => 'test']);
        $this->actingAs($admin)->post('/upgrades/canary', ['pc' => $canary->id, 'version' => '0.2.0'])
            ->assertSessionHas('error', fn (string $m) => str_contains($m, 'Test mode'));
        $this->assertSame(1, Command::where('type', 'upgrade')->count());
    }

    public function test_rollout_sends_batches_waits_for_in_flight_and_halts_on_failures(): void
    {
        $this->bootLab();
        $this->stageRelease('0.2.0');
        $pcs = collect(range(1, 5))->map(fn (int $i) => $this->winPc("192.168.10.2{$i}", "WIN-0{$i}"));
        $admin = $this->user('admin');
        $rollout = fn (array $extra = []) => $this->actingAs($admin)->post('/upgrades/rollout', ['version' => '0.2.0', 'batch' => 2] + $extra);

        // Wrong version (manifest re-staged since the page loaded) is refused.
        $this->actingAs($admin)->post('/upgrades/rollout', ['version' => '9.9.9', 'batch' => 2])->assertSessionHas('error');
        $this->assertSame(0, Command::where('type', 'upgrade')->count());

        // Batch 1: two PCs.
        $rollout()->assertSessionHas('status');
        $first = Command::where('type', 'upgrade')->orderBy('id')->get();
        $this->assertCount(2, $first);

        // Batch 2 refused while batch 1 is in flight.
        $rollout()->assertSessionHas('error', fn (string $m) => str_contains($m, 'still upgrading'));
        $this->assertSame(2, Command::where('type', 'upgrade')->count());

        // Batch 1 finishes: one upgraded, one failed -> rollout halts (limit 0).
        Pc::find($first[0]->pc_id)->agent->update(['version' => '0.2.0']);
        $first[1]->update(['status' => 'failed', 'result' => ['reason' => 'bad_signature']]);
        $rollout()->assertSessionHas('error', fn (string $m) => str_contains($m, 'halted'));
        $this->assertSame(2, Command::where('type', 'upgrade')->count());
        $this->actingAs($admin)->getJson('/upgrades.json')->assertJsonPath('counts.failed', 1)->assertJsonPath('counts.done', 1);

        // Explicit override sends the next batch, never re-sending to the failed PC.
        $rollout(['continue_after_failures' => '1'])->assertSessionHas('status');
        $second = Command::where('type', 'upgrade')->where('id', '>', $first[1]->id)->pluck('pc_id');
        $this->assertCount(2, $second);
        $this->assertNotContains($first[1]->pc_id, $second->all());
        $this->assertNotContains($first[0]->pc_id, $second->all());

        $audit = AuditLog::where('action', 'agent.upgrade_dispatch')->get();
        $this->assertCount(2, $audit);
        $this->assertSame($admin->email, $audit->last()->details['by']);
        $this->assertCount(5, $pcs);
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
