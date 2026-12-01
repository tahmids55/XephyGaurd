<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\AllowlistEntry;
use App\Models\AllowlistTemplate;
use App\Models\LabSession;
use App\Models\NetEvent;
use App\Models\Profile;
use App\Models\Setting;
use App\Services\AllowlistLabels;
use App\Services\PolicyService;
use App\Services\SessionManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\BuildsLab;
use Tests\TestCase;

/**
 * Allowlist Step 9 (docs/plan/allowlist.md, F135): staff and students see that a session runs on an allowlist, and
 * refusals arrive as `blocked` events with category `allowlist` (owner 2026-12-01, option (c)) that are shown apart
 * from blocklist hits and never raise an alert.
 */
class AllowlistVisibilityTest extends TestCase
{
    use BuildsLab, RefreshDatabase;

    private function pick(Profile $p, array $slugs): Profile
    {
        $net = $p->network ?? [];
        $net['allowlist'] = ['templates' => $slugs];
        $p->update(['network' => $net]);

        return $p->refresh();
    }

    private static function tplName(string $slug): string
    {
        return (string) AllowlistTemplate::query()->where('slug', $slug)->value('name');
    }

    /** PC-01 runs the session profile (python-docs), PC-02 an override profile (cpp-reference), PC-03 an override without templates. */
    private function labWithOverrides(): array
    {
        $lab = $this->bootLab();
        [$a] = $this->enrolledPc('192.168.10.21', 'PC-01');
        [$b] = $this->enrolledPc('192.168.10.22', 'PC-02');
        [$c] = $this->enrolledPc('192.168.10.23', 'PC-03');
        $sm = app(SessionManager::class);
        $session = $sm->start($lab, $this->pick($this->profile('Test: AI blocked'), ['python-docs']), 'CS101');
        $sm->setOverride($session, $b, $this->pick($this->profile('Practice: AI blocked'), ['cpp-reference']), 'seat');
        $sm->setOverride($session, $c, $this->profile('Practice: AI allowed, logged'), 'accommodation');

        return [$lab, $session, $a, $b, $c];
    }

    public function test_allowlist_refusal_is_stored_without_path_or_alert_and_shown_apart(): void
    {
        Queue::fake();
        $lab = $this->bootLab();
        [$pc] = $this->enrolledPc('192.168.10.21', 'PC-01');
        $pc->update(['last_seen_at' => now(), 'status' => 'clean']);
        $session = app(SessionManager::class)->start($lab, $this->pick($this->profile('Test: AI blocked'), ['python-docs']), 'CS101');
        $ts = now()->getTimestampMs();
        $this->withToken('test-internal-token')->postJson('/api/internal/net-events', ['events' => [
            ['client_ip' => '192.168.10.21', 'host' => 'chatgpt.com', 'layer' => 'sni', 'action' => 'blocked',
                'category' => 'ai', 'matched' => 'chatgpt.com', 'reason' => 'domain blocklist', 'ts' => $ts],
            ['client_ip' => '192.168.10.21', 'host' => 'tracker.example', 'layer' => 'connect', 'action' => 'blocked',
                'category' => 'allowlist', 'reason' => "not on this PC's allowlist", 'ts' => $ts + 1],
            ['client_ip' => '::ffff:192.168.10.21', 'host' => 'settings-win.data.microsoft.com', 'layer' => 'sni',
                'action' => 'blocked', 'category' => 'allowlist', 'reason' => "not on this PC's allowlist",
                'smuggled' => 'dropped', 'ts' => $ts + 2],
        ]])->assertOk()->assertJson(['stored' => 3]);

        $row = NetEvent::query()->where('host', 'tracker.example')->sole();
        $this->assertSame(['allowlist', 'connect', 'blocked', null, null, $session->id],
            [$row->category, $row->layer, $row->action, $row->path, $row->matched, $row->lab_session_id]);
        $this->assertSame(0, Alert::query()->count());                       // no alert for blocked events, as before
        $this->assertSame('Not on allowlist: settings-win.data.microsoft.com', $pc->fresh()->last_event);

        // PC inspector: All traffic lists them (host names only), AI traffic does not
        $json = $this->actingAs($this->user('assistant'))->getJson("/pcs/{$pc->id}")->assertOk()->json();
        $traffic = collect($json['traffic'])->keyBy('host');
        $this->assertSame(['blocked', 'allowlist'], [$traffic['tracker.example']['action'], $traffic['tracker.example']['category']]);
        $this->assertSame(['chatgpt.com'], collect($json['ai_traffic'])->pluck('domain')->all());

        // session report: blocklist hits and allowlist refusals in separate tables
        $html = $this->actingAs($this->user('instructor'))->get("/reports/{$session->id}")->assertOk()
            ->assertSee('Blocked connections (1)')->assertSee('Not on the allowlist (2)')
            ->assertSee('they never count towards a score')->getContent();
        $this->assertLessThan(strpos($html, 'Not on the allowlist'), strpos($html, 'chatgpt.com'));
        $this->assertGreaterThan(strpos($html, 'Not on the allowlist'), strpos($html, 'tracker.example'));
    }

    public function test_agent_notice_names_the_templates_only_for_allowlist_pcs_in_a_session(): void
    {
        [, $session, $a, $b, $c] = $this->labWithOverrides();
        $pb = app(PolicyService::class);
        $py = self::tplName('python-docs');
        $cpp = self::tplName('cpp-reference');
        $this->assertStringContainsString("can reach only these websites: {$py} (and the lab server)", $pb->forPc($a)['notice_text']);
        $this->assertStringContainsString("can reach only these websites: {$cpp} (and the lab server)", $pb->forPc($b)['notice_text']);
        $this->assertStringContainsString('also for websites this computer contacts by itself in the background', $pb->forPc($a)['notice_text']);
        $this->assertStringNotContainsString('only these websites', $pb->forPc($c)['notice_text']);

        // a renamed template reaches the cached policy
        AllowlistTemplate::query()->where('slug', 'python-docs')->sole()->update(['name' => 'Py docs']);
        $this->assertStringContainsString('only these websites: Py docs (and', $pb->forPc($a)['notice_text']);

        app(SessionManager::class)->stop($session);
        $this->assertStringNotContainsString('only these websites', $pb->forPc($a)['notice_text']);
    }

    public function test_notice_page_lists_the_allowed_sites_of_the_running_session(): void
    {
        $this->get('/notice')->assertOk();   // before any lab exists: no error
        [, $session] = $this->labWithOverrides();
        $big = AllowlistTemplate::query()->create(['slug' => 'big', 'name' => 'Big list', 'builtin' => false, 'edited' => true]);
        foreach (range(1, AllowlistLabels::NOTICE_MAX_DOMAINS + 1) as $i) {
            AllowlistEntry::query()->create(['template_id' => $big->id, 'value' => "site{$i}.example", 'kind' => 'domain', 'enabled' => true]);
        }
        AllowlistEntry::query()->create(['template_id' => $big->id, 'value' => 'off.example', 'kind' => 'domain', 'enabled' => false]);
        $this->pick($this->profile('Practice: AI blocked'), ['cpp-reference', 'big']);

        $this->get('/notice')->assertOk()
            ->assertSee('Allowed websites in this session')
            ->assertSee(self::tplName('python-docs'))->assertSee('docs.python.org')
            ->assertSee(self::tplName('cpp-reference'))
            ->assertSee('Big list')->assertSee((AllowlistLabels::NOTICE_MAX_DOMAINS + 1).' websites (ask the lab staff for the full list)')
            ->assertDontSee('site1.example')
            ->assertSee('every website that is not on it, also those this computer contacts by itself in the background');

        app(SessionManager::class)->stop($session);
        $this->get('/notice')->assertOk()->assertDontSee('Allowed websites in this session')
            ->assertSee('every website that is not on it');                  // the general row stays
    }

    public function test_sessions_page_shows_the_allowlist_and_in_proxy_only_that_its_pcs_stay_strict(): void
    {
        [, $session, , $b, $c] = $this->labWithOverrides();
        $this->actingAs($this->user('assistant'));
        $this->get('/sessions')->assertOk()
            ->assertSee('allowlist: '.self::tplName('python-docs'))
            ->assertSee('1 PC on an allowlist by override')
            ->assertSee('allowlist: '.self::tplName('cpp-reference'))          // PC-02's override row
            ->assertSee('no allowlist (override)')                          // PC-03's override row
            ->assertDontSee('always on network lock');                      // gateway mode: no lock shown

        Setting::put('network_mode', 'proxy_only');
        $this->get('/sessions')->assertOk()
            ->assertSee('PCs on an allowlist are always on network lock <b>strict</b>', false)
            ->assertSee('it does not loosen them')
            ->assertSee('Allowlist PCs stay strict')
            ->assertSee('this choice does not loosen them');
        $this->actingAs($this->user('instructor'))->from('/sessions')
            ->post("/sessions/{$session->id}/network-lock", ['network_lock' => 'off'])
            ->assertRedirect('/sessions')->assertSessionHas('status', 'Network lock set to off. PCs switch within seconds. PCs on an allowlist stay on strict.');
        $this->assertSame('strict', app(PolicyService::class)->forPc($b)['network_lock']);
        $this->assertSame('off', app(PolicyService::class)->forPc($c)['network_lock']);
    }

    public function test_sessions_page_without_an_allowlist_is_unchanged(): void
    {
        $lab = $this->bootLab();
        $this->enrolledPc('192.168.10.21', 'PC-01');
        Setting::put('network_mode', 'proxy_only');
        app(SessionManager::class)->start($lab, $this->profile('Test: AI blocked'), 'CS101');
        $this->actingAs($this->user('assistant'))->get('/sessions')->assertOk()
            ->assertDontSee('data-allowlist', false)->assertDontSee('allowlist:')->assertDontSee('always on network lock')
            ->assertDontSee('Allowlist PCs stay strict');
        $this->get('/')->assertOk()->assertDontSee('data-allowlist', false)->assertDontSee('on an allowlist by override');
    }

    public function test_lab_map_shows_the_allowlist_for_the_session_and_override_pcs(): void
    {
        [, , $a, $b, $c] = $this->labWithOverrides();
        $this->actingAs($this->user('assistant'));
        $html = $this->get('/')->assertOk()
            ->assertSee('allowlist: '.self::tplName('python-docs'))
            ->assertSee('1 PC on an allowlist by override')->getContent();
        preg_match('#<script type="application/json" id="xg-live-data">(.*?)</script>#s', $html, $m);
        $pcs = collect(json_decode($m[1], true)['pcs'])->keyBy('name');
        $this->assertSame([self::tplName('python-docs'), false], [$pcs['PC-01']['allowlist'], $pcs['PC-01']['allowlist_override']]);
        $this->assertSame([self::tplName('cpp-reference'), true], [$pcs['PC-02']['allowlist'], $pcs['PC-02']['allowlist_override']]);
        $this->assertSame([null, true], [$pcs['PC-03']['allowlist'], $pcs['PC-03']['allowlist_override']]);

        $tiles = collect($this->getJson('/lab/feed')->assertOk()->json('tiles'))->keyBy('id');
        $this->assertSame(self::tplName('python-docs'), $tiles[$a->id]['allowlist']);
        $this->assertTrue($tiles[$b->id]['allowlist_override']);
        $this->assertNull($tiles[$c->id]['allowlist']);
        $this->assertNull(LabSession::query()->where('status', 'active')->first()?->ended_at);
    }
}
