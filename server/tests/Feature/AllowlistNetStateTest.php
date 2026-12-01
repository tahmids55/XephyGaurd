<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AllowlistEntry;
use App\Models\AllowlistTemplate;
use App\Models\Lab;
use App\Models\Pc;
use App\Models\Profile;
use App\Services\AllowlistService;
use App\Services\NetworkPolicyWriter;
use App\Services\NetworkSeed;
use App\Services\SessionManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\BuildsLab;
use Tests\TestCase;

/** Allowlist Step 4 (docs/plan/allowlist.md "State-document contract", F135): NetworkPolicyWriter writes the allowlist fields. */
class AllowlistNetStateTest extends TestCase
{
    use BuildsLab, RefreshDatabase;

    /** The top-level keys of the state document before Step 4; a lab without an allowlist PC still gets exactly these. */
    private const KEYS_WITHOUT_ALLOWLIST = ['version', 'generated_at', 'network_mode', 'ccc_ip', 'lab_subnet', 'lan_if', 'wan_if',
        'proxy_port', 'agent_port', 'groups', 'categories', 'path_rules', 'group_categories', 'always_block', 'doh_ips', 'google',
        'inspect_hosts', 'vpn_ports', 'session_clients', 'log_urls', 'retention_days_raw', 'events_url'];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    private function pcs(int $from, int $count): void
    {
        for ($i = $from; $i < $from + $count; $i++) {
            Pc::create(['lab_id' => Lab::current()->id, 'name' => "PC-$i", 'hostname' => "pc-$i",
                'ip' => "192.168.10.$i", 'os' => 'Linux', 'macs' => []]);
        }
    }

    private function pc(int $n): Pc
    {
        return Pc::where('name', "PC-$n")->firstOrFail();
    }

    /** Stores the pick directly (the profile form refuses unknown slugs and always_on picks; the writer must not trust that). */
    private function pick(Profile $p, array $slugs): Profile
    {
        $net = $p->network ?? [];
        $net['allowlist'] = ['templates' => $slugs];
        $p->update(['network' => $net]);

        return $p->refresh();
    }

    /** Enabled domains of a seeded template, as the database holds them. */
    private function domains(string $slug): array
    {
        $d = AllowlistTemplate::where('slug', $slug)->firstOrFail()->entries()->where('enabled', true)->pluck('value')->all();
        sort($d, SORT_STRING);

        return $d;
    }

    private function build(): array
    {
        return app(NetworkPolicyWriter::class)->build();
    }

    private function written(): array
    {
        return json_decode((string) file_get_contents(config('xephyguard.net_state_path')), true);
    }

    public function test_allowlist_pc_is_in_groups_allowlist_only(): void
    {
        $lab = $this->bootLab();
        $this->pcs(21, 3);
        $test = $this->pick($this->profile('Test: AI blocked'), ['python-docs']);
        $sm = app(SessionManager::class);
        $session = $sm->start($lab, $test, 'CS101');
        $sm->setOverride($session, $this->pc(22), $this->profile('Practice: AI blocked'), 'seat');

        $s = $this->build();
        $key = 'p'.$test->id;
        $this->assertSame(['192.168.10.21', '192.168.10.23'], $s['groups']['allowlist']);
        $this->assertSame([], $s['groups']['test']);                       // never also in test ...
        $this->assertSame(['192.168.10.22'], $s['groups']['block_ai']);    // ... the override PC blocks as before
        $this->assertSame([], $s['groups']['exempt']);
        $this->assertSame([$key => $this->domains('python-docs')], $s['allowlists']);
        $this->assertNotSame([], $s['allowlists'][$key]);
        $this->assertSame([$key => ['192.168.10.21', '192.168.10.23']], $s['allowlist_clients']);
        $this->assertSame($test->network['block_categories'], $s['group_categories']['allowlist']);   // the blocklist still wins
        $this->assertSame([], $s['group_categories']['test']);
        $this->assertSame(['doh'], $s['always_block']);                    // applies to every group, also allowlist
        $this->assertSame(['192.168.10.21', '192.168.10.22', '192.168.10.23'], $s['session_clients']);
        $this->assertTrue($s['google']['force_udm14']);                    // the allowlist PCs block AI: as before Step 4

        // every IP in groups.allowlist is in exactly one allowlist_clients key, and every key has a list
        $this->assertEqualsCanonicalizing($s['groups']['allowlist'], array_merge(...array_values($s['allowlist_clients'])));
        $this->assertSame(array_keys($s['allowlist_clients']), array_keys($s['allowlists']));
        // Step 10 (owner 2026-12-01): known background hosts whose refusals the proxy only counts, from data/
        $this->assertSame(NetworkSeed::defaults('allowlist_quiet_hosts'), $s['allowlist_quiet']);
        $this->assertContains('msftconnecttest.com', $s['allowlist_quiet']);
        $this->assertNotContains('bing.com', $s['allowlist_quiet']);       // a search engine a student may type stays logged

        $sm->stop($session);
        $this->assertArrayNotHasKey('allowlists', $this->build());         // no running session: no allowlist
        $this->assertArrayNotHasKey('allowlist_quiet', $this->build());
    }

    public function test_override_profile_picks_its_own_allowlist(): void
    {
        $lab = $this->bootLab();
        $this->pcs(21, 3);
        $cpp = $this->pick($this->profile('Practice: AI blocked'), ['cpp-reference']);
        $open = $this->pick($this->profile('Practice: AI allowed, logged'), ['java-docs']);   // blocks no category
        $sm = app(SessionManager::class);
        $session = $sm->start($lab, $this->profile('Test: AI blocked'), 'CS101');
        $sm->setOverride($session, $this->pc(22), $cpp, 'seat');
        $sm->setOverride($session, $this->pc(23), $open, 'accommodation');

        $s = $this->build();
        $this->assertSame(['192.168.10.21'], $s['groups']['test']);
        $this->assertSame(['192.168.10.22', '192.168.10.23'], $s['groups']['allowlist']);
        $this->assertSame([], $s['groups']['exempt']);                     // an allowlist restricts: not an exemption
        $this->assertEquals(['p'.$cpp->id => $this->domains('cpp-reference'), 'p'.$open->id => $this->domains('java-docs')], $s['allowlists']);
        $this->assertEquals(['p'.$cpp->id => ['192.168.10.22'], 'p'.$open->id => ['192.168.10.23']], $s['allowlist_clients']);
        $this->assertSame($cpp->network['block_categories'], $s['group_categories']['allowlist']);
    }

    public function test_union_of_templates_is_sorted_deduplicated_and_skips_disabled_entries(): void
    {
        $lab = $this->bootLab();
        $this->pcs(21, 1);
        $svc = app(AllowlistService::class);
        $a = $svc->createTemplate('course-a', 'Course A', null);
        $b = $svc->createTemplate('course-b', 'Course B', null);
        $svc->addEntry($a, 'zeta.example.org');
        $svc->addEntry($a, 'https://Docs.Example.com/');
        $svc->addEntry($b, '*.docs.example.com');                          // same entry as in A once normalized
        $svc->addEntry($b, 'alpha.example.net');
        $svc->setEnabled($svc->addEntry($b, 'off.example.com'), false);
        $test = $this->pick($this->profile('Test: AI blocked'), ['course-a', 'course-b']);
        app(SessionManager::class)->start($lab, $test, 'CS101');

        $this->assertSame(['p'.$test->id => ['alpha.example.net', 'docs.example.com', 'zeta.example.org']], $this->build()['allowlists']);
    }

    public function test_deleted_or_empty_templates_fail_closed_to_an_empty_list(): void
    {
        $lab = $this->bootLab();
        $this->pcs(21, 2);
        $svc = app(AllowlistService::class);
        $off = $svc->createTemplate('all-off', 'All off', null);
        $svc->setEnabled($svc->addEntry($off, 'example.com'), false);
        $gone = $this->pick($this->profile('Test: AI blocked'), ['deleted-template']);    // template no longer exists
        $empty = $this->pick($this->profile('Practice: AI blocked'), ['all-off', 'deleted-template']);
        $sm = app(SessionManager::class);
        $session = $sm->start($lab, $gone, 'CS101');
        $sm->setOverride($session, $this->pc(22), $empty, 'seat');

        $s = $this->build();
        $this->assertSame(['192.168.10.21', '192.168.10.22'], $s['groups']['allowlist']);   // still restricted ...
        $this->assertEquals(['p'.$gone->id => [], 'p'.$empty->id => []], $s['allowlists']);   // ... to the CCC only
        $this->assertSame([], $s['groups']['test']);
        $this->assertSame([], $s['groups']['block_ai']);
    }

    public function test_always_on_never_gets_an_allowlist(): void
    {
        $lab = $this->bootLab();
        $this->pcs(21, 2);
        $this->pick($this->profile('Always-on'), ['python-docs']);       // stored by hand; the form refuses this
        $this->assertArrayNotHasKey('allowlists', $this->build());         // no session: Always-on applies

        $sm = app(SessionManager::class);
        $session = $sm->start($lab, $this->profile('Test: AI blocked'), 'CS101');
        $sm->setOverride($session, $this->pc(22), $this->profile('Always-on'), 'seat');
        $s = $this->build();
        $this->assertArrayNotHasKey('allowlists', $s);
        $this->assertArrayNotHasKey('allowlist', $s['groups']);
        $this->assertSame(['192.168.10.21'], $s['groups']['test']);
    }

    public function test_isolated_and_exempt_win_over_allowlist(): void
    {
        $lab = $this->bootLab();
        $this->pcs(21, 3);
        $test = $this->pick($this->profile('Test: AI blocked'), ['python-docs']);
        $sm = app(SessionManager::class);
        $session = $sm->start($lab, $test, 'CS101');
        $this->pc(22)->update(['isolated' => true]);
        $sm->setOverride($session, $this->pc(23), $this->profile('Practice: AI allowed, logged'), 'accommodation');
        // a stale row that shares PC-21's IP and runs the plain Test profile
        Pc::create(['lab_id' => $lab->id, 'name' => 'PC-old', 'hostname' => 'pc-old', 'ip' => '192.168.10.21', 'os' => 'Linux', 'macs' => []]);

        $s = $this->build();
        $this->assertSame(['192.168.10.22'], $s['groups']['isolated']);
        $this->assertSame(['192.168.10.23'], $s['groups']['exempt']);
        $this->assertSame(['192.168.10.21'], $s['groups']['allowlist']);
        $this->assertSame(['p'.$test->id => ['192.168.10.21']], $s['allowlist_clients']);
        $this->assertSame([], $s['groups']['test']);
    }

    public function test_document_without_an_allowlist_pc_is_unchanged(): void
    {
        $lab = $this->bootLab();
        $this->pcs(21, 3);
        $sm = app(SessionManager::class);
        $session = $sm->start($lab, $this->profile('Test: AI blocked'), 'CS101');
        $sm->setOverride($session, $this->pc(22), $this->profile('Practice: AI allowed, logged'), 'accommodation');
        $sm->setOverride($session, $this->pc(23), $this->profile('Practice: AI blocked'), 'seat');
        $strip = fn (array $s) => array_diff_key($s, ['version' => 1, 'generated_at' => 1]);
        $before = $this->build();

        $this->assertSame(self::KEYS_WITHOUT_ALLOWLIST, array_keys($before));
        $this->assertSame(['test', 'block_ai', 'isolated', 'exempt'], array_keys($before['groups']));
        $this->assertSame(['test', 'block_ai'], array_keys($before['group_categories']));
        $this->assertSame(['192.168.10.21'], $before['groups']['test']);

        // templates and picks that no running session uses change nothing, byte for byte
        $exam = $this->pick($this->profile('Exam: strict'), ['python-docs', 'web-dev-mdn']);
        $svc = app(AllowlistService::class);
        $svc->addEntry($svc->createTemplate('unused', 'Unused', null), 'example.com');
        $after = $this->build();
        $this->assertSame(json_encode($strip($before)), json_encode($strip($after)));

        $sm->setOverride($session, $this->pc(21), $exam, 'seat');          // and one that is used shows up
        $this->assertSame(['192.168.10.21'], $this->build()['groups']['allowlist']);
    }

    public function test_template_changes_rewrite_the_state_file(): void
    {
        $lab = $this->bootLab();
        $this->pcs(21, 1);
        $this->actingAs($this->user('admin'));
        $test = $this->pick($this->profile('Test: AI blocked'), ['python-docs']);
        app(SessionManager::class)->start($lab, $test, 'CS101');
        $key = 'p'.$test->id;
        $tpl = AllowlistTemplate::where('slug', 'python-docs')->firstOrFail();
        $version = fn () => $this->written()['version'];

        $this->post(route('allowlists.add', $tpl), ['value' => 'peps.python.org'])->assertSessionHasNoErrors();
        $this->assertContains('peps.python.org', $this->written()['allowlists'][$key]);

        $entry = AllowlistEntry::where('value', 'peps.python.org')->firstOrFail();
        $this->post(route('allowlists.toggle', $entry))->assertRedirect();
        $this->assertNotContains('peps.python.org', $this->written()['allowlists'][$key]);

        $this->post(route('allowlists.import', $tpl), ['text' => "wiki.python.org\n"])->assertSessionHasNoErrors();
        $this->assertContains('wiki.python.org', $this->written()['allowlists'][$key]);

        $wiki = AllowlistEntry::where('value', 'wiki.python.org')->firstOrFail();
        $this->delete(route('allowlists.delete', $wiki))->assertRedirect();
        $this->assertNotContains('wiki.python.org', $this->written()['allowlists'][$key]);
        $this->assertSame($this->domains('python-docs'), $this->written()['allowlists'][$key]);

        $v = $version();
        $this->post(route('allowlists.update', $tpl), ['name' => 'Python docs'])->assertSessionHasNoErrors();
        $this->assertSame($v + 1, $version());
        $this->post(route('allowlists.store'), ['slug' => 'spare', 'name' => 'Spare'])->assertSessionHasNoErrors();
        $this->assertSame($v + 2, $version());
        $this->delete(route('allowlists.destroy', 'spare'))->assertSessionHasNoErrors();
        $this->assertSame($v + 3, $version());

        // the profile's pick: profile save rewrites the state (ProfileController::saveProfile)
        $this->post(route('profiles.save', $test), ['name' => $test->name, 'mode' => 'test',
            'block_categories' => $test->network['block_categories'], 'title_capture' => 'app_only',
            'allowlist_form' => '1', 'allowlist_templates' => ['cpp-reference']])->assertSessionHasNoErrors();
        $this->assertSame([$key => $this->domains('cpp-reference')], $this->written()['allowlists']);
        $this->post(route('profiles.save', $test), ['name' => $test->name, 'mode' => 'test',
            'block_categories' => $test->network['block_categories'], 'title_capture' => 'app_only',
            'allowlist_form' => '1'])->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('allowlists', $this->written());
        $this->assertSame(['192.168.10.21'], $this->written()['groups']['test']);
    }
}
