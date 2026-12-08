<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\Event;
use App\Models\Setting;
use App\Services\InspectorQueries;
use App\Support\LabTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsLab;
use Tests\TestCase;

/** S-43: the inspector (PC detail) data comes from InspectorQueries (moved out of DashboardController). */
class InspectorQueriesTest extends TestCase
{
    use BuildsLab, RefreshDatabase;

    public function test_for_pc_returns_the_drawer_data_and_hides_evidence_without_permission(): void
    {
        $this->bootLab();
        [$pc] = $this->enrolledPc();
        $this->processSnapshot($pc, [['pid' => 42, 'exe' => 'python3']]);
        Event::create(['pc_id' => $pc->id, 'agent_id' => $pc->agent->id, 'received_at' => now(), 'seq' => 2, 'type' => 'process_start', 'occurred_at' => now(),
            'data' => ['pid' => 42, 'exe' => 'python3']]);
        Event::create(['pc_id' => $pc->id, 'agent_id' => $pc->agent->id, 'received_at' => now(), 'seq' => 3, 'type' => 'process_start', 'occurred_at' => now()->subHours(30),
            'data' => ['pid' => 7, 'exe' => 'old']]);

        $d = app(InspectorQueries::class)->forPc($pc, null, false);

        foreach (['pc', 'student', 'alerts', 'timeline', 'running_processes', 'extensions', 'artifacts', 'browser_tabs',
            'ai_traffic', 'processes', 'adapters', 'listening_ports', 'devices', 'network', 'pastes', 'keyrate', 'evidence'] as $key) {
            $this->assertArrayHasKey($key, $d);
        }
        $this->assertSame([], $d['evidence']);
        $this->assertSame([['pid' => 42, 'exe' => 'python3']], $d['running_processes']);
        // Without a session the window is the last 24 h: the 30 h old start is not listed.
        $this->assertSame(['python3'], $d['processes']->pluck('exe')->all());
        $this->assertSame('started python3', InspectorQueries::summarize('process_start', ['exe' => 'python3']));
    }

    /**
     * Screen view acks a screen_lease command every few seconds (~480 command_result events per PC per day).
     * They must not push the USB, port, AI traffic and program rows out of the inspector, nor fill the timeline.
     */
    public function test_command_results_do_not_crowd_out_the_inspector_tabs(): void
    {
        $this->bootLab();
        [$pc] = $this->enrolledPc();
        $agentId = $pc->agent->id;
        $old = now()->subHour();
        $base = ['pc_id' => $pc->id, 'agent_id' => $agentId, 'received_at' => $old, 'occurred_at' => $old];
        Event::create($base + ['seq' => 1, 'type' => 'device', 'data' => ['action' => 'add', 'class' => 'usb_device', 'vendor' => '2d95', 'product' => '6001', 'rule_id' => 'dev.phone']]);
        Event::create($base + ['seq' => 2, 'type' => 'listening_port', 'data' => ['port' => 11434, 'process' => 'ollama', 'rule_id' => 'port.ollama']]);
        Event::create($base + ['seq' => 3, 'type' => 'rule_hit', 'data' => ['rule_id' => 'net.browser_ai', 'description' => 'AI web service', 'context' => ['process' => 'msedge', 'domain' => 'chatgpt.com']]]);
        Event::create($base + ['seq' => 4, 'type' => 'process_start', 'data' => ['pid' => 9, 'exe' => 'ollama']]);
        $rows = [];
        for ($i = 0; $i < 250; $i++) {
            $at = now()->subMinutes(30)->addSeconds($i * 2);
            $rows[] = ['pc_id' => $pc->id, 'agent_id' => $agentId, 'seq' => 100 + $i, 'type' => 'command_result',
                'occurred_at' => $at, 'received_at' => $at, 'data' => json_encode(['command_id' => (string) $i, 'status' => 'ok', 'detail' => []])];
        }
        Event::insert($rows);

        $d = app(InspectorQueries::class)->forPc($pc, null, false);

        $this->assertSame(['dev.phone'], $d['devices']->pluck('rule_id')->all());
        $this->assertSame([11434], $d['listening_ports']->pluck('port')->all());
        $this->assertSame(['chatgpt.com'], $d['ai_traffic']->pluck('domain')->all());
        $this->assertSame(['ollama'], $d['processes']->pluck('exe')->all());
        $this->assertNotContains('command_result', $d['timeline']->pluck('type')->all());
        $this->assertCount(4, $d['timeline']);
    }

    /** Stored times are UTC; the inspector, lab feed and alert payload show them in the lab timezone setting. */
    public function test_times_are_shown_in_the_lab_timezone(): void
    {
        $this->bootLab();
        [$pc] = $this->enrolledPc();
        $at = now()->subHour()->startOfSecond();
        Event::create(['pc_id' => $pc->id, 'agent_id' => $pc->agent->id, 'received_at' => $at, 'seq' => 1,
            'type' => 'process_start', 'occurred_at' => $at, 'data' => ['pid' => 9, 'exe' => 'ollama']]);
        $alert = Alert::create(['pc_id' => $pc->id, 'rule_id' => 'r1', 'severity' => 'high',
            'category' => 'tamper', 'title' => 'agent stopped', 'occurred_at' => $at]);
        Setting::put('timezone', 'Asia/Dhaka');
        $dhaka = $at->copy()->setTimezone('Asia/Dhaka')->format('H:i:s');
        $this->assertNotSame($at->format('H:i:s'), $dhaka);

        $d = app(InspectorQueries::class)->forPc($pc, null, false);
        $this->assertSame($dhaka, $d['timeline'][0]['at']);
        $this->assertSame($dhaka, $d['processes'][0]['at']);
        $this->assertSame($dhaka, $d['alerts'][0]['occurred_at']);
        $this->assertSame($dhaka, $alert->fresh()->broadcastPayload()['occurred_at']);
        $this->assertSame($dhaka, $this->actingAs($this->user('assistant'))->getJson('/lab/feed')->json('events.0.at'));

        Setting::put('timezone', 'Not/AZone');   // a bad value falls back to app.timezone (UTC) instead of throwing
        $this->assertSame($at->format('H:i:s'), LabTime::fmt($at));
    }

    /** A mode switch makes the agent re-send every adapter: the Network tab lists each adapter once, newest state. */
    public function test_adapters_are_listed_once_with_their_newest_state(): void
    {
        $this->bootLab();
        [$pc] = $this->enrolledPc();
        $seq = 0;
        foreach ([now()->subMinute(), now()] as $i => $at) {
            foreach (['wlo1', 'tailscale0'] as $name) {
                Event::create(['pc_id' => $pc->id, 'agent_id' => $pc->agent->id, 'received_at' => $at, 'occurred_at' => $at, 'seq' => ++$seq,
                    'type' => 'net_adapter', 'data' => ['change' => 'present', 'name' => $name, 'addresses' => ["10.0.0.$i"]]]);
            }
        }

        $adapters = app(InspectorQueries::class)->forPc($pc, null, false)['adapters'];

        $this->assertEqualsCanonicalizing(['wlo1', 'tailscale0'], $adapters->pluck('name')->all());
        $this->assertSame([['10.0.0.1'], ['10.0.0.1']], $adapters->pluck('addresses')->all());
    }
}
