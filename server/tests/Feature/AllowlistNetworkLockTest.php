<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LabSession;
use App\Models\Profile;
use App\Models\Setting;
use App\Services\PolicyService;
use App\Services\SessionManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsLab;
use Tests\TestCase;

/**
 * Allowlist Step 8 (docs/plan/allowlist.md, F135): in proxy_only mode an allowlist PC gets the session network
 * lock `strict` (DECISIONS #23: only the CCC, where the proxy runs) whatever the session chose, and a PAC without
 * the DIRECT fallback also in Practice. Other PCs keep the session's lock and the Step 7 PAC.
 */
class AllowlistNetworkLockTest extends TestCase
{
    use BuildsLab, RefreshDatabase;

    private function pick(Profile $p, array $slugs): Profile
    {
        $net = $p->network ?? [];
        $net['allowlist'] = ['templates' => $slugs];
        $p->update(['network' => $net]);

        return $p->refresh();
    }

    private function proxyOnly(): void
    {
        Setting::put('network_mode', 'proxy_only');
        Setting::put('ccc_ip', '192.168.10.2');
    }

    private function pac(string $ip)
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->get('https://localhost/proxy.pac')->assertOk();
    }

    public function test_picks_allowlist_only_for_test_and_practice_profiles_with_templates(): void
    {
        $this->bootLab();
        foreach (['test' => true, 'practice' => true, 'always_on' => false] as $mode => $want) {
            $p = new Profile(['name' => $mode, 'mode' => $mode, 'network' => ['allowlist' => ['templates' => ['python-docs']]]]);
            $this->assertSame($want, $p->picksAllowlist(), $mode);
        }
        $this->assertFalse((new Profile(['mode' => 'test', 'network' => []]))->picksAllowlist());
        $this->assertFalse((new Profile(['mode' => 'test', 'network' => ['allowlist' => ['templates' => []]]]))->picksAllowlist());
        // a template that no longer exists still counts: the PC fails closed (Step 4), it is not let out
        $this->assertTrue((new Profile(['mode' => 'practice', 'network' => ['allowlist' => ['templates' => ['gone']]]]))->picksAllowlist());
    }

    public function test_allowlist_session_is_strict_whatever_the_session_chose(): void
    {
        $lab = $this->bootLab();
        [$pc] = $this->enrolledPc('192.168.10.21');
        $pb = app(PolicyService::class);
        $this->proxyOnly();
        $sm = app(SessionManager::class);

        foreach (['Test: AI blocked', 'Practice: AI blocked', 'Practice: AI allowed, logged'] as $name) {
            $profile = $this->pick($this->profile($name), ['python-docs']);
            $session = $sm->start($lab, $profile, 'CS101');
            $this->assertSame('strict', $pb->forPc($pc)['network_lock'], $name);
            foreach (['off', 'observe'] as $lock) {
                $sm->setNetworkLock($session, $lock);
                $this->assertSame('strict', $pb->forPc($pc)['network_lock'], "$name / $lock");
            }
            $sm->stop($session);
            $this->assertArrayNotHasKey('network_lock', $pb->forPc($pc));   // no session: Always-on, never locked
        }

        // the gateway enforces instead (nft allowlist_clients): no lock in the policy
        $session = $sm->start($lab, $this->profile('Test: AI blocked'), 'CS102');
        Setting::put('network_mode', 'gateway');
        $this->assertArrayNotHasKey('network_lock', $pb->forPc($pc));
        $sm->stop($session);
    }

    public function test_without_templates_the_session_lock_is_unchanged_and_picks_change_the_version(): void
    {
        $lab = $this->bootLab();
        [$pc] = $this->enrolledPc('192.168.10.21');
        $pb = app(PolicyService::class);
        $this->proxyOnly();
        $sm = app(SessionManager::class);
        $practice = $this->profile('Practice: AI blocked');
        $session = $sm->start($lab, $practice, 'CS101');
        $this->assertSame('observe', $pb->forPc($pc)['network_lock']);        // default, as before Step 8
        $sm->setNetworkLock($session, 'off');
        $this->assertSame('off', $pb->forPc($pc)['network_lock']);

        $before = $pb->forPc($pc)['version'];
        $this->pick($practice, ['python-docs']);
        $this->assertSame('strict', $pb->forPc($pc)['network_lock']);
        $this->assertNotSame($before, $pb->forPc($pc)['version']);            // agents re-fetch on the next ack
        $this->pick($practice, []);
        $this->assertSame('off', $pb->forPc($pc)['network_lock']);
    }

    public function test_override_profile_with_templates_locks_only_its_pc(): void
    {
        $lab = $this->bootLab();
        [$a] = $this->enrolledPc('192.168.10.21', 'PC-01');
        [$b] = $this->enrolledPc('192.168.10.22', 'PC-02');
        $pb = app(PolicyService::class);
        $this->proxyOnly();
        $sm = app(SessionManager::class);
        $session = $sm->start($lab, $this->profile('Practice: AI blocked'), 'CS101');
        $sm->setOverride($session, $b, $this->pick($this->profile('Practice: AI allowed, logged'), ['cpp-reference']), 'seat');

        $this->assertSame('observe', $pb->forPc($a)['network_lock']);
        $this->assertSame('strict', $pb->forPc($b)['network_lock']);
        $this->pac('192.168.10.21')->assertSee('PROXY 192.168.10.2:8080; DIRECT', false);
        $this->pac('192.168.10.22')->assertSee('return "PROXY 192.168.10.2:8080";', false);
    }

    public function test_pac_has_no_direct_fallback_for_a_practice_allowlist_pc(): void
    {
        $lab = $this->bootLab();
        [$pc] = $this->enrolledPc('192.168.10.21');
        $this->proxyOnly();
        $sm = app(SessionManager::class);
        $practice = $this->profile('Practice: AI blocked');

        $session = $sm->start($lab, $practice, 'CS101');
        $this->pac('192.168.10.21')->assertSee('PROXY 192.168.10.2:8080; DIRECT', false);   // Practice: fallback kept
        $sm->stop($session);

        $session = $sm->start($lab, $this->pick($practice, ['python-docs']), 'CS101');
        $this->pac('192.168.10.21')->assertSee('return "PROXY 192.168.10.2:8080";', false)
            ->assertDontSee('; DIRECT', false);
        $this->pac('192.168.10.99')->assertSee('PROXY 192.168.10.2:8080; DIRECT', false);   // unknown host: unchanged
        $sm->stop($session);
        $this->pac('192.168.10.21')->assertSee('PROXY 192.168.10.2:8080; DIRECT', false);   // session over

        // Always-on picks (stored by hand; the form refuses them) never restrict
        $this->pick($this->profile('Always-on'), ['python-docs']);
        $this->pac('192.168.10.21')->assertSee('PROXY 192.168.10.2:8080; DIRECT', false);
        $this->assertNull(LabSession::activeFor($lab->id));
    }
}
