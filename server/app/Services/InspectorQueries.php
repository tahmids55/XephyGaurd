<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Alert;
use App\Models\Event;
use App\Models\EvidenceCapture;
use App\Models\KeyStat;
use App\Models\LabSession;
use App\Models\NetEvent;
use App\Models\PasteEvent;
use App\Models\Pc;
use App\Models\SessionPc;
use App\Models\Setting;
use App\Models\Student;
use App\Support\LabTime;
use Illuminate\Support\Carbon;

/** Inspector (PC detail drawer) data: timeline, processes, network log, key-rate chart, paste log. */
class InspectorQueries
{
    /** $session = the lab's active session (or null); $withEvidence = caller may see evidence (instructor+). */
    public function forPc(Pc $pc, ?LabSession $session, bool $withEvidence): array
    {
        $since = $session?->started_at ?? now()->subHours(24);
        $tz = LabTime::zone();   // shown times are lab-local (stored in UTC)
        // Idle extension rule hits (an installed AI extension nobody is using) stay out of the timeline and AI traffic.
        $idleExtension = fn ($e) => $e->type === 'rule_hit' && (
            ($e->data['category'] ?? '') === 'extension'
            && empty($e->data['context']['activity'] ?? '')
            && ($e->data['mode'] ?? '') !== 'test'
        );
        // command_result: screen view acks a screen_lease every few seconds, which buried the timeline.
        $events = Event::query()->where('pc_id', $pc->id)->where('occurred_at', '>=', $since)
            ->whereNotIn('type', ['key_stats', 'heartbeat', 'process_snapshot', 'extension_scan', 'artifact_scan', 'command_result'])->latest('occurred_at')->limit(200)->get(['type', 'occurred_at', 'data', 'user'])
            ->reject($idleExtension)
            ->values();
        // Each tab reads its own event types, so busy types (window_focus, rule_hit) cannot push its rows out of a shared limit.
        $ofTypes = fn (array $types, int $limit) => Event::query()->where('pc_id', $pc->id)->where('occurred_at', '>=', $since)
            ->whereIn('type', $types)->latest('occurred_at')->limit($limit)->get(['type', 'occurred_at', 'data']);
        $latestSnap = Event::query()->where('pc_id', $pc->id)->where('type', 'process_snapshot')->latest('seq')->first(['occurred_at', 'data']);
        $latestExt = Event::query()->where('pc_id', $pc->id)->where('type', 'extension_scan')->latest('seq')->first(['occurred_at', 'data']);
        $latestArt = Event::query()->where('pc_id', $pc->id)->where('type', 'artifact_scan')->latest('seq')->first(['occurred_at', 'data']);
        $keys = KeyStat::query()->where('pc_id', $pc->id)->where('window_start', '>=', $since)->orderBy('window_start')
            ->get(['window_start', 'window_s', 'keys', 'backspaces', 'paste_chords']);
        // Bucket per minute for the key-rate chart.
        $perMinute = $keys->groupBy(fn ($k) => LabTime::fmt($k->window_start, $tz, 'H:i'))->map(fn ($g) => [
            'keys' => $g->sum('keys'), 'backspaces' => $g->sum('backspaces'), 'pastes' => $g->sum('paste_chords'),
        ]);

        $sessionPc = $session ? SessionPc::where('lab_session_id', $session->id)->where('pc_id', $pc->id)->first() : null;
        $student = $sessionPc?->student_id ? Student::find($sessionPc->student_id) : Student::forLogin($pc->current_user);
        $netEvents = NetEvent::query()->where('pc_id', $pc->id)->where('occurred_at', '>=', $since)->latest('occurred_at')
            ->limit(100)->get(['host', 'path', 'layer', 'action', 'category', 'matched', 'occurred_at']);

        $agentAiTraffic = $ofTypes(['rule_hit'], 500)->reject($idleExtension)
            ->filter(fn ($e) => ! empty($e->data['context']['domain'] ?? ''))
            ->values()
            ->map(fn ($e) => [
                'at' => LabTime::fmt($e->occurred_at, $tz),
                'rule_id' => $e->data['rule_id'] ?? '',
                'description' => $e->data['description'] ?? '',
                'process' => $e->data['context']['process'] ?? ($e->data['context']['ide'] ?? ''),
                'domain' => $e->data['context']['domain'] ?? '',
                'remote_ip' => $e->data['context']['remote_ip'] ?? '',
                'sent_kb' => $e->data['context']['sent_kb'] ?? 0,
                'recv_kb' => $e->data['context']['recv_kb'] ?? 0,
                'count' => 1,
                'mode' => 'Observed',
            ]);

        $proxyAiTraffic = $netEvents
            ->filter(fn ($n) => in_array($n->action, ['observed', 'blocked'], true)
                && in_array($n->category, ['ai', 'ide', 'search_ai'], true))
            ->groupBy(fn ($n) => ($n->host ?: $n->matched ?: '').'|'.$n->action)
            ->values()
            ->map(function ($group) use ($tz) {
                $first = $group->first();

                return [
                    'at' => LabTime::fmt($first->occurred_at, $tz),
                    'rule_id' => 'proxy.'.($first->category ?? 'ai'),
                    'description' => match ($first->category) {
                        'ide' => 'IDE AI backend',
                        'search_ai' => 'Search AI',
                        default => 'AI web service',
                    },
                    'process' => 'proxy ('.$first->layer.')',
                    'domain' => $first->host ?: ($first->matched ?? ''),
                    'remote_ip' => '',
                    'sent_kb' => 0,
                    'recv_kb' => 0,
                    'count' => $group->count(),
                    'mode' => $first->action === 'blocked' ? 'Blocked' : 'Observed',
                ];
            });

        return [
            'pc' => $pc->tile() + ['hostname' => $pc->hostname, 'os_version' => $pc->os_version, 'ip' => $pc->ip,
                'capabilities' => $pc->capabilities, 'usage' => $pc->usage, 'agent_version' => $pc->agent?->version,
                'screen_cost' => $pc->screenCostLabel()],
            'student' => $student ? ['id' => $student->id, 'name' => $student->name, 'login' => $student->login] : null,
            'alerts' => Alert::query()->where('pc_id', $pc->id)->where('occurred_at', '>=', $since)->latest('occurred_at')
                ->limit(50)->get(['id', 'rule_id', 'severity', 'title', 'occurred_at', 'acknowledged_at'])
                ->map(fn ($a) => [
                    'id' => $a->id, 'rule_id' => $a->rule_id, 'severity' => $a->severity, 'title' => $a->title,
                    'occurred_at' => LabTime::fmt($a->occurred_at, $tz),
                    'acknowledged_at' => LabTime::fmt($a->acknowledged_at, $tz),
                ]),
            'timeline' => $events->map(fn ($e) => ['type' => $e->type, 'at' => LabTime::fmt($e->occurred_at, $tz),
                'summary' => self::summarize($e->type, $e->data), 'user' => $e->user]),
            // `start` as a string: Windows start ticks (~1.3e17) exceed JavaScript's exact integer range (2^53), so a
            // number would reach the browser rounded and the Close button's kill would name the wrong start time.
            'running_processes' => array_map(fn ($p) => is_array($p) && is_int($p['start'] ?? null)
                ? ['start' => (string) $p['start']] + $p : $p, $latestSnap?->data['list'] ?? []),
            'processes_updated_at' => LabTime::fmt($latestSnap?->occurred_at, $tz),
            'extensions' => $latestExt?->data['ai'] ?? [],
            'extensions_total' => $latestExt?->data['count'] ?? 0,
            'extensions_updated_at' => LabTime::fmt($latestExt?->occurred_at, $tz),
            'artifacts' => $latestArt?->data['found'] ?? [],
            'artifacts_visited' => $latestArt?->data['files_visited'] ?? 0,
            'artifacts_updated_at' => LabTime::fmt($latestArt?->occurred_at, $tz),
            'browser_tabs' => $this->browserTabs($pc, $since),
            'traffic' => $this->trafficByHost($pc, $since),
            'log_urls' => PrivacySettings::logUrls()['enabled'],
            'ai_traffic' => $agentAiTraffic->concat($proxyAiTraffic)->sortByDesc('at')->values(),
            'processes' => $ofTypes(['process_start', 'process_stop'], 200)
                ->map(fn ($e) => ['at' => LabTime::fmt($e->occurred_at, $tz), 'type' => $e->type, 'pid' => $e->data['pid'] ?? null, 'exe' => $e->data['exe'] ?? '', 'rule' => $e->data['rule_id'] ?? '']),
            // The agent re-sends its full adapter list (e.g. on a mode switch): show each adapter once, newest state.
            'adapters' => Event::query()->where('pc_id', $pc->id)->where('type', 'net_adapter')->latest('occurred_at')->latest('id')
                ->limit(30)->get(['occurred_at', 'data'])->unique(fn ($e) => $e->data['name'] ?? '')->values()->map(fn ($e) => [
                    'at' => LabTime::fmt($e->occurred_at, $tz),
                    'change' => $e->data['change'] ?? '',
                    'name' => $e->data['name'] ?? '',
                    'description' => $e->data['description'] ?? '',
                    'driver' => $e->data['driver'] ?? '',
                    'addresses' => $e->data['addresses'] ?? [],
                    'up' => (bool) ($e->data['up'] ?? false),
                    'wireless' => (bool) ($e->data['wireless'] ?? false),
                    'default_route' => (bool) ($e->data['default_route'] ?? false),
                    'kind' => $e->data['kind'] ?? '',
                ]),
            'listening_ports' => $ofTypes(['listening_port'], 100)
                ->map(fn ($e) => [
                    'at' => LabTime::fmt($e->occurred_at, $tz),
                    'port' => $e->data['port'] ?? 0,
                    'address' => $e->data['address'] ?? '',
                    'process' => $e->data['process'] ?? '',
                    'pid' => $e->data['pid'] ?? null,
                    'rule_id' => $e->data['rule_id'] ?? '',
                    'probed' => (bool) ($e->data['probed'] ?? false),
                ]),
            'devices' => $ofTypes(['device'], 100)
                ->map(fn ($e) => [
                    'at' => LabTime::fmt($e->occurred_at, $tz),
                    'action' => $e->data['action'] ?? '',
                    'class' => $e->data['class'] ?? '',
                    'vendor' => $e->data['vendor'] ?? '',
                    'product' => $e->data['product'] ?? '',
                    'model' => $e->data['model'] ?? '',
                    'rule_id' => $e->data['rule_id'] ?? '',
                ]),
            'network' => $netEvents->map(fn ($n) => [
                'host' => $n->host, 'path' => $n->path, 'layer' => $n->layer, 'action' => $n->action,
                'category' => $n->category, 'occurred_at' => LabTime::fmt($n->occurred_at, $tz),
            ]),
            'pastes' => PasteEvent::query()->where('pc_id', $pc->id)->where('occurred_at', '>=', $since)->latest('occurred_at')
                ->limit(100)->get(['is_copy', 'chars', 'lines', 'looks_like_code', 'source_app', 'target_app', 'occurred_at'])
                ->map(fn ($p) => [
                    'is_copy' => $p->is_copy, 'chars' => $p->chars, 'lines' => $p->lines,
                    'looks_like_code' => $p->looks_like_code, 'source_app' => $p->source_app,
                    'target_app' => $p->target_app, 'occurred_at' => LabTime::fmt($p->occurred_at, $tz),
                ]),
            'keyrate' => ['labels' => $perMinute->keys()->values(), 'series' => $perMinute->values()],
            'evidence' => ! $withEvidence ? [] : EvidenceCapture::query()->with('capturer:id,name')->where('pc_id', $pc->id)
                ->where('occurred_at', '>=', $since)->latest('occurred_at')->limit(20)
                ->get()->map->toApiArray()->values(),
        ];
    }

    /**
     * All proxy traffic since $since (net_events), one row per host + action + category, newest first.
     * Allowed hosts exist only while privacy.log_urls is on; blocked and AI (observed) rows are always logged.
     * Host names only: paths and query strings stay in the DNS log tab.
     */
    private function trafficByHost(Pc $pc, $since)
    {
        $tz = LabTime::zone();

        return NetEvent::query()->where('pc_id', $pc->id)->where('occurred_at', '>=', $since)
            ->selectRaw('host, action, category, COUNT(*) AS n, MAX(occurred_at) AS last_at, MIN(occurred_at) AS first_at')
            ->groupBy('host', 'action', 'category')->orderByDesc('last_at')->limit(200)->get()
            ->map(fn ($r) => [
                'host' => (string) $r->host,
                'action' => (string) $r->action,
                'category' => $r->category,
                'ai' => $r->action === 'observed' || in_array($r->category, ['ai', 'ide', 'search_ai'], true),
                'count' => (int) $r->n,
                'at' => LabTime::fmt(Carbon::parse($r->last_at), $tz),
                'first_at' => LabTime::fmt(Carbon::parse($r->first_at), $tz),
            ])->values();
    }

    /**
     * Browser windows seen since $since (window_focus events whose app is in data/signatures/web.yaml `browsers`;
     * all apps if that list is empty), one row per app + title, newest first. `active` = this row is the PC's
     * most recent focus event of any app, i.e. the browser tab on screen now (the UI also requires the PC online).
     */
    private function browserTabs(Pc $pc, $since)
    {
        $tz = LabTime::zone();
        $browsers = array_map('strtolower', (array) (Setting::get('signatures.web', [])['browsers'] ?? []));
        $norm = function (string $app): string {
            $b = strtolower(basename(str_replace('\\', '/', $app)));

            return str_ends_with($b, '.exe') && strlen($b) > 4 ? substr($b, 0, -4) : $b;
        };
        $events = Event::query()->where('pc_id', $pc->id)->where('type', 'window_focus')
            ->where('occurred_at', '>=', $since)->orderByDesc('occurred_at')->orderByDesc('id')
            ->limit(300)->get(['id', 'occurred_at', 'user', 'data']);
        $latestId = $events->first()?->id;

        return $events
            ->filter(fn ($e) => ! $browsers || in_array($norm((string) ($e->data['app'] ?? '')), $browsers, true))
            ->groupBy(fn ($e) => ($e->data['app'] ?? '')."\n".($e->data['title'] ?? ''))
            ->map(fn ($g) => [
                'at' => LabTime::fmt($g->first()->occurred_at, $tz),
                'first_at' => LabTime::fmt($g->last()->occurred_at, $tz),
                'count' => $g->count(),
                'active' => $g->first()->id === $latestId,
                'app' => $g->first()->data['app'] ?? '',
                'title' => $g->first()->data['title'] ?? '',
                'user' => $g->first()->user ?: ($g->first()->data['user'] ?? ''),
                'ai_site' => $g->first()->data['ai_site'] ?? '',
            ])
            ->values()->take(60);
    }

    public static function summarize(string $type, array $d): string
    {
        return match ($type) {
            'rule_hit' => ($d['description'] ?? $d['rule_id'] ?? '').' — '.($d['subject'] ?? '').' ['.implode(',', $d['actions'] ?? []).']',
            'process_start' => 'started '.($d['exe'] ?? '?'),
            'process_stop' => 'stopped pid '.($d['pid'] ?? '?'),
            'window_focus' => 'focus '.($d['app'] ?? '').(($d['title'] ?? '') && ($d['title'] ?? '') !== ($d['app'] ?? '') ? ': '.$d['title'] : ''),
            'paste' => (! empty($d['src']) || ! empty($d['dst']))
                ? ($d['src'] ?: '?').' → '.($d['dst'] ?: '?').': paste '.($d['chars'] ?? 0).' chars / '.($d['lines'] ?? 0).' lines'.(($d['code'] ?? false) ? ' (code)' : '')
                : 'paste '.($d['chars'] ?? 0).' chars / '.($d['lines'] ?? 0).' lines'.(($d['code'] ?? false) ? ' (code)' : ''),
            'copy' => (! empty($d['src']) ? ($d['src'].': ') : '')
                .'copy '.($d['chars'] ?? 0).' chars / '.($d['lines'] ?? 0).' lines'.(($d['code'] ?? false) ? ' (code)' : ''),
            'listening_port' => 'port '.($d['address'] ?? '127.0.0.1').':'.($d['port'] ?? '?').' ('.($d['process'] ?? '?').') ['.($d['rule_id'] ?? '').']',
            'net_adapter' => ($d['change'] ?? '').' adapter '.($d['name'] ?? '').(! empty($d['description']) ? ' ('.$d['description'].')' : (! empty($d['driver']) ? ' ('.$d['driver'].')' : '')).(! empty($d['kind']) ? ' ['.$d['kind'].']' : ''),
            'device' => ($d['action'] ?? '').' '.($d['class'] ?? 'usb').' '.(($d['model'] ?? '') ?: (($d['vendor'] ?? '') ? ($d['vendor'].':'.($d['product'] ?? '')) : '')).(! empty($d['rule_id']) ? ' ['.$d['rule_id'].']' : ''),
            'tamper' => 'TAMPER '.($d['kind'] ?? ''),
            'extension_scan' => ($d['count'] ?? 0).' extensions, AI: '.count($d['ai'] ?? []),
            'artifact_scan' => ($d['count'] ?? 0).' model files found',
            'file_activity' => ($d['saves'] ?? 0).' saves, '.($d['bytes_delta'] ?? 0).' bytes in '.basename($d['dir'] ?? ''),
            'agent_started' => 'agent started (previous exit: '.($d['previous_exit'] ?? '?').')',
            'agent_stopping' => 'agent stopping',
            'command_result' => 'command '.($d['command_id'] ?? '').': '.($d['status'] ?? ''),
            default => $type,
        };
    }
}
