<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AllowlistEntry;
use App\Models\AllowlistTemplate;
use App\Models\AuditLog;
use App\Services\AllowlistService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsLab;
use Tests\TestCase;

/** Allowlist Step 2 (docs/plan/allowlist.md, F135): template pages, admin only, every change audited. */
class AllowlistUiTest extends TestCase
{
    use BuildsLab, RefreshDatabase;

    private function tpl(string $slug = 'python-docs'): AllowlistTemplate
    {
        return AllowlistTemplate::query()->where('slug', $slug)->firstOrFail();
    }

    private function audit(string $action): ?AuditLog
    {
        return AuditLog::query()->where('action', $action)->latest('id')->first();
    }

    public function test_only_admins_reach_the_pages_and_actions(): void
    {
        $this->bootLab();
        $entry = $this->tpl()->entries()->firstOrFail();
        foreach (['assistant', 'instructor'] as $role) {
            $this->actingAs($this->user($role));
            $this->get('/allowlists')->assertForbidden();
            $this->get('/allowlists/python-docs')->assertForbidden();
            $this->post('/allowlists', ['slug' => 'x', 'name' => 'X'])->assertForbidden();
            $this->post('/allowlists/python-docs', ['name' => 'X'])->assertForbidden();
            $this->post('/allowlists/python-docs/entries', ['value' => 'a.example.org'])->assertForbidden();
            $this->post('/allowlists/python-docs/import', ['text' => 'a.example.org'])->assertForbidden();
            $this->post("/allowlist-entries/{$entry->id}/toggle")->assertForbidden();
            $this->delete("/allowlist-entries/{$entry->id}")->assertForbidden();
        }
        $this->assertSame(1, AllowlistTemplate::query()->where('slug', 'python-docs')->first()->entries()->count());
        $this->assertFalse($this->tpl()->edited);

        $this->actingAs($this->user('admin'));
        $this->get('/allowlists')->assertOk()->assertSee('Python documentation')->assertSee('none (CCC only)')
            ->assertSee('profiles can pick templates');
        $this->get('/allowlists/web-dev-mdn')->assertOk()->assertSee('developer.mozilla.org')->assertSee('mdnplay.dev')
            ->assertSee('data/allowlists/web-dev-mdn.yaml');
        $this->get('/allowlists/no-such-template')->assertNotFound();
        $this->get('/')->assertOk()->assertSee('href="'.route('allowlists.index').'"', false);
    }

    public function test_create_and_rename_a_template(): void
    {
        $this->bootLab();
        $this->actingAs($this->user('admin'));
        $this->post('/allowlists', ['slug' => 'course-site', 'name' => 'Course site', 'description' => 'Moodle'])
            ->assertRedirect('/allowlists/course-site');
        $tpl = $this->tpl('course-site');
        $this->assertFalse($tpl->builtin);
        $this->assertSame(['slug' => 'course-site', 'name' => 'Course site'], $this->audit('allowlist.create')->details);

        $this->post('/allowlists', ['slug' => 'course-site', 'name' => 'Again'])->assertSessionHasErrors('slug');
        $this->post('/allowlists', ['slug' => 'Bad Slug', 'name' => 'X'])->assertSessionHasErrors('slug');
        $this->post('/allowlists', ['slug' => '-x', 'name' => 'X'])->assertSessionHasErrors('slug');
        $this->post('/allowlists', ['slug' => 'ok', 'name' => ''])->assertSessionHasErrors('name');
        $this->assertSame(6, AllowlistTemplate::query()->count());

        $this->post('/allowlists/python-docs', ['name' => 'Python 3 docs', 'description' => '', 'slug' => 'hijack'])->assertRedirect();
        $py = $this->tpl();
        $this->assertSame('Python 3 docs', $py->name);
        $this->assertNull($py->description);
        $this->assertTrue($py->edited);
        $details = $this->audit('allowlist.update')->details;
        $this->assertSame('Python documentation', $details['before']['name']);
        $this->assertSame('Python 3 docs', $details['after']['name']);
        $this->assertNull(AllowlistTemplate::query()->where('slug', 'hijack')->first());
    }

    public function test_add_refuses_ips_paths_and_duplicates_without_side_effects(): void
    {
        $this->bootLab();
        $admin = $this->user('admin');
        $this->actingAs($admin);

        foreach (['10.0.0.1' => 'IP address', 'https://docs.python.org/3/' => 'use "docs.python.org"', 'localhost' => 'not a valid domain',
            'docs.python.org' => 'already in this template'] as $bad => $why) {
            $this->post('/allowlists/python-docs/entries', ['value' => $bad])->assertSessionHasErrors('value');
            $this->assertStringContainsString($why, session('errors')->first('value'), $bad);
        }
        $this->assertSame(['docs.python.org'], $this->tpl()->entries()->pluck('value')->all());
        $this->assertFalse($this->tpl()->edited);
        $this->assertNull($this->audit('allowlist.add'));

        $this->post('/allowlists/python-docs/entries', ['value' => 'https://PEPS.python.org/', 'note' => 'PEP 8'])->assertRedirect();
        $e = $this->tpl()->entries()->where('value', 'peps.python.org')->firstOrFail();
        $this->assertSame(['manual', 'PEP 8', $admin->id], [$e->source, $e->note, $e->created_by]);
        $this->assertTrue($this->tpl()->edited);
        $this->assertSame(['slug' => 'python-docs', 'value' => 'peps.python.org'], $this->audit('allowlist.add')->details);
    }

    public function test_import_adds_good_lines_and_reports_refused_ones(): void
    {
        $this->bootLab();
        $this->actingAs($this->user('admin'));
        $text = "# course list\nwww.example.org\n0.0.0.0 cdn.example.org   # hosts-file line\n10.0.0.1\nexample.org/path\n"
            ."docs.python.org\ntwo words.example.org\n\n*.static.example.org\n";
        $this->post('/allowlists/python-docs/import', ['text' => $text])->assertRedirect()
            ->assertSessionHas('status', '3 added, 1 already listed, 3 refused.');
        $refused = session('refused');
        $this->assertCount(3, $refused);
        $this->assertStringContainsString('line 4: "10.0.0.1" is an IP address', $refused[0]);
        $this->assertStringContainsString('line 5: "example.org/path" has a path', $refused[1]);
        $this->assertStringContainsString('line 7: one domain per line', $refused[2]);
        $this->assertSame(['cdn.example.org', 'docs.python.org', 'static.example.org', 'www.example.org'],
            $this->tpl()->entries()->orderBy('value')->pluck('value')->all());
        $this->assertSame(['import'], $this->tpl()->entries()->where('value', '!=', 'docs.python.org')->distinct()->pluck('source')->all());
        $this->assertTrue($this->tpl()->edited);
        $this->assertSame(['slug' => 'python-docs', 'added' => 3, 'already' => 1, 'refused' => 3], $this->audit('allowlist.import')->details);

        $file = UploadedFile::fake()->createWithContent('list.txt', "files.example.org\n");
        $this->post('/allowlists/java-docs/import', ['file' => $file])->assertRedirect()->assertSessionHas('status', '1 added, 0 already listed, 0 refused.');
        $this->assertTrue($this->tpl('java-docs')->entries()->where('value', 'files.example.org')->exists());
        $this->post('/allowlists/java-docs/import', [])->assertSessionHasErrors(['text', 'file']);
    }

    public function test_toggle_and_delete_are_audited_and_survive_a_seed_import(): void
    {
        $this->bootLab();
        $this->actingAs($this->user('admin'));
        $mdn = fn (string $v) => $this->tpl('web-dev-mdn')->entries()->where('value', $v)->first();

        $this->postJson("/allowlist-entries/{$mdn('mdnplay.dev')->id}/toggle")->assertOk()->assertJson(['ok' => true, 'enabled' => false]);
        $this->assertSame(['slug' => 'web-dev-mdn', 'value' => 'mdnplay.dev', 'enabled' => false], $this->audit('allowlist.toggle')->details);
        $this->delete("/allowlist-entries/{$mdn('developer.mozilla.org')->id}")->assertRedirect();
        $this->assertSame(['slug' => 'web-dev-mdn', 'value' => 'developer.mozilla.org'], $this->audit('allowlist.delete')->details);
        $this->assertTrue($this->tpl('web-dev-mdn')->edited);

        app(AllowlistService::class)->importSeed();
        $this->assertNull($mdn('developer.mozilla.org'));
        $this->assertFalse($mdn('mdnplay.dev')->enabled);
        $this->delete('/allowlist-entries/999999')->assertNotFound();
    }

    public function test_a_template_holds_at_most_max_entries(): void
    {
        $this->bootLab();
        $this->actingAs($this->user('admin'));
        $tpl = $this->tpl('exam-lms-only');
        $rows = array_map(fn ($i) => ['template_id' => $tpl->id, 'value' => "d$i.example.org", 'kind' => 'domain', 'enabled' => true,
            'source' => 'manual', 'created_at' => now(), 'updated_at' => now()], range(1, AllowlistService::MAX_ENTRIES));
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('allowlist_entries')->insert($chunk);
        }
        $this->post('/allowlists/exam-lms-only/entries', ['value' => 'one-more.example.org'])->assertSessionHasErrors('value');
        $this->assertStringContainsString('the most one template can hold', session('errors')->first('value'));
        $this->post('/allowlists/exam-lms-only/import', ['text' => "d1.example.org\none-more.example.org"])
            ->assertSessionHas('status', '0 added, 1 already listed, 1 refused.');
        $this->assertSame(AllowlistService::MAX_ENTRIES, AllowlistEntry::query()->where('template_id', $tpl->id)->count());
    }

    public function test_staff_text_is_escaped(): void
    {
        $this->bootLab();
        $this->actingAs($this->user('admin'));
        $this->post('/allowlists', ['slug' => 'xss', 'name' => '<img src=x onerror=alert(1)>', 'description' => '"><script>x</script>'])->assertRedirect();
        foreach (['/allowlists', '/allowlists/xss'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('<img src=x', $html, $url);
            $this->assertStringNotContainsString('<script>x</script>', $html, $url);
            $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html, $url);
        }
    }
}
