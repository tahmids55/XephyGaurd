<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Lab;
use App\Models\Pc;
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
