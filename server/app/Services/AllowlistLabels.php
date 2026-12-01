<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AllowlistEntry;
use App\Models\AllowlistTemplate;
use App\Models\LabSession;
use App\Models\Profile;

/**
 * Which allowlist templates a running session uses (F135, allowlist Step 9), for staff (sessions page, lab map) and
 * students (notice). A PC is on an allowlist by the same test the state document, the network lock and the PAC use:
 * Profile::picksAllowlist() of its effective profile (the per-PC override, else the session profile).
 */
final class AllowlistLabels
{
    /** /notice lists a template's domains up to this many; a longer template is shown with its count only. */
    public const NOTICE_MAX_DOMAINS = 40;

    /**
     * `session`: label of the session profile (null = not an allowlist profile); `pcs`: pc_id => label of every
     * session PC on an allowlist; `overrides`: pc_id => label (null = no allowlist) of every PC with an override.
     *
     * @return array{session: ?string, pcs: array<int, string>, overrides: array<int, ?string>}
     */
    public static function forSession(?LabSession $session): array
    {
        if (! $session) {
            return ['session' => null, 'pcs' => [], 'overrides' => []];
        }
        $session->loadMissing(['profile', 'sessionPcs.overrideProfile']);
        $names = self::names([$session->profile, ...$session->sessionPcs->pluck('overrideProfile')->all()]);
        $pcs = [];
        $overrides = [];
        foreach ($session->sessionPcs as $sp) {
            $own = self::label($sp->overrideProfile ?? $session->profile, $names);
            if ($own !== null) {
                $pcs[$sp->pc_id] = $own;
            }
            if ($sp->override_profile_id && $sp->overrideProfile) {
                $overrides[$sp->pc_id] = $own;
            }
        }

        return ['session' => self::label($session->profile, $names), 'pcs' => $pcs, 'overrides' => $overrides];
    }

    /**
     * Template names a profile picks, in its order; a slug without a template (fail closed: CCC only) is shown as
     * the slug. Empty when the profile is not an allowlist profile.
     *
     * @param  array<string, string>|null  $names  slug => name (looked up when null)
     * @return list<string>
     */
    public static function templateNames(?Profile $profile, ?array $names = null): array
    {
        if (! $profile || ! $profile->picksAllowlist()) {
            return [];
        }
        $names ??= self::names([$profile]);

        return array_map(fn (string $slug) => $names[$slug] ?? $slug, $profile->allowlistTemplates());
    }

    /** "Python documentation, C++ reference", or null when the profile is not an allowlist profile. */
    public static function label(?Profile $profile, ?array $names = null): ?string
    {
        $list = self::templateNames($profile, $names);

        return $list === [] ? null : implode(', ', $list);
    }

    /**
     * The templates of the running session's allowlist PCs (session profile and overrides) for the student notice:
     * name, enabled domains (sorted; empty when there are more than NOTICE_MAX_DOMAINS) and their count.
     *
     * @return list<array{name: string, domains: list<string>, count: int}>
     */
    public static function forNotice(?LabSession $session): array
    {
        if (! $session) {
            return [];
        }
        $session->loadMissing(['profile', 'sessionPcs.overrideProfile']);
        $used = [];
        foreach ([$session->profile, ...$session->sessionPcs->pluck('overrideProfile')->all()] as $p) {
            if ($p && $p->picksAllowlist()) {
                foreach ($p->allowlistTemplates() as $slug) {
                    $used[$slug] = true;
                }
            }
        }
        if ($used === []) {
            return [];
        }
        $templates = AllowlistTemplate::query()->whereIn('slug', array_keys($used))->get(['id', 'slug', 'name'])->keyBy('slug');
        $domains = AllowlistEntry::query()->whereIn('template_id', $templates->pluck('id'))->where('enabled', true)
            ->orderBy('value')->get(['template_id', 'value'])->groupBy('template_id');
        $out = [];
        foreach (array_keys($used) as $slug) {
            $t = $templates[$slug] ?? null;
            $list = $t ? $domains->get($t->id, collect())->pluck('value')->map(fn ($v) => (string) $v)->all() : [];
            $out[] = ['name' => $t?->name ?? $slug, 'domains' => count($list) <= self::NOTICE_MAX_DOMAINS ? $list : [],
                'count' => count($list)];
        }

        return $out;
    }

    /**
     * @param  array<int, Profile|null>  $profiles
     * @return array<string, string> slug => name
     */
    private static function names(array $profiles): array
    {
        $slugs = [];
        foreach ($profiles as $p) {
            if ($p && $p->picksAllowlist()) {
                $slugs = array_merge($slugs, $p->allowlistTemplates());
            }
        }

        return $slugs === [] ? [] : AllowlistTemplate::query()->whereIn('slug', array_values(array_unique($slugs)))
            ->pluck('name', 'slug')->all();
    }
}
