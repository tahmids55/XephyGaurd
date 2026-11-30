<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\Command;
use App\Models\Pc;
use App\Services\AgentDiagnostics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsLab;
use Tests\TestCase;

/** Admin Diagnostics page (docs/DEBUGGING.md): per-PC verdict on where the agent <-> CCC round trip breaks. */
class AgentDiagnosticsTest extends TestCase
{
    use BuildsLab, RefreshDatabase;

    private function rowFor(Pc $pc): array
    {
        return app(AgentDiagnostics::class)->pcs()->firstWhere(fn ($r) => $r['pc']->id === $pc->id);
    }

    public function test_only_admins_open_the_page(): void
    {
        $this->bootLab();
        $this->actingAs($this->user('instructor'))->get('/debug')->assertForbidden();
        $this->actingAs($this->user('admin'))->get('/debug')->assertOk()->assertSee('Server chain')->assertSee('Command log')
            ->assertSee('Classic look')->assertSee('Modern look');
    }

    public function test_verdict_names_the_broken_hop(): void
    {
        $this->bootLab();
        [$pc] = $this->enrolledPc();

        $pc->forceFill(['last_seen_at' => null])->save();
        $this->assertSame(['bad', 'Agent → :8443'], [$this->rowFor($pc)['level'], $this->rowFor($pc)['where']]);

        $pc->forceFill(['last_seen_at' => now()->subMinutes(10)])->save();
        $this->assertStringContainsString('No heartbeat for 10 min', $this->rowFor($pc)['why']);

        $pc->forceFill(['last_seen_at' => now(), 'usage' => ['realtime' => false, 'helpers' => 1]])->save();
        $this->assertSame('Reverb WebSocket', $this->rowFor($pc)['where']);

        $pc->forceFill(['usage' => ['realtime' => true, 'helpers' => 1]])->save();
        $this->assertSame('ok', $this->rowFor($pc)['level']);

        $cmd = Command::create(['pc_id' => $pc->id, 'type' => 'ping', 'args' => []]);
        $cmd->forceFill(['created_at' => now()->subMinute()])->save();
        $row = $this->rowFor($pc);
        $this->assertSame(['bad', 'Reverb → agent', 1], [$row['level'], $row['where'], $row['cmd_stuck']]);

        $cmd->update(['status' => 'failed', 'result' => ['error' => 'no_helper'], 'acked_at' => now()]);
        $row = $this->rowFor($pc);
        $this->assertSame('warn', $row['level']);
        $this->assertStringContainsString('no_helper', $row['why']);

        Agent::where('pc_id', $pc->id)->update(['revoked_at' => now()]);
        $this->assertSame('Enrollment', $this->rowFor($pc)['where']);
    }

    public function test_ping_sends_a_ping_command_and_audits_it(): void
    {
        $this->bootLab();
        [$pc] = $this->enrolledPc();
        $this->actingAs($this->user('admin'))->post("/debug/ping/{$pc->id}")->assertRedirect();
        $this->assertSame('ping', Command::where('pc_id', $pc->id)->latest('id')->value('type'));
        $this->assertNotNull(AuditLog::where('action', 'pc.debug.ping')->first());
    }

    public function test_json_report_hides_staff_message_text(): void
    {
        $this->bootLab();
        [$pc] = $this->enrolledPc();
        Command::create(['pc_id' => $pc->id, 'type' => 'message', 'args' => ['text' => 'secret words here', 'title' => 'Hi']]);
        $res = $this->actingAs($this->user('admin'))->getJson('/debug.json')->assertOk()
            ->assertJsonPath('commands.0.type', 'message')->assertJsonPath('pcs.0.id', $pc->id);
        $this->assertStringNotContainsString('secret words', $res->getContent());
        $this->assertStringContainsString('17 chars', $res->getContent());
    }
}
