<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\Alert;
use App\Models\AuditLog;
use App\Models\Command;
use App\Models\Event;
use App\Models\KeyStat;
use App\Models\PasteEvent;
use App\Models\Setting;
use App\Services\SessionManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\BuildsLab;
use Tests\TestCase;

class AgentApiTest extends TestCase
{
    use BuildsLab, RefreshDatabase;

    private function batch(int $pcId, array $events, array $hb = []): array
    {
        return ['v' => 1, 'pc_id' => (string) $pcId, 'heartbeat' => $hb + ['mode' => 'test', 'user' => 'alice',
            'agent_version' => '0.1.0', 'local_time_ms' => now()->getTimestampMs() - 2000, 'capabilities' => ['keys' => true]],
            'events' => $events];
    }

    private function ev(int $seq, string $type, array $data): array
    {
        return ['seq' => $seq, 'ts' => now()->getTimestampMs() - 2000, 'type' => $type, 'data' => $data];
    }

    public function test_mtls_and_token_are_both_required(): void
    {
        $this->bootLab();
        [$pc, $token, $cert] = $this->enrolledPc();
        [, , $otherCert] = $this->enrolledPc('192.168.10.22', 'PC-02');

        $this->getJson('/api/agent/v1/policy')->assertUnauthorized();
        $this->withHeaders(['Authorization' => "Bearer $token"])->getJson('/api/agent/v1/policy')->assertForbidden();
        $this->withHeaders($this->agentHeaders($token, $otherCert))->getJson('/api/agent/v1/policy')->assertForbidden();
        $this->withHeaders($this->agentHeaders($token, $cert))->getJson('/api/agent/v1/policy')->assertOk()
            ->assertJsonStructure(['policy' => ['version', 'mode'], 'signatures' => ['version', 'bundle', 'signature'], 'realtime']);
    }

    public function test_mtls_cannot_be_switched_off(): void
    {
        $this->bootLab();
        [, $token, $cert] = $this->enrolledPc();
        config(['xephyguard.require_mtls' => false]); // old opt-out must have no effect

        $this->withHeaders(['Authorization' => "Bearer $token"])->getJson('/api/agent/v1/policy')->assertForbidden();
        $h = $this->agentHeaders($token, $cert);
        $this->withHeaders(['X-SSL-Client-Verify' => 'FAILED:unknown ca'] + $h)->getJson('/api/agent/v1/policy')->assertForbidden();
        $this->withHeaders(['X-SSL-Client-Verify' => 'NONE'] + $h)->getJson('/api/agent/v1/policy')->assertForbidden();
        $this->withHeaders(['X-SSL-Client-Cert' => 'not-a-cert'] + $h)->getJson('/api/agent/v1/policy')->assertForbidden();
    }

    public function test_token_is_bound_to_its_cert(): void
    {
        $this->bootLab();
        [$pc, $token, $cert] = $this->enrolledPc();
        [, , $otherCert] = $this->enrolledPc('192.168.10.22', 'PC-02');
        $agent = $pc->agents()->first();
        $this->assertNotSame(hash('sha256', $token), $agent->token_hash);

        // Re-pointing the row at another cert (e.g. a bad DB write) does not make the token work with it.
        $realFp = $agent->cert_fingerprint;
        $agent->update(['cert_fingerprint' => openssl_x509_fingerprint($otherCert, 'sha256')]);
        $this->withHeaders($this->agentHeaders($token, $otherCert))->getJson('/api/agent/v1/policy')->assertForbidden();
        $agent->update(['cert_fingerprint' => $realFp]);
        $this->withHeaders($this->agentHeaders($token, $cert))->getJson('/api/agent/v1/policy')->assertOk();
    }

    public function test_legacy_token_hash_is_upgraded_only_with_its_own_cert(): void
    {
        $this->bootLab();
        [$pc, $token, $cert] = $this->enrolledPc();
        [, , $otherCert] = $this->enrolledPc('192.168.10.22', 'PC-02');
        $agent = $pc->agents()->first();
        $agent->update(['token_hash' => hash('sha256', $token)]); // enrolled before S-11

        $this->withHeaders($this->agentHeaders($token, $otherCert))->getJson('/api/agent/v1/policy')->assertForbidden();
        $this->assertSame(hash('sha256', $token), $agent->fresh()->token_hash);
        $this->withHeaders($this->agentHeaders($token, $cert))->getJson('/api/agent/v1/policy')->assertOk();
        $this->assertSame(Agent::tokenHash($token, $agent->cert_fingerprint), $agent->fresh()->token_hash);
        $this->withHeaders($this->agentHeaders($token, $cert))->getJson('/api/agent/v1/policy')->assertOk();
    }

    public function test_batch_ingest_alerts_dedup_and_ack(): void
    {
        Queue::fake();
        $lab = $this->bootLab();
        [$pc, $token, $cert] = $this->enrolledPc();
        app(SessionManager::class)->start($lab, $this->profile('Test: AI blocked'), 'CS101');
        $h = $this->agentHeaders($token, $cert);
        $events = [
            $this->ev(1, 'rule_hit', ['rule_id' => 'proc.ollama', 'severity' => 'high', 'category' => 'local_llm',
                'description' => 'Ollama', 'subject' => 'ollama', 'actions' => ['log', 'warn', 'alert'], 'user' => 'alice']),
            $this->ev(2, 'key_stats', ['window_start' => now()->getTimestampMs() - 7000, 'window_s' => 5, 'keys' => 40,
                'backspaces' => 3, 'iki_mean' => 120.5, 'bursts' => 2, 'paste_chords' => 1, 'user' => 'alice']),
            $this->ev(3, 'paste', ['chars' => 1500, 'lines' => 60, 'code' => true, 'score' => 0.9, 'src' => 'firefox', 'dst' => 'code', 'user' => 'alice']),
            $this->ev(4, 'tamper', ['kind' => 'clock_change', 'delta_ms' => -3600000]),
            $this->ev(5, 'window_focus', ['app' => 'code', 'title' => 'code', 'user' => 'alice']),
        ];
        $r = $this->withHeaders($h)->postJson('/api/agent/v1/events', $this->batch($pc->id, $events))->assertOk();
        $this->assertSame(5, $r->json('ack_seq'));
        $this->assertSame(5, Event::count());
        $this->assertSame(1, KeyStat::count());
        $this->assertSame(1, PasteEvent::count());
        $this->assertEqualsCanonicalizing(['proc.ollama', 'behavior.large_paste', 'tamper.clock_change'], Alert::pluck('rule_id')->all());
        $pc->refresh();
        $this->assertSame('alert', $pc->status);
        $this->assertSame('alice', $pc->current_user);
        $this->assertSame('code', $pc->active_app);
        $this->assertGreaterThan(0, $pc->live_score);
        $this->assertNotEquals(0, $pc->agent->clock_offset_ms);

        // Re-sent batch after a lost ack: nothing duplicated.
        $this->withHeaders($h)->postJson('/api/agent/v1/events', $this->batch($pc->id, $events))->assertOk()->assertJson(['ack_seq' => 5]);
        $this->assertSame(5, Event::count());
        $this->assertSame(3, Alert::count());

        // Agent restarted (its local de-dup is reset) and reports the same hit with new seq numbers.
        $again = [
            $this->ev(6, 'rule_hit', $events[0]['data']),
            $this->ev(7, 'process_snapshot', ['hash' => 'h1', 'count' => 1, 'list' => [['pid' => 10, 'exe' => 'code', 'user' => 'alice', 'rss_mb' => 120, 'rule_id' => '']]]),
            $this->ev(8, 'process_snapshot', ['hash' => 'h2', 'count' => 2, 'list' => [['pid' => 42, 'exe' => 'ollama', 'user' => 'alice', 'rss_mb' => 800, 'rule_id' => 'proc.ollama'], ['pid' => 10, 'exe' => 'code', 'user' => 'alice', 'rss_mb' => 125, 'rule_id' => '']]]),
        ];
        $this->withHeaders($h)->postJson('/api/agent/v1/events', $this->batch($pc->id, $again))->assertOk();
        $this->assertSame(3, Alert::count());

        // High hit after review: the reviewed alert no longer suppresses it, a new alert is raised.
        Alert::where('rule_id', 'proc.ollama')->first()->acknowledgeBy($this->user('instructor')->id, null);
        $this->withHeaders($h)->postJson('/api/agent/v1/events', $this->batch($pc->id, [$this->ev(9, 'rule_hit', $events[0]['data'])]))->assertOk();
        $this->assertSame(2, Alert::where('rule_id', 'proc.ollama')->count());
        $this->assertSame(1, Alert::where('rule_id', 'proc.ollama')->whereNull('acknowledged_at')->count());

        // Medium hit after review: still de-duplicated for 30 min.
        $med = ['rule_id' => 'proc.med', 'severity' => 'medium', 'description' => 'Med', 'subject' => 'med', 'actions' => ['alert']];
        $this->withHeaders($h)->postJson('/api/agent/v1/events', $this->batch($pc->id, [$this->ev(10, 'rule_hit', $med)]))->assertOk();
        Alert::where('rule_id', 'proc.med')->first()->acknowledgeBy($this->user('instructor')->id, null);
        $this->withHeaders($h)->postJson('/api/agent/v1/events', $this->batch($pc->id, [$this->ev(11, 'rule_hit', $med)]))->assertOk();
        $this->assertSame(1, Alert::where('rule_id', 'proc.med')->count());
        // Only the latest process_snapshot row is kept per PC (zero DB bloat)
        $this->assertSame(1, Event::where('pc_id', $pc->id)->where('type', 'process_snapshot')->count());
        $this->actingAs($this->user('instructor'))
            ->getJson("/pcs/{$pc->id}")
            ->assertOk()
            ->assertJsonPath('running_processes.0.exe', 'ollama')
            ->assertJsonPath('running_processes.1.exe', 'code');
    }

    public function test_heartbeat_screen_cost_is_numbers_only_and_shown_in_the_pc_drawer(): void
    {
        Queue::fake();
        $this->bootLab();
        [$pc, $token, $cert] = $this->enrolledPc();
        $h = $this->agentHeaders($token, $cert);
        $usage = ['cpu_pct' => 0.4, 'screen' => ['fps' => 6.5, 'kbps' => 820, 'cpu_pct' => 5.9, 'level' => 3,
            'title' => 'secret window', 'fps_x' => 'x']];
        $this->withHeaders($h)->postJson('/api/agent/v1/events', $this->batch($pc->id, [], ['usage' => $usage]))->assertOk();
        $pc->refresh();
        $this->assertSame(['fps' => 6.5, 'kbps' => 820, 'cpu_pct' => 5.9, 'level' => 3], $pc->usage['screen']);
        $this->actingAs($this->user('admin'))->getJson("/pcs/{$pc->id}")->assertOk()
            ->assertJsonPath('pc.screen_cost', '6.5 fps · 820 kbit/s · 5.9 % CPU · throttle 3');

        // Not streaming: no usage.screen, no label.
        $this->withHeaders($h)->postJson('/api/agent/v1/events', $this->batch($pc->id, [], ['usage' => ['cpu_pct' => 0.4]]))->assertOk();
        $this->getJson("/pcs/{$pc->id}")->assertOk()->assertJsonPath('pc.screen_cost', null);
    }

    public function test_rejects_malformed_and_foreign_batches(): void
    {
        $this->bootLab();
        [$pc, $token, $cert] = $this->enrolledPc();
        $h = $this->agentHeaders($token, $cert);
        $this->withHeaders($h)->postJson('/api/agent/v1/events', $this->batch($pc->id + 99, []))->assertUnprocessable();
        $this->withHeaders($h)->postJson('/api/agent/v1/events', $this->batch($pc->id, [['seq' => 'x', 'type' => 'rule_hit']]))->assertUnprocessable();
        $this->withHeaders($h)->postJson('/api/agent/v1/events', $this->batch($pc->id, [$this->ev(1, 'rm_rf', [])]))->assertUnprocessable();
        $this->withHeaders($h)->postJson('/api/agent/v1/events', ['v' => 2] + $this->batch($pc->id, []))->assertUnprocessable();
    }

    public function test_unclean_restart_and_command_results(): void
    {
        $this->bootLab();
        [$pc, $token, $cert] = $this->enrolledPc();
        $cmd = Command::create(['pc_id' => $pc->id, 'type' => 'ping']);
        $this->withHeaders($this->agentHeaders($token, $cert))->postJson('/api/agent/v1/events', $this->batch($pc->id, [
            $this->ev(1, 'agent_started', ['previous_exit' => 'unclean']),
            $this->ev(2, 'command_result', ['command_id' => (string) $cmd->id, 'status' => 'ok', 'detail' => ['pong' => 1]]),
        ]))->assertOk();
        $this->assertSame('tamper.unclean_restart', Alert::first()->rule_id);
        $this->assertSame('ok', $cmd->fresh()->status);
    }

    public function test_network_lock_tamper_and_tunnel_hits_become_alerts(): void
    {
        $this->bootLab();
        [$pc, $token, $cert] = $this->enrolledPc();
        $this->withHeaders($this->agentHeaders($token, $cert))->postJson('/api/agent/v1/events', $this->batch($pc->id, [
            $this->ev(1, 'tamper', ['kind' => 'network_lock_removed', 'user' => 'alice']),
            $this->ev(2, 'rule_hit', ['rule_id' => 'net.tunnel_flow', 'severity' => 'medium', 'category' => 'tunnel',
                'description' => 'Connection to an outside host on a tunnel port', 'subject' => 'ssh:198.51.100.7:22',
                'actions' => ['log', 'alert'], 'mode' => 'test', 'user' => 'alice',
                'context' => ['process' => 'ssh', 'remote_ip' => '198.51.100.7', 'remote_port' => 22]]),
        ], ['network_lock' => 'observe']))->assertOk();
        $tamper = Alert::where('rule_id', 'tamper.network_lock_removed')->firstOrFail();
        $this->assertSame('Session network lock was removed locally (re-applied)', $tamper->title);
        $tunnel = Alert::where('rule_id', 'net.tunnel_flow')->firstOrFail();
        $this->assertSame('medium', $tunnel->severity);
        $this->assertStringContainsString('ssh:198.51.100.7:22', $tunnel->title);
    }

    /** S-67: a batch the agent kept offline goes to the session running at each event's time, not the one active now. */
    public function test_replayed_agent_batch_goes_to_the_session_running_at_each_event(): void
    {
        Queue::fake();
        $lab = $this->bootLab();
        [$pc, $token, $cert] = $this->enrolledPc();
        $sm = app(SessionManager::class);
        $at = fn (int $minutesAgo) => now()->subMinutes($minutesAgo)->getTimestampMs();
        $this->travel(-180)->minutes();
        $earlier = $sm->start($lab, $this->profile('Test: AI blocked'), 'CS101');
        $this->travel(60)->minutes();
        $sm->stop($earlier);
        $this->travelBack();
        $current = $sm->start($lab, $this->profile('Test: AI blocked'), 'CS102');

        $tamper = fn (int $seq, int $ts, string $kind) => ['seq' => $seq, 'ts' => $ts, 'type' => 'tamper', 'data' => ['kind' => $kind]];
        $batch = ['v' => 1, 'pc_id' => (string) $pc->id, 'heartbeat' => ['mode' => 'test', 'user' => 'alice', 'agent_version' => '0.1.0',
            'local_time_ms' => now()->getTimestampMs(), 'capabilities' => ['keys' => true]], 'events' => [
                $tamper(1, $at(150), 'clock_change'),        // during the earlier session
                $tamper(2, $at(90), 'config_changed'),       // between the sessions
                $tamper(3, $at(0), 'ca_changed'),            // now
            ]];
        $this->withHeaders($this->agentHeaders($token, $cert))->postJson('/api/agent/v1/events', $batch)->assertOk()->assertJson(['ack_seq' => 3]);

        $this->assertSame([$earlier->id, null, $current->id], Event::orderBy('seq')->pluck('lab_session_id')->all());
        $sid = fn (string $rule) => Alert::where('rule_id', $rule)->value('lab_session_id');
        $this->assertSame($earlier->id, $sid('tamper.clock_change'));   // not raised in the current session
        $this->assertNull($sid('tamper.config_changed'));
        $this->assertSame($current->id, $sid('tamper.ca_changed'));
        $this->assertSame(1, Alert::where('lab_session_id', $current->id)->count());
    }

    public function test_replayed_isolate_hit_from_an_ended_session_does_not_isolate_now(): void
    {
        Queue::fake();
        $lab = $this->bootLab();
        [$pc, $token, $cert] = $this->enrolledPc();
        $sm = app(SessionManager::class);
        $at = fn (int $minutesAgo) => now()->subMinutes($minutesAgo)->getTimestampMs();
        $this->travel(-180)->minutes();
        $earlier = $sm->start($lab, $this->profile('Test: AI blocked'), 'CS101');
        $this->travel(60)->minutes();
        $sm->stop($earlier);
        $this->travelBack();
        $current = $sm->start($lab, $this->profile('Test: AI blocked'), 'CS102');

        $hit = fn (int $seq, int $ts, string $rule) => ['seq' => $seq, 'ts' => $ts, 'type' => 'rule_hit', 'data' => [
            'rule_id' => $rule, 'category' => 'ai_web', 'severity' => 'high', 'description' => 'AI site', 'subject' => 'chat.example',
            'actions' => ['alert', 'isolate'], 'mode' => 'test']];
        $batch = fn (array $events) => ['v' => 1, 'pc_id' => (string) $pc->id, 'heartbeat' => ['mode' => 'test', 'user' => 'alice',
            'agent_version' => '0.1.0', 'local_time_ms' => now()->getTimestampMs(), 'capabilities' => ['keys' => true]], 'events' => $events];
        $h = $this->agentHeaders($token, $cert);

        // Replayed from the ended session: filed there, alert raised there, PC not isolated now.
        $this->withHeaders($h)->postJson('/api/agent/v1/events', $batch([$hit(1, $at(150), 'ai.old')]))->assertOk()
            ->assertJson(['ack_seq' => 1, 'isolated' => false]);
        $this->assertSame($earlier->id, Event::where('seq', 1)->value('lab_session_id'));
        $this->assertSame($earlier->id, Alert::where('rule_id', 'ai.old')->value('lab_session_id'));
        $this->assertFalse($pc->fresh()->isolated);
        $this->assertSame(0, AuditLog::where('action', 'pc.isolate')->count());

        // The same hit in the running session still isolates.
        $this->withHeaders($h)->postJson('/api/agent/v1/events', $batch([$hit(2, $at(0), 'ai.now')]))->assertOk()
            ->assertJson(['ack_seq' => 2, 'isolated' => true]);
        $this->assertSame($current->id, Alert::where('rule_id', 'ai.now')->value('lab_session_id'));
        $this->assertTrue($pc->fresh()->isolated);
    }

    public function test_broadcast_auth_only_for_own_channel(): void
    {
        $this->bootLab();
        [$pc, $token, $cert] = $this->enrolledPc();
        $h = $this->agentHeaders($token, $cert);
        $ok = $this->withHeaders($h)->postJson('/api/agent/v1/broadcasting/auth', ['socket_id' => '123.456', 'channel_name' => "private-pc.{$pc->id}"])
            ->assertOk()->json('auth');
        $key = config('reverb.apps.apps.0.key');
        $this->assertSame("$key:".hash_hmac('sha256', "123.456:private-pc.{$pc->id}", (string) config('reverb.apps.apps.0.secret')), $ok);
        $this->withHeaders($h)->postJson('/api/agent/v1/broadcasting/auth', ['socket_id' => '123.456', 'channel_name' => 'private-pc.999'])->assertForbidden();
        $this->withHeaders($h)->postJson('/api/agent/v1/broadcasting/auth', ['socket_id' => '123.456', 'channel_name' => 'private-lab.1'])->assertForbidden();
    }

    public function test_revoked_and_retired_agents_are_refused(): void
    {
        $this->bootLab();
        [$pc, $token, $cert] = $this->enrolledPc();
        $pc->update(['retired_at' => now()]);
        $this->withHeaders($this->agentHeaders($token, $cert))->getJson('/api/agent/v1/policy')->assertUnauthorized();
    }

    public function test_copy_from_chrome_and_paste_in_vscode_updates_dashboard(): void
    {
        $lab = $this->bootLab();
        [$pc, $token, $cert] = $this->enrolledPc();
        $h = $this->agentHeaders($token, $cert);

        // 1. Always-on collects no clipboard/keys (ETHICS, S-21); a Practice session does.
        $pol = $this->withHeaders($h)->getJson('/api/agent/v1/policy')->assertOk()->json('policy');
        $this->assertFalse($pol['collect']['clipboard']);
        $this->assertFalse($pol['collect']['keys']);
        app(SessionManager::class)->start($lab, $this->profile('Practice: AI allowed, logged'), 'CS100');
        $pol = $this->withHeaders($h)->getJson('/api/agent/v1/policy')->assertOk()->json('policy');
        $this->assertTrue($pol['collect']['clipboard']);
        $this->assertTrue($pol['collect']['keys']);
        $this->assertFalse($pol['collect']['files']);

        // 2. Student copies in Chrome
        $events = [
            $this->ev(1, 'window_focus', ['app' => 'chrome', 'title' => 'Tutorial - Google Chrome', 'user' => 'student1']),
            $this->ev(2, 'copy', ['chars' => 200, 'lines' => 8, 'code' => true, 'score' => 0.95, 'src' => 'chrome', 'dst' => '', 'user' => 'student1']),
        ];
        $this->withHeaders($h)->postJson('/api/agent/v1/events', $this->batch($pc->id, $events))->assertOk();

        $pc->refresh();
        $this->assertStringContainsString('Copy: chrome', $pc->last_event);

        // 3. Student switches to VS Code and pastes
        $events2 = [
            $this->ev(3, 'window_focus', ['app' => 'code', 'title' => 'main.cpp - Visual Studio Code', 'user' => 'student1']),
            $this->ev(4, 'paste', ['chars' => 200, 'lines' => 8, 'code' => true, 'score' => 0.95, 'src' => 'chrome', 'dst' => 'code', 'user' => 'student1']),
        ];
        $this->withHeaders($h)->postJson('/api/agent/v1/events', $this->batch($pc->id, $events2))->assertOk();

        $pc->refresh();
        // Tile reflects chrome -> code paste
        $this->assertStringContainsString('Paste: chrome → code', $pc->last_event);

        // Teacher dashboard PC drawer shows paste in timeline and pastes tab
        $dash = $this->actingAs($this->user('instructor'))->getJson("/pcs/{$pc->id}")->assertOk()->json();
        $this->assertSame('Paste: chrome → code (200 ch, 8 ln)', $dash['pc']['last_event']);

        $timelineSummary = collect($dash['timeline'])->firstWhere('type', 'paste')['summary'];
        $this->assertStringContainsString('chrome → code: paste 200 chars / 8 lines (code)', $timelineSummary);

        $pastesTab = collect($dash['pastes'])->firstWhere('is_copy', false);
        $this->assertSame('chrome', $pastesTab['source_app']);
        $this->assertSame('code', $pastesTab['target_app']);
        $this->assertSame(200, $pastesTab['chars']);

        // 4. Student copies in a.cpp and pastes in b.cpp in the same VS Code. The agent sends the file part only
        //    with title_capture=full (I-AGENT-9) and the server drops it otherwise (S-29), so turn full on here.
        $practice = $this->profile('Practice: AI allowed, logged');
        $practice->update(['agent' => ['title_capture' => 'full'] + ($practice->agent ?? [])]);
        Setting::put('privacy.title_capture.practice', 'full');
        $this->assertSame('full', $this->withHeaders($h)->getJson('/api/agent/v1/policy')->json('policy.title_capture'));
        $events3 = [
            $this->ev(5, 'window_focus', ['app' => 'code', 'title' => 'a.cpp - Project - Visual Studio Code', 'user' => 'student1']),
            $this->ev(6, 'copy', ['chars' => 85, 'lines' => 4, 'code' => true, 'score' => 0.9, 'src' => 'code (a.cpp)', 'dst' => '', 'user' => 'student1']),
            $this->ev(7, 'window_focus', ['app' => 'code', 'title' => 'b.cpp - Project - Visual Studio Code', 'user' => 'student1']),
            $this->ev(8, 'paste', ['chars' => 85, 'lines' => 4, 'code' => true, 'score' => 0.9, 'src' => 'code (a.cpp)', 'dst' => 'code (b.cpp)', 'user' => 'student1']),
        ];
        $this->withHeaders($h)->postJson('/api/agent/v1/events', $this->batch($pc->id, $events3))->assertOk();

        $pc->refresh();
        $this->assertSame('Paste: code (a.cpp) → code (b.cpp) (85 ch, 4 ln)', $pc->last_event);

        $dash2 = $this->actingAs($this->user('instructor'))->getJson("/pcs/{$pc->id}")->assertOk()->json();
        $this->assertSame('Paste: code (a.cpp) → code (b.cpp) (85 ch, 4 ln)', $dash2['pc']['last_event']);

        $timelineSummary2 = collect($dash2['timeline'])->firstWhere('summary', 'code (a.cpp) → code (b.cpp): paste 85 chars / 4 lines (code)');
        $this->assertNotNull($timelineSummary2);

        $pastesTab2 = collect($dash2['pastes'])->where('is_copy', false)->firstWhere('source_app', 'code (a.cpp)');
        $this->assertSame('code (b.cpp)', $pastesTab2['target_app']);
        $this->assertSame(85, $pastesTab2['chars']);
    }

    public function test_policy_includes_browser_ai_overview_suppression(): void
    {
        $lab = $this->bootLab();
        [$pc, $token, $cert] = $this->enrolledPc();
        $h = $this->agentHeaders($token, $cert);

        // 1. Session with 'Test: AI blocked' (google_udm14 is true)
        $profile = $this->profile('Test: AI blocked');
        app(SessionManager::class)->start($lab, $profile, 'EXAM1');

        $res = $this->withHeaders($h)->getJson('/api/agent/v1/policy')->assertOk()->json();
        $this->assertTrue($res['policy']['suppress_ai_overview']);

        // 2. Update profile to disable google_udm14
        $net = $profile->network;
        $net['google_udm14'] = false;
        $profile->update(['network' => $net]);

        $res2 = $this->withHeaders($h)->getJson('/api/agent/v1/policy')->assertOk()->json();
        $this->assertFalse($res2['policy']['suppress_ai_overview']);
    }

    public function test_test_mode_extension_and_local_model_rule_hits_create_alerts(): void
    {
        Queue::fake();
        $lab = $this->bootLab();
        [$pc, $token, $cert] = $this->enrolledPc();
        app(SessionManager::class)->start($lab, $this->profile('Exam: strict'), 'EXAM-AI');
        $h = $this->agentHeaders($token, $cert);

        $events = [
            $this->ev(1, 'rule_hit', [
                'rule_id' => 'ext.codeium',
                'severity' => 'low',
                'category' => 'extension',
                'description' => 'Codeium / Windsurf plugin (installed in antigravity)',
                'subject' => 'installed:antigravity:codeium.codeium:student1',
                'actions' => ['log', 'alert'],
                'mode' => 'test',
                'context' => ['ide' => 'antigravity', 'extension' => 'codeium.codeium', 'activity' => ''],
                'user' => 'student1',
            ]),
            $this->ev(2, 'rule_hit', [
                'rule_id' => 'file.gguf',
                'severity' => 'high',
                'category' => 'local_model',
                'description' => 'Quantized LLM weights',
                'subject' => '/mnt/usb/llama-3.gguf',
                'actions' => ['log', 'warn', 'alert'],
                'mode' => 'test',
                'context' => ['path' => '/mnt/usb/llama-3.gguf', 'size_mb' => 4200.0, 'rule_id' => 'file.gguf'],
                'user' => 'student1',
            ]),
        ];

        $this->withHeaders($h)->postJson('/api/agent/v1/events', $this->batch($pc->id, $events))
            ->assertOk()->assertJson(['ack_seq' => 2]);

        $this->assertEqualsCanonicalizing(['ext.codeium', 'file.gguf'], Alert::pluck('rule_id')->all());
        $dash = $this->actingAs($this->user('instructor'))->getJson("/pcs/{$pc->id}")->assertOk()->json();
        $rulesInTimeline = collect($dash['timeline'])->pluck('summary')->implode("\n");
        $this->assertStringContainsString('antigravity', $rulesInTimeline);
        $this->assertStringContainsString('/mnt/usb/llama-3.gguf', $rulesInTimeline);
    }
}
