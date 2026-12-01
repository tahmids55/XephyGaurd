<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AllowlistEntry;
use App\Models\AllowlistTemplate;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Allowlist templates (docs/plan/allowlist.md, DECISIONS #40): named sets of allowed domains, seeded from
 * data/allowlists/*.yaml. Only stores them; nothing enforces them yet (later plan steps).
 */
class AllowlistService
{
    public const SLUG = '/^[a-z0-9][a-z0-9-]{0,47}$/';

    /**
     * One allowlist entry as a domain (lower case, no scheme, port, trailing dot or leading "*.";
     * subdomains always match, so "*.example.com" and "example.com" are the same entry).
     * Same parser as the blocklist (BlocklistService::normalize). IPs and host/path rules are refused in v1.
     *
     * @throws InvalidArgumentException with the reason, for staff and for the seed import log
     */
    public static function normalize(string $entry): string
    {
        $e = trim($entry);
        if ($e === '' || str_starts_with($e, '#')) {
            throw new InvalidArgumentException('empty entry');
        }
        $ipReason = "\"$e\" is an IP address: allowlists take domain names only for now";
        $host = preg_replace('#^[a-z]+://#i', '', $e);
        if (str_starts_with($host, '[')) {
            throw new InvalidArgumentException($ipReason);       // bracketed IPv6, maybe with a port
        }
        $norm = BlocklistService::normalize($e);
        if ($norm === null) {
            throw new InvalidArgumentException("\"$e\" is not a valid domain name");
        }
        if ($norm['kind'] === 'ip' || filter_var($norm['value'], FILTER_VALIDATE_IP)) {
            throw new InvalidArgumentException($ipReason);       // the second test catches "10.0.0.1:80"
        }
        if ($norm['kind'] === 'path') {
            $site = explode('/', $norm['value'], 2)[0];
            throw new InvalidArgumentException("\"$e\" has a path: path rules are not supported yet, use \"$site\" to allow the whole site");
        }
        if (strlen($norm['value']) > 253) {
            throw new InvalidArgumentException("\"$e\" is longer than a domain name can be");
        }

        return $norm['value'];
    }

    /**
     * Imports data/allowlists/*.yaml. Idempotent. A new slug becomes a builtin template with its domains.
     * An existing builtin template that staff have not edited follows the file (name, description, seed
     * domains added and removed). An edited template, or a staff-made one with the same slug, is never touched.
     * A template whose file is gone stays in the database.
     *
     * @return array{templates: int, entries: int, removed: int, skipped: list<string>}
     */
    public function importSeed(?string $dir = null): array
    {
        $dir ??= config('xephyguard.data_dir').'/allowlists';
        $out = ['templates' => 0, 'entries' => 0, 'removed' => 0, 'skipped' => []];
        foreach (glob("$dir/*.yaml") ?: [] as $path) {
            $file = basename($path);
            try {
                $seed = self::parseSeed($path, $out['skipped']);
            } catch (InvalidArgumentException $e) {
                $out['skipped'][] = "$file: ".$e->getMessage();

                continue;
            }
            DB::transaction(function () use ($seed, &$out) {
                $tpl = AllowlistTemplate::query()->where('slug', $seed['slug'])->first();
                if ($tpl && (! $tpl->builtin || $tpl->edited)) {
                    return;
                }
                if (! $tpl) {
                    $tpl = AllowlistTemplate::query()->create(['slug' => $seed['slug'], 'name' => $seed['name'],
                        'description' => $seed['description'], 'builtin' => true, 'edited' => false]);
                    $out['templates']++;
                } else {
                    $tpl->update(['name' => $seed['name'], 'description' => $seed['description']]);
                }
                foreach ($seed['domains'] as $d) {
                    $entry = AllowlistEntry::query()->firstOrCreate(['template_id' => $tpl->id, 'value' => $d],
                        ['kind' => 'domain', 'enabled' => true, 'source' => 'seed']);
                    $out['entries'] += $entry->wasRecentlyCreated ? 1 : 0;
                }
                $out['removed'] += AllowlistEntry::query()->where('template_id', $tpl->id)->where('source', 'seed')
                    ->whereNotIn('value', $seed['domains'])->delete();
            });
        }

        return $out;
    }

    /**
     * Reads and checks one seed file. A file that is not a usable template throws; a bad domain is
     * left out and reported in $skipped.
     *
     * @param  list<string>  $skipped
     * @return array{slug: string, name: string, description: ?string, domains: list<string>}
     */
    public static function parseSeed(string $path, array &$skipped = []): array
    {
        $file = basename($path);
        try {
            $doc = Yaml::parseFile($path);
        } catch (ParseException $e) {
            throw new InvalidArgumentException('not valid YAML: '.$e->getMessage());
        }
        if (! is_array($doc)) {
            throw new InvalidArgumentException('not a YAML mapping');
        }
        $slug = $doc['slug'] ?? null;
        if (! is_string($slug) || ! preg_match(self::SLUG, $slug) || "$slug.yaml" !== $file) {
            throw new InvalidArgumentException('slug must be lower case a-z, 0-9 and "-" (at most 48) and match the file name');
        }
        $name = $doc['name'] ?? null;
        if (! is_string($name) || trim($name) === '' || mb_strlen($name) > 96) {
            throw new InvalidArgumentException('name must be a text of 1 to 96 characters');
        }
        $description = $doc['description'] ?? null;
        if ($description !== null && ! is_string($description)) {
            throw new InvalidArgumentException('description must be a text');
        }
        if (! array_key_exists('domains', $doc) || ! is_array($doc['domains']) || ! array_is_list($doc['domains'])) {
            throw new InvalidArgumentException('domains must be a list (it may be empty)');
        }
        $domains = [];
        foreach ($doc['domains'] as $raw) {
            try {
                $domains[] = self::normalize(is_string($raw) ? $raw : '');
            } catch (InvalidArgumentException $e) {
                $skipped[] = "$file: ".(is_string($raw) ? $e->getMessage() : 'a domain that is not a text');
            }
        }

        return ['slug' => $slug, 'name' => trim($name), 'description' => $description !== null ? trim($description) : null,
            'domains' => array_values(array_unique($domains))];
    }

    /** Staff add a domain. Marks the template edited, so the seed import no longer changes it. */
    public function addEntry(AllowlistTemplate $tpl, string $raw, ?int $userId = null, string $source = 'manual', ?string $note = null): AllowlistEntry
    {
        if (! in_array($source, AllowlistEntry::SOURCES, true)) {
            throw new InvalidArgumentException("unknown source \"$source\"");
        }
        $value = self::normalize($raw);

        return DB::transaction(function () use ($tpl, $value, $userId, $source, $note) {
            $tpl->update(['edited' => true]);

            return AllowlistEntry::query()->firstOrCreate(['template_id' => $tpl->id, 'value' => $value],
                ['kind' => 'domain', 'enabled' => true, 'source' => $source, 'note' => $note, 'created_by' => $userId]);
        });
    }

    /** Staff switch a domain on or off. Marks the template edited. */
    public function setEnabled(AllowlistEntry $entry, bool $enabled): void
    {
        DB::transaction(function () use ($entry, $enabled) {
            $entry->update(['enabled' => $enabled]);
            $entry->template()->update(['edited' => true]);
        });
    }

    /** Staff remove a domain. Marks the template edited, so a seed domain removed here stays removed. */
    public function removeEntry(AllowlistEntry $entry): void
    {
        DB::transaction(function () use ($entry) {
            $entry->template()->update(['edited' => true]);
            $entry->delete();
        });
    }
}
