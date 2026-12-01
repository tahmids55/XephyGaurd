<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AllowlistEntry;
use App\Models\AllowlistTemplate;
use App\Services\AllowlistService;
use App\Services\BlocklistService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\Yaml\Yaml;
use Tests\Concerns\BuildsLab;
use Tests\TestCase;

/** Allowlist Step 1 (docs/plan/allowlist.md): seed templates, seed import, entry normalization. */
class AllowlistTest extends TestCase
{
    use BuildsLab, RefreshDatabase;

    private const SEED_SLUGS = ['cpp-reference', 'exam-lms-only', 'java-docs', 'python-docs', 'web-dev-mdn'];

    private function dataDir(): string
    {
        return base_path('../data/allowlists');
    }

    private function seedDir(array $files): string
    {
        $dir = sys_get_temp_dir().'/xg-allow-'.Str::random(8);
        mkdir($dir);
        foreach ($files as $slug => $yaml) {
            file_put_contents("$dir/$slug.yaml", $yaml);
        }

        return $dir;
    }

    private static function tpl(string $slug, array $domains, string $name = 'Docs'): string
    {
        return "slug: $slug\nname: $name\ndescription: Some docs.\ndomains:".($domains ? '' : ' []')."\n"
            .implode('', array_map(fn ($d) => "  - $d\n", $domains));
    }

    private function domains(string $slug): array
    {
        return AllowlistEntry::query()->whereHas('template', fn ($q) => $q->where('slug', $slug))
            ->orderBy('value')->pluck('value')->all();
    }

    // --- shipped YAML files ---------------------------------------------------------------------

    public function test_shipped_templates_are_valid_and_canonical(): void
    {
        $files = glob($this->dataDir().'/*.yaml');
        $this->assertSame(self::SEED_SLUGS, array_map(fn ($f) => basename($f, '.yaml'), $files));
        foreach ($files as $path) {
            $skipped = [];
            $seed = AllowlistService::parseSeed($path, $skipped);
            $this->assertSame([], $skipped, basename($path));
            $raw = Yaml::parseFile($path)['domains'];
            $this->assertSame($raw, $seed['domains'], basename($path).': domains must be written normalized and without duplicates');
            $this->assertNotSame('', (string) $seed['description'], basename($path));
        }
        $this->assertSame([], AllowlistService::parseSeed($this->dataDir().'/exam-lms-only.yaml')['domains']);
    }

    public function test_shipped_templates_allow_nothing_the_shipped_blocklists_block(): void
    {
        $blocked = [];
        foreach (glob(base_path('../data/blocklists').'/*.txt') as $f) {
            foreach (preg_split('/\R/', file_get_contents($f)) as $line) {
                $n = BlocklistService::normalize(trim(explode('#', $line, 2)[0]));
                if ($n && $n['kind'] === 'domain') {
                    $blocked[] = $n['value'];
                }
            }
        }
        foreach (glob($this->dataDir().'/*.yaml') as $path) {
            foreach (AllowlistService::parseSeed($path)['domains'] as $d) {
                foreach ($blocked as $b) {
                    $this->assertFalse($d === $b || str_ends_with($d, ".$b"), basename($path).": $d is blocked by $b");
                }
            }
        }
    }

    // --- normalization ----------------------------------------------------------------------------

    public function test_normalize_accepts_domains_in_the_usual_spellings(): void
    {
        $cases = [
            'docs.python.org' => 'docs.python.org',
            '  Docs.Python.ORG  ' => 'docs.python.org',
            '*.cppreference.com' => 'cppreference.com',
            'https://developer.mozilla.org' => 'developer.mozilla.org',
            'https://developer.mozilla.org/' => 'developer.mozilla.org',
            'http://docs.oracle.com:443' => 'docs.oracle.com',
            'mdnplay.dev:8443' => 'mdnplay.dev',
            'example.org.' => 'example.org',
        ];
        foreach ($cases as $in => $want) {
            $this->assertSame($want, AllowlistService::normalize($in), $in);
        }
    }

    public function test_normalize_refuses_ips_paths_and_junk_with_a_reason(): void
    {
        $cases = [
            '' => 'empty entry',
            '# comment' => 'empty entry',
            '10.0.0.5' => 'IP address',
            '10.0.0.0/8' => 'IP address',
            '10.0.0.10:80' => 'IP address',
            'https://192.168.1.1/' => 'IP address',
            '2001:db8::1' => 'IP address',
            '[2001:db8::1]:443' => 'IP address',
            'https://docs.python.org/3/' => 'use "docs.python.org"',
            'developer.mozilla.org/en-US/docs' => 'path rules are not supported',
            'localhost' => 'not a valid domain',
            'exa mple.com' => 'not a valid domain',
            '*.*.example.com' => 'not a valid domain',
            'foo.*.example.com' => 'not a valid domain',
        ];
        foreach ($cases as $in => $why) {
            try {
                AllowlistService::normalize($in);
                $this->fail("accepted \"$in\"");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($why, $e->getMessage(), $in);
            }
        }
    }

    // --- seed import ------------------------------------------------------------------------------

    public function test_bootstrap_imports_the_shipped_templates_once(): void
    {
        $this->bootLab();
        $this->assertSame(self::SEED_SLUGS, AllowlistTemplate::query()->orderBy('slug')->pluck('slug')->all());
        $this->assertTrue(AllowlistTemplate::query()->where('builtin', false)->doesntExist());
        $this->assertSame(['developer.mozilla.org', 'mdnplay.dev'], $this->domains('web-dev-mdn'));
        $this->assertSame([], $this->domains('exam-lms-only'));
        $count = AllowlistEntry::query()->count();
        $stamp = AllowlistEntry::query()->max('updated_at');

        $again = app(AllowlistService::class)->importSeed();
        $this->assertSame(['templates' => 0, 'entries' => 0, 'removed' => 0, 'skipped' => []], $again);
        $this->assertSame($count, AllowlistEntry::query()->count());
        $this->assertSame($stamp, AllowlistEntry::query()->max('updated_at'));
        $this->assertSame(5, AllowlistTemplate::query()->count());
    }

    public function test_unedited_seed_templates_follow_the_files(): void
    {
        $svc = app(AllowlistService::class);
        $v1 = $this->seedDir(['docs' => self::tpl('docs', ['a.example.org', 'b.example.org'])]);
        $this->assertSame(['templates' => 1, 'entries' => 2, 'removed' => 0, 'skipped' => []], $svc->importSeed($v1));

        $v2 = $this->seedDir(['docs' => self::tpl('docs', ['b.example.org', 'c.example.org'], 'Docs v2')]);
        $this->assertSame(['templates' => 0, 'entries' => 1, 'removed' => 1, 'skipped' => []], $svc->importSeed($v2));
        $this->assertSame(['b.example.org', 'c.example.org'], $this->domains('docs'));
        $this->assertSame('Docs v2', AllowlistTemplate::query()->where('slug', 'docs')->value('name'));
    }

    public function test_seed_import_never_overwrites_staff_edits(): void
    {
        $svc = app(AllowlistService::class);
        $svc->importSeed($this->seedDir([
            'added' => self::tpl('added', ['a.example.org']),
            'toggled' => self::tpl('toggled', ['a.example.org', 'b.example.org']),
            'removed' => self::tpl('removed', ['a.example.org', 'b.example.org']),
        ]));
        $tpl = fn (string $slug) => AllowlistTemplate::query()->where('slug', $slug)->firstOrFail();
        $entry = fn (string $slug, string $v) => $tpl($slug)->entries()->where('value', $v)->firstOrFail();

        $this->assertSame('manual', $svc->addEntry($tpl('added'), 'https://staff.example.org/', null)->source);
        $svc->setEnabled($entry('toggled', 'b.example.org'), false);
        $svc->removeEntry($entry('removed', 'b.example.org'));
        $tpl('added')->update(['name' => 'Renamed by staff']);
        // a staff-made template that happens to use a slug the seed later ships
        AllowlistTemplate::query()->create(['slug' => 'mine', 'name' => 'Mine', 'builtin' => false]);

        $next = $this->seedDir([
            'added' => self::tpl('added', ['z.example.org']),
            'toggled' => self::tpl('toggled', ['a.example.org', 'b.example.org', 'z.example.org']),
            'removed' => self::tpl('removed', ['a.example.org', 'b.example.org']),
            'mine' => self::tpl('mine', ['z.example.org']),
        ]);
        $this->assertSame(['templates' => 0, 'entries' => 0, 'removed' => 0, 'skipped' => []], $svc->importSeed($next));

        $this->assertSame(['a.example.org', 'staff.example.org'], $this->domains('added'));
        $this->assertSame('Renamed by staff', $tpl('added')->name);
        $this->assertSame(['a.example.org', 'b.example.org'], $this->domains('toggled'));
        $this->assertFalse($entry('toggled', 'b.example.org')->enabled);
        $this->assertSame(['a.example.org'], $this->domains('removed'));
        $this->assertSame([], $this->domains('mine'));
        foreach (['added', 'toggled', 'removed'] as $slug) {
            $this->assertTrue($tpl($slug)->edited, $slug);
        }
    }

    public function test_staff_cannot_add_an_ip_or_a_path(): void
    {
        $svc = app(AllowlistService::class);
        $tpl = AllowlistTemplate::query()->create(['slug' => 'x', 'name' => 'X']);
        foreach (['10.0.0.1', 'docs.python.org/3'] as $bad) {
            try {
                $svc->addEntry($tpl, $bad);
                $this->fail("accepted $bad");
            } catch (InvalidArgumentException) {
            }
        }
        $this->assertSame(0, $tpl->entries()->count());
        $this->assertFalse($tpl->fresh()->edited);
    }

    public function test_bad_seed_files_and_entries_are_skipped_with_a_reason(): void
    {
        $dir = $this->seedDir([
            'good' => self::tpl('good', ['ok.example.org', '10.0.0.1', 'ok.example.org/path', '"*.OK.example.org"']),
            'wrong-name' => self::tpl('other', ['a.example.org']),
            'no-domains' => "slug: no-domains\nname: X\n",
            'broken' => "slug: [unclosed\n",
        ]);
        $out = app(AllowlistService::class)->importSeed($dir);

        $this->assertSame(['good'], AllowlistTemplate::query()->pluck('slug')->all());
        $this->assertSame(['ok.example.org'], $this->domains('good'));
        $this->assertSame(1, $out['templates']);
        $this->assertSame(1, $out['entries']);
        $why = implode("\n", $out['skipped']);
        $this->assertStringContainsString('good.yaml: "10.0.0.1" is an IP address', $why);
        $this->assertStringContainsString('good.yaml: "ok.example.org/path" has a path', $why);
        $this->assertStringContainsString('wrong-name.yaml: slug must', $why);
        $this->assertStringContainsString('no-domains.yaml: domains must be a list', $why);
        $this->assertStringContainsString('broken.yaml: not valid YAML', $why);
    }

    public function test_deleting_a_template_deletes_its_entries(): void
    {
        app(AllowlistService::class)->importSeed($this->seedDir(['docs' => self::tpl('docs', ['a.example.org'])]));
        AllowlistTemplate::query()->where('slug', 'docs')->delete();
        $this->assertSame(0, AllowlistEntry::query()->count());
    }
}
