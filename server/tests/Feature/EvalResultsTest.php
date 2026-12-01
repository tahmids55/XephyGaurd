<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Lab;
use App\Models\NetEvent;
use App\Models\Pc;
use App\Models\Setting;
use App\Services\SessionManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsLab;
use Tests\TestCase;

/** eval Step 3 (I-EVAL-6): the red-team harness's preflight reads enrollment, mode and session from here. */
class EvalResultsTest extends TestCase
{
    use BuildsLab, RefreshDatabase;

    private function results(string $ip): TestResponse
    {
        return $this->withToken('test-internal-token')
            ->getJson('/api/internal/eval/results?pc_ip='.$ip.'&since_ms='.now()->getTimestampMs())->assertOk();
    }

    public function test_reports_enrollment_mode_and_session(): void
    {
        Queue::fake();
        $lab = $this->bootLab();
        $this->enrolledPc('192.168.10.21', 'PC-01');

        $this->results('192.168.10.21')->assertJsonPath('enrolled', true)
            ->assertJsonPath('effective_mode', 'always_on')->assertJsonPath('session', null);

        $s = app(SessionManager::class)->start($lab, $this->profile('Test: AI blocked'), 'CS101');
        $this->results('192.168.10.21')->assertJsonPath('effective_mode', 'test')
            ->assertJsonPath('session.id', $s->id)->assertJsonPath('session.mode', 'test');

        app(SessionManager::class)->stop($s);
        $this->results('192.168.10.21')->assertJsonPath('effective_mode', 'always_on')->assertJsonPath('session', null);
    }

    /** allowlist Step 10 (F135): the allowlist red team's preflight and the live run's refusal count read these. */
    public function test_reports_the_allowlist_network_mode_and_filters_by_category(): void
    {
        Queue::fake();
        $lab = $this->bootLab();
        [$pc] = $this->enrolledPc('192.168.10.21', 'PC-01');
        $this->results('192.168.10.21')->assertJsonPath('allowlist', null)->assertJsonPath('network_mode', 'gateway');

        $profile = $this->profile('Practice: AI blocked');
        $profile->update(['network' => [...($profile->network ?? []), 'allowlist' => ['templates' => ['python-docs', 'redteam']]]]);
        $this->results('192.168.10.21')->assertJsonPath('allowlist', null);            // no session: no allowlist
        $s = app(SessionManager::class)->start($lab, $profile->refresh(), 'CS101');
        Setting::put('network_mode', 'proxy_only');
        $this->results('192.168.10.21')->assertJsonPath('effective_mode', 'practice')
            ->assertJsonPath('allowlist', ['python-docs', 'redteam'])->assertJsonPath('network_mode', 'proxy_only');

        $at = now()->subSecond();
        foreach (['allowlist', 'allowlist', 'ai'] as $i => $cat) {
            NetEvent::create(['pc_id' => $pc->id, 'lab_session_id' => $s->id, 'client_ip' => '192.168.10.21',
                'host' => "h$i.example", 'layer' => 'connect', 'action' => 'blocked', 'category' => $cat, 'occurred_at' => $at]);
        }
        $q = '/api/internal/eval/results?pc_ip=192.168.10.21&since_ms='.$at->subMinute()->getTimestampMs();
        $this->withToken('test-internal-token')->getJson($q)->assertOk()->assertJsonCount(3, 'net_events');
        $this->withToken('test-internal-token')->getJson($q.'&category=allowlist')->assertOk()
            ->assertJsonCount(2, 'net_events')->assertJsonPath('net_events.1.host', 'h1.example');

        app(SessionManager::class)->stop($s);
        $this->results('192.168.10.21')->assertJsonPath('allowlist', null);
    }

    public function test_unknown_or_unenrolled_pc(): void
    {
        $this->bootLab();
        Pc::create(['lab_id' => Lab::current()->id, 'name' => 'PC-09', 'hostname' => 'pc-09', 'ip' => '192.168.10.29',
            'os' => 'Linux', 'macs' => ['aa:bb:cc:00:00:09']]);

        $this->results('192.168.10.99')->assertJsonPath('pc', null)->assertJsonPath('enrolled', false)
            ->assertJsonPath('effective_mode', null)->assertJsonPath('session', null);
        $this->results('192.168.10.29')->assertJsonPath('pc.name', 'PC-09')->assertJsonPath('enrolled', false);
    }
}
