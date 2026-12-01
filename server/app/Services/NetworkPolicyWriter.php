<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AllowlistEntry;
use App\Models\BlocklistEntry;
use App\Models\Pc;
use App\Models\Profile;
use App\Models\Setting;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;

/**
 * Writes the network policy state document consumed by the DNS / nftables / proxy sidecars
 * (proxy/xg_netpolicy). Called whenever sessions, modes, overrides, isolation, blocklists or allowlist templates change.
 */
class NetworkPolicyWriter
{
    public function __construct(private readonly PolicyService $policies) {}

    public function build(): array
    {
        $groups = ['test' => [], 'block_ai' => [], 'isolated' => [], 'exempt' => []];
        $groupCats = ['test' => [], 'block_ai' => []];
        $udm14Clients = [];
        $sessionClients = [];   // every PC in a running session, whatever its profile blocks (proxy Step 27, I-PROXY-10)
        $allowPcs = [];         // pc id => [ip, profile, block categories]: session PCs on an allowlist (F135)
        $allowBlocks = false;
        $udm14 = true;
        $pcs = Pc::query()->active()->whereNotNull('ip')->get();
        $effective = $this->policies->effectiveMany($pcs->reject(fn ($pc) => $pc->isolated));   // fixed query count (S-24)
        foreach ($pcs as $pc) {
            if ($pc->isolated) {
                $groups['isolated'][] = $pc->ip;

                continue;
            }
            ['profile' => $profile, 'session' => $session, 'override' => $override] = $effective[$pc->id];
            $net = $profile->network ?? [];
            $cats = array_values($net['block_categories'] ?? []);
            if ((bool) ($net['google_udm14'] ?? false)) {
                $udm14Clients[] = $pc->ip;
            }
            if (! $session) {
                continue;
            }
            $sessionClients[] = $pc->ip;
            // F135: a Test / Practice profile (also a per-PC override) that picks templates puts the PC in the
            // allowlist group, never in test / block_ai; checked before `exempt`, since an allowlist restricts
            if ($profile->picksAllowlist()) {
                $allowPcs[$pc->id] = [$pc->ip, $profile, $cats];
                if ($cats) {
                    $allowBlocks = true;                                  // blocks like a test / block_ai PC
                    $udm14 = $udm14 && ($net['google_udm14'] ?? true);
                }

                continue;
            }
            if ($override && ! $cats) {
                $groups['exempt'][] = $pc->ip;          // accommodation: profile without blocking

                continue;
            }
            if (! $cats) {
                continue;
            }
            $group = ($net['strict_egress'] ?? false) || $profile->mode === 'test' ? 'test' : 'block_ai';
            $groups[$group][] = $pc->ip;
            $groupCats[$group] = array_values(array_unique(array_merge($groupCats[$group], $cats)));
            $udm14 = $udm14 && ($net['google_udm14'] ?? true);
        }
        $udm14Clients = array_values(array_unique($udm14Clients));
        $forceUdm14 = ! empty($udm14Clients) || (($groups['test'] !== [] || $groups['block_ai'] !== [] || $allowBlocks) && $udm14);
        $allow = $allowPcs === [] ? null : $this->allowlists($allowPcs, $groups);
        if ($allow) {
            $groups['allowlist'] = $allow['ips'];
            $groupCats['allowlist'] = $allow['categories'];
        }

        $categories = [];
        $paths = [];
        $ips = [];
        foreach (BlocklistEntry::query()->where('enabled', true)->get(['category', 'value', 'kind']) as $e) {
            match ($e->kind) {
                'path' => $paths[$e->category][] = $e->value,
                'ip' => $ips[] = $e->value,
                default => $categories[$e->category][] = $e->value,
            };
        }
        $version = (int) Setting::get('net_state_version', 0) + 1;
        $logUrls = PrivacySettings::logUrls();

        $state = [
            'version' => $version,
            'generated_at' => now()->toIso8601String(),
            'network_mode' => Setting::get('network_mode'),
            'ccc_ip' => Setting::get('ccc_ip'),
            'lab_subnet' => Setting::get('lab_subnet'),
            'lan_if' => config('xephyguard.lan_if'),
            'wan_if' => config('xephyguard.wan_if'),
            'proxy_port' => config('xephyguard.proxy_port'),
            'agent_port' => config('xephyguard.agent_port'),
            'groups' => array_map(fn ($l) => array_values(array_unique($l)), $groups),
            'categories' => $categories,
            'path_rules' => $paths,
            'group_categories' => $groupCats,
            'always_block' => ['doh'],
            'doh_ips' => array_values(array_unique($ips)),
            'google' => [
                'force_udm14' => $forceUdm14,
                'udm14_clients' => $udm14Clients,
                'hide_selectors' => NetworkSeed::get('google_hide_selectors'),   // data/network/proxy.yaml (S-53)
                // AI-endpoint signatures from data/network/proxy.yaml, not settings (proxy Step 14, I-PROXY-21)
                'search_hosts' => NetworkSeed::defaults('google_search_hosts'),
                'ai_paths' => NetworkSeed::defaults('google_ai_paths'),
                'css_hosts' => NetworkSeed::defaults('search_css_hosts'),
            ],
            'inspect_hosts' => NetworkSeed::get('inspect_hosts'),
            // "port/proto" strings block_ai PCs may not reach through the gateway, from data/ (proxy Step 18, I-PROXY-18)
            'vpn_ports' => NetworkSeed::defaults('vpn_ports'),
            // the proxy records `observed` AI/IDE events only for these PCs (and only with log_urls on); isolated PCs are not listed
            'session_clients' => array_values(array_unique($sessionClients)),
            'log_urls' => $logUrls,
            // the admin's raw-event retention, so the proxy's spill file never outlives the CCC's purge (S-64)
            'retention_days_raw' => max(7, min(1095, (int) Setting::get('retention_days_raw', config('xephyguard.retention_days_raw')))),
            // no events_token: the proxy reads env XG_INTERNAL_TOKEN (proxy Step 13, I-PROXY-13; S-60)
            'events_url' => rtrim(config('xephyguard.internal_url'), '/').'/api/internal/net-events',
        ];
        if ($allow) {
            // F135 contract (docs/plan/allowlist.md): written only while an allowlist PC exists, so a lab without one
            // gets today's document unchanged (missing fields = no allowlist for the proxy)
            $state['allowlists'] = $allow['lists'];
            $state['allowlist_clients'] = $allow['clients'];
            // known OS / browser service hosts whose refusals the proxy counts instead of logging (Step 10, owner
            // 2026-12-01); data/network/proxy.yaml `allowlist_quiet_hosts`, not a setting
            $state['allowlist_quiet'] = NetworkSeed::defaults('allowlist_quiet_hosts');
        }

        return $state;
    }

    /**
     * The allowlist part of the state document (F135, docs/plan/allowlist.md "State-document contract"). One key
     * `p<profile id>` per effective profile: the union of the enabled entries of its templates, normalized, sorted and
     * de-duplicated. A template that is gone or has no enabled entry adds nothing, so a profile left with none gives
     * [] = CCC only (fail closed), never "no allowlist". `categories` = the block categories of those profiles
     * (decision 2: the blocklist wins; `always_block` applies to every group already). Group precedence as proxy
     * State._disjoint (exempt, isolated, allowlist, test, block_ai): an IP already exempt or isolated is left out, an
     * allowlist IP is taken out of test / block_ai, an IP shared by two PCs keeps the lower PC id's key.
     * One query for all templates, whatever the number of PCs.
     *
     * @param  array<int, array{0: string, 1: Profile, 2: list<string>}>  $allowPcs  keyed by PC id
     * @param  array<string, list<string>>  $groups  test / block_ai lose the allowlist IPs
     * @return array{ips: list<string>, lists: array<string, list<string>>, clients: array<string, list<string>>, categories: list<string>}|null
     */
    private function allowlists(array $allowPcs, array &$groups): ?array
    {
        ksort($allowPcs);
        $slugs = [];
        foreach ($allowPcs as [, $profile]) {
            $slugs = array_merge($slugs, $profile->allowlistTemplates());
        }
        $domains = [];   // slug => [domain, ...]
        foreach (AllowlistEntry::query()->join('allowlist_templates', 'allowlist_templates.id', '=', 'allowlist_entries.template_id')
            ->whereIn('allowlist_templates.slug', array_values(array_unique($slugs)))->where('allowlist_entries.enabled', true)
            ->get(['allowlist_templates.slug as slug', 'allowlist_entries.value as value']) as $e) {
            try {
                $domains[$e->slug][] = AllowlistService::normalize((string) $e->value);
            } catch (InvalidArgumentException $ex) {
                Log::warning("allowlist {$e->slug}: skipping a stored entry: {$ex->getMessage()}");
            }
        }
        $taken = array_fill_keys(array_merge($groups['exempt'], $groups['isolated']), true);
        $ips = [];
        $lists = [];
        $clients = [];
        $cats = [];
        foreach ($allowPcs as [$ip, $profile, $pcCats]) {
            if (isset($taken[$ip])) {
                continue;
            }
            $taken[$ip] = true;
            $key = 'p'.$profile->id;
            if (! isset($lists[$key])) {
                $set = [];
                foreach ($profile->allowlistTemplates() as $slug) {
                    $set = array_merge($set, $domains[$slug] ?? []);
                }
                $set = array_values(array_unique($set));
                sort($set, SORT_STRING);
                $lists[$key] = $set;
            }
            $ips[] = $ip;
            $clients[$key][] = $ip;
            $cats = array_values(array_unique(array_merge($cats, $pcCats)));
        }
        if ($ips === []) {
            return null;
        }
        foreach (['test', 'block_ai'] as $g) {
            $groups[$g] = array_values(array_diff($groups[$g], $ips));
        }
        ksort($lists, SORT_NATURAL);
        ksort($clients, SORT_NATURAL);

        return ['ips' => $ips, 'lists' => $lists, 'clients' => $clients, 'categories' => $cats];
    }

    /**
     * Atomic write, mode 0640: no secret in it since S-60 (the proxy's token comes from env), but lab IPs and
     * policy stay readable only by the owner (app) and its group; the sidecars read it as root. A unique temp file in the same directory, then rename (S-24, I-SERVER-17).
     */
    public function write(): array
    {
        $state = $this->build();
        $path = (string) config('xephyguard.net_state_path');
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new RuntimeException("cannot create $dir");
        }
        $tmp = tempnam($dir, '.state-');   // created 0600, unpredictable name
        if ($tmp === false) {
            throw new RuntimeException("cannot create a temp file in $dir");
        }
        try {
            $json = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (! chmod($tmp, 0640) || file_put_contents($tmp, $json) !== strlen($json) || ! rename($tmp, $path)) {
                throw new RuntimeException("cannot write $path");
            }
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
        Setting::put('net_state_version', $state['version']);

        return $state;
    }
}
