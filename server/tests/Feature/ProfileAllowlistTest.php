<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AllowlistEntry;
use App\Models\AllowlistTemplate;
use App\Models\AuditLog;
use App\Models\Profile;
use App\Services\Bootstrap;
use App\Services\NoticeText;
use App\Services\PolicyService;
use App\Services\SessionManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\BuildsLab;
use Tests\TestCase;

/** Allowlist Step 3 (docs/plan/allowlist.md, F135): profiles pick templates; template delete. Nothing enforced yet. */
class ProfileAllowlistTest extends TestCase
{
    use BuildsLab, RefreshDatabase;

    /** The fields the profile form always sends, for $profile (title capture and collectors as stored). */
    private function form(Profile $p, array $extra = []): array
    {
        $agent = $p->agent ?? [];

        return array_merge([
            'name' => $p->name, 'mode' => $p->mode, 'description' => $p->description,
            'block_categories' => $p->network['block_categories'] ?? [],
            'strict_egress' => ($p->network['strict_egress'] ?? false) ? '1' : null,
            'google_udm14' => ($p->network['google_udm14'] ?? false) ? '1' : null,
            'title_capture' => $agent['title_capture'] ?? 'app_only',
            'collect' => array_keys(array_filter($agent['collect'] ?? [])),
        ], $extra);
    }

    private function lastAudit(string $action): ?AuditLog
    {
        return AuditLog::query()->where('action', $action)->latest('id')->first();
    }

    public function test_save_with_templates_stores_sorted_unique_slugs_and_audits_them(): void
    {
        $this->bootLab();
        $this->actingAs($this->user('admin'));
        $test = $this->profile('Test: AI blocked');

        $this->post(route('profiles.save', $test), $this->form($test, ['allowlist_form' => '1',
            'allowlist_templates' => ['python-docs', 'cpp-reference', 'python-docs']]))
            ->assertRedirect()->assertSessionHasNoErrors();
        $test->refresh();
        $this->assertSame(['templates' => ['cpp-reference', 'python-docs']], $test->network['allowlist']);
        $this->assertSame(['cpp-reference', 'python-docs'], $test->allowlistTemplates());
        $this->assertSame(['ai', 'ide', 'marketplace', 'vpn', 'custom'], $test->network['block_categories']);
        $this->assertSame(['name' => 'Test: AI blocked', 'allowlist_templates' => ['cpp-reference', 'python-docs']],
            $this->lastAudit('profile.save')->details);

        // A new Practice profile may pick one too.
        $this->post(route('profiles.save'), ['name' => 'Python lab', 'mode' => 'practice', 'title_capture' => 'app_only',
            'allowlist_form' => '1', 'allowlist_templates' => ['python-docs']])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['python-docs'], $this->profile('Python lab')->allowlistTemplates());

        // Ticking none removes the field: the profile is back to today's behaviour.
        $this->post(route('profiles.save', $test), $this->form($test, ['allowlist_form' => '1']))->assertSessionHasNoErrors();
        $test->refresh();
        $this->assertArrayNotHasKey('allowlist', $test->network);
        $this->assertSame([], $test->allowlistTemplates());
        $this->assertSame([], $this->lastAudit('profile.save')->details['allowlist_templates']);
    }

    public function test_unknown_slug_is_refused_and_nothing_is_saved(): void
    {
        $this->bootLab();
        $this->actingAs($this->user('admin'));
        $test = $this->profile('Test: AI blocked');
        $before = $test->network;
        $audits = AuditLog::query()->count();

        $this->post(route('profiles.save', $test), $this->form($test, ['description' => 'changed', 'allowlist_form' => '1',
            'allowlist_templates' => ['python-docs', 'no-such-template']]))
            ->assertSessionHasErrors(['allowlist_templates.1' => 'Unknown allowlist template "no-such-template".']);
        $this->post(route('profiles.save', $test), $this->form($test, ['allowlist_form' => '1', 'allowlist_templates' => [['x']]]))
            ->assertSessionHasErrors('allowlist_templates.0');
        $this->post(route('profiles.save', $test), $this->form($test, ['allowlist_form' => '1', 'allowlist_templates' => 'python-docs']))
            ->assertSessionHasErrors('allowlist_templates');
        $test->refresh();
        $this->assertSame($before, $test->network);
        $this->assertNotSame('changed', $test->description);
        $this->assertSame($audits, AuditLog::query()->count());
    }

    public function test_always_on_profiles_cannot_pick_templates(): void
    {
        $this->bootLab();
        $this->actingAs($this->user('admin'));
        $always = $this->profile('Always-on');
        $msg = 'Always-on profiles cannot use an allowlist: allowlists apply only in Test and Practice sessions. '
            .'Untick the allowlist templates or choose another type.';

        $this->post(route('profiles.save', $always), $this->form($always, ['allowlist_form' => '1',
            'allowlist_templates' => ['python-docs']]))->assertSessionHasErrors(['allowlist_templates' => $msg]);
        $this->assertArrayNotHasKey('allowlist', $always->fresh()->network);

        // Switching a profile that has templates to Always-on is refused too, also when the form omits the picker.
        $test = $this->profile('Test: AI blocked');
        $this->post(route('profiles.save', $test), $this->form($test, ['allowlist_form' => '1', 'allowlist_templates' => ['java-docs']]))
            ->assertSessionHasNoErrors();
        $this->post(route('profiles.save', $test), $this->form($test, ['mode' => 'always_on', 'title_capture' => 'off']))
            ->assertSessionHasErrors(['allowlist_templates' => $msg]);
        $this->post(route('profiles.save', $test), $this->form($test, ['mode' => 'always_on', 'title_capture' => 'off',
            'allowlist_form' => '1', 'allowlist_templates' => ['java-docs']]))->assertSessionHasErrors('allowlist_templates');
        $test->refresh();
        $this->assertSame('test', $test->mode);
        $this->assertSame(['java-docs'], $test->allowlistTemplates());

        // Unticking them first makes the switch possible.
        $this->post(route('profiles.save', $test), $this->form($test, ['mode' => 'always_on', 'title_capture' => 'off',
            'allowlist_form' => '1']))->assertSessionHasNoErrors();
        $this->assertSame('always_on', $test->fresh()->mode);
    }

    public function test_editing_other_fields_keeps_the_allowlist(): void
    {
        $this->bootLab();
        $this->actingAs($this->user('admin'));
        $test = $this->profile('Test: AI blocked');
        $this->post(route('profiles.save', $test), $this->form($test, ['allowlist_form' => '1',
            'allowlist_templates' => ['web-dev-mdn', 'python-docs']]))->assertSessionHasNoErrors();
        $test->refresh();

        // The page form sends the picker with the stored ticks.
        $this->post(route('profiles.save', $test), $this->form($test, ['description' => 'Edited', 'strict_egress' => null,
            'allowlist_form' => '1', 'allowlist_templates' => $test->allowlistTemplates()]))->assertSessionHasNoErrors();
        $test->refresh();
        $this->assertSame('Edited', $test->description);
        $this->assertFalse($test->network['strict_egress']);
        $this->assertSame(['python-docs', 'web-dev-mdn'], $test->allowlistTemplates());

        // A form without the picker (older page, script) keeps what is stored.
        $this->post(route('profiles.save', $test), $this->form($test, ['block_categories' => ['ai'], 'google_udm14' => null]))
            ->assertSessionHasNoErrors();
        $test->refresh();
        $this->assertSame(['ai'], $test->network['block_categories']);
        $this->assertFalse($test->network['google_udm14']);
        $this->assertSame(['python-docs', 'web-dev-mdn'], $test->allowlistTemplates());
        $this->assertSame(['python-docs', 'web-dev-mdn'], $this->lastAudit('profile.save')->details['allowlist_templates']);
    }

    public function test_builtin_profiles_have_no_allowlist_and_bootstrap_neither_adds_nor_removes_one(): void
    {
        $this->bootLab();
        $builtin = Profile::query()->where('builtin', true)->get();
        $this->assertCount(5, $builtin);
        foreach ($builtin as $p) {
            $this->assertArrayNotHasKey('allowlist', $p->network, $p->name);
        }

        $exam = $this->profile('Exam: strict');
        $exam->update(['network' => $exam->network + ['allowlist' => ['templates' => ['cpp-reference']]]]);
        $before = Profile::query()->orderBy('id')->get(['id', 'network'])->toArray();
        app(Bootstrap::class)->run();
        app(Bootstrap::class)->run();
        $this->assertSame($before, Profile::query()->orderBy('id')->get(['id', 'network'])->toArray());
        $this->assertSame(['cpp-reference'], $this->profile('Exam: strict')->allowlistTemplates());
    }

    public function test_agent_policy_does_not_carry_the_allowlist(): void
    {
        Queue::fake();
        $lab = $this->bootLab();
        [$pc, $token, $cert] = $this->enrolledPc();
        $test = $this->profile('Test: AI blocked');
        app(SessionManager::class)->start($lab, $test, 'CS101');
        $policies = app(PolicyService::class);
        // Baseline: the same form without templates (a form save normalizes `collect`, e.g. adds gpu: false).
        $this->actingAs($this->user('admin'))->post(route('profiles.save', $test), $this->form($test, ['allowlist_form' => '1']))
            ->assertSessionHasNoErrors();
        $before = $policies->resolve($pc);

        $this->post(route('profiles.save', $test), $this->form($test->fresh(), ['allowlist_form' => '1',
            'allowlist_templates' => ['python-docs', 'exam-lms-only']]))->assertSessionHasNoErrors();
        $this->assertSame(['exam-lms-only', 'python-docs'], $test->fresh()->allowlistTemplates());

        $after = $policies->resolve($pc);
        // Only the notice (allowlist Step 9: the student is told which templates the PC may reach, by name) and the
        // network lock (Step 8: an allowlist PC is always strict) change; the slugs and the domains never reach the agent.
        $skip = ['notice_text' => true, 'version' => true, 'network_lock' => true];
        $this->assertSame(array_diff_key($before, $skip), array_diff_key($after, $skip));
        $this->assertSame(['observe', 'strict'], [$before['network_lock'], $after['network_lock']]);
        $this->assertSame($before['notice_text'].' '.NoticeText::allowlistSentence(['Exam: LMS only', 'Python documentation']),
            $after['notice_text']);
        $body = $this->withHeaders($this->agentHeaders($token, $cert))->getJson('/api/agent/v1/policy')->assertOk()->json();
        $this->assertSame($after['version'], $body['policy']['version']);
        $json = json_encode($body);
        $this->assertStringNotContainsString('allowlist', $json);
        $this->assertStringNotContainsString('python-docs', $json);
    }

    public function test_template_delete_is_admin_only_refused_while_used_or_builtin_and_audited(): void
    {
        $this->bootLab();
        $admin = $this->user('admin');
        $this->actingAs($admin)->post('/allowlists', ['slug' => 'course-site', 'name' => 'Course site'])->assertRedirect();
        $this->post('/allowlists/course-site/entries', ['value' => 'moodle.example.edu'])->assertRedirect();
        $tpl = AllowlistTemplate::query()->where('slug', 'course-site')->firstOrFail();

        foreach (['assistant', 'instructor'] as $role) {
            $this->actingAs($this->user($role))->delete('/allowlists/course-site')->assertForbidden();
        }
        $this->actingAs($admin);

        // Built-in: refused, the seed import would bring it back.
        $this->from('/allowlists/python-docs')->delete('/allowlists/python-docs')->assertRedirect('/allowlists/python-docs')
            ->assertSessionHasErrors('template');
        $this->assertNotNull(AllowlistTemplate::query()->where('slug', 'python-docs')->first());

        // Used by profiles: refused, naming them.
        foreach (['Test: AI blocked', 'Practice: AI blocked'] as $name) {
            $p = $this->profile($name);
            $this->post(route('profiles.save', $p), $this->form($p, ['allowlist_form' => '1',
                'allowlist_templates' => ['course-site', 'python-docs']]))->assertSessionHasNoErrors();
        }
        $this->get('/allowlists/course-site')->assertOk()->assertSee('Used by: Practice: AI blocked, Test: AI blocked')
            ->assertSee('Delete template');
        $this->get('/allowlists/python-docs')->assertOk()->assertDontSee('Delete template');
        $this->from('/allowlists/course-site')->delete('/allowlists/course-site')
            ->assertSessionHasErrors(['template' => '"Course site" is used by the profiles "Practice: AI blocked", "Test: AI blocked". Untick it there first.']);
        $this->assertNotNull($tpl->fresh());
        $this->assertNull($this->lastAudit('allowlist.template_delete'));

        // Unused: deleted with its domains, audited.
        foreach (['Test: AI blocked', 'Practice: AI blocked'] as $name) {
            $p = $this->profile($name);
            $this->post(route('profiles.save', $p), $this->form($p, ['allowlist_form' => '1', 'allowlist_templates' => ['python-docs']]))
                ->assertSessionHasNoErrors();
        }
        $this->get('/allowlists/course-site')->assertOk()->assertSee('Not used by any profile.');
        $this->delete('/allowlists/course-site')->assertRedirect('/allowlists')->assertSessionHasNoErrors();
        $this->assertNull($tpl->fresh());
        $this->assertSame(0, AllowlistEntry::query()->where('template_id', $tpl->id)->count());
        $this->assertSame(['slug' => 'course-site', 'name' => 'Course site', 'domains' => ['moodle.example.edu']],
            $this->lastAudit('allowlist.template_delete')->details);
        $this->assertSame(['python-docs'], $this->profile('Test: AI blocked')->allowlistTemplates());
    }

    public function test_profiles_page_shows_the_picker_data_and_the_not_enforced_note(): void
    {
        $this->bootLab();
        $test = $this->profile('Test: AI blocked');
        $test->update(['network' => $test->network + ['allowlist' => ['templates' => ['python-docs']]]]);
        $this->actingAs($this->user('admin'))->get('/profiles')->assertOk()
            ->assertSee('Allowlists are not enforced yet', false)
            ->assertSee('name="allowlist_form"', false)
            ->assertSee('allowlist_templates[]', false)
            ->assertSee('Always-on profiles cannot use an allowlist', false)
            ->assertSee('"slug":"python-docs"', false)
            ->assertSee('"allow":["python-docs"]', false);
    }
}
