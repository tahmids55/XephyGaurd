<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Agent;
use App\Models\Command;
use App\Models\Pc;
use Illuminate\Support\Collection;

/**
 * Agent <-> CCC link diagnostics for the admin Diagnostics page (docs/DEBUGGING.md).
 * Reads only what the CCC already stores (heartbeat state on pcs, agents rows, commands) and turns it into one
 * verdict per PC with the most likely broken hop. No new data is collected (ETHICS: link metadata only).
 */
class AgentDiagnostics
{
    /** A command still 'sent' after this many seconds is treated as not delivered. */
    public const STUCK_AFTER_S = 30;

    /** Clock difference (ms) above which event times on the PC look wrong. */
    public const CLOCK_WARN_MS = 120000;

    /**
     * The hops of one round trip, in order. 'checks' are HealthChecks names that cover the hop.
     *
     * @return list<array{key: string, label: string, checks: list<string>}>
     */
    public static function hops(): array
    {
        return [
            ['key' => 'tls', 'label' => 'Agent → nginx :8443 (mTLS)', 'checks' => ['Lab certificate authority', 'Agent endpoint (mTLS)']],
            ['key' => 'api', 'label' => 'Laravel agent API', 'checks' => ['Database']],
            ['key' => 'jobs', 'label' => 'Queue + scheduler', 'checks' => ['Queue worker', 'Scheduler', 'Background jobs']],
            ['key' => 'ws', 'label' => 'Reverb WebSocket (commands)', 'checks' => ['Live updates (Reverb)']],
            ['key' => 'pcs', 'label' => 'Lab PCs reporting', 'checks' => ['Lab PCs reporting', 'Agent certificates', 'Time sync']],
        ];
    }

    /**
     * Health-check results grouped by hop: state ok | warn | bad | unknown, plus the failing checks.
     *
     * @param  list<array{check: string, ok: bool, level: string, detail: string, fix: string}>  $checks
     * @return list<array{key: string, label: string, state: string, failing: list<array<string, mixed>>}>
     */
    public function chain(array $checks): array
    {
        $byName = collect($checks)->keyBy('check');

        return array_map(function (array $hop) use ($byName) {
            $found = collect($hop['checks'])->map(fn ($n) => $byName->get($n))->filter();
            $failing = $found->where('ok', false)->values();
            $state = $found->isEmpty() ? 'unknown'
                : ($failing->isEmpty() ? 'ok' : ($failing->contains('level', 'error') ? 'bad' : 'warn'));

            return ['key' => $hop['key'], 'label' => $hop['label'], 'state' => $state, 'failing' => $failing->all()];
        }, self::hops());
    }

    /**
     * One row per active PC with link facts and a verdict.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function pcs(): Collection
    {
        $pcs = Pc::query()->active()->orderBy('name')->get();
        $agents = Agent::query()->whereIn('pc_id', $pcs->pluck('id'))->orderBy('id')->get()->groupBy('pc_id');
        $since = now()->subDay();
        $cmds = Command::query()->whereIn('pc_id', $pcs->pluck('id'))->where('created_at', '>=', $since)
            ->get(['id', 'pc_id', 'type', 'status', 'result', 'created_at', 'acked_at'])->groupBy('pc_id');

        return $pcs->map(fn (Pc $pc) => $this->row($pc, $agents->get($pc->id, collect())->last(), $cmds->get($pc->id, collect())));
    }

    /** @param Collection<int, Command> $cmds */
    public function row(Pc $pc, ?Agent $agent, Collection $cmds): array
    {
        $usage = is_array($pc->usage) ? $pc->usage : [];
        $stuck = $cmds->filter(fn (Command $c) => $c->status === 'sent' && $c->created_at->lt(now()->subSeconds(self::STUCK_AFTER_S)));
        $failed = $cmds->where('status', 'failed');
        $acked = $cmds->filter(fn (Command $c) => $c->acked_at !== null);
        $latencies = $acked->map(fn (Command $c) => max(0, $c->created_at->diffInMilliseconds($c->acked_at)))->sort()->values();
        $lastAck = $acked->sortBy('acked_at')->last();

        $facts = [
            'pc' => $pc,
            'agent' => $agent,
            'online' => $pc->online(),
            'seen_ago_s' => $pc->last_seen_at ? (int) $pc->last_seen_at->diffInSeconds(now()) : null,
            'realtime' => array_key_exists('realtime', $usage) ? $usage['realtime'] : null,
            'queue_depth' => $usage['queue_depth'] ?? null,
            'helpers' => $usage['helpers'] ?? null,
            'clock_offset_ms' => $agent?->clock_offset_ms,
            'cmd_total' => $cmds->count(),
            'cmd_stuck' => $stuck->count(),
            'cmd_failed' => $failed->count(),
            'ack_median_ms' => $latencies->isEmpty() ? null : (int) $latencies[intdiv($latencies->count(), 2)],
            'last_ack_at' => $lastAck?->acked_at,
            'last_failed' => $failed->sortBy('id')->last(),
        ];
        [$level, $where, $why, $fix] = $this->verdict($facts);

        return $facts + ['level' => $level, 'where' => $where, 'why' => $why, 'fix' => $fix];
    }

    /**
     * First matching rule wins; rules run from the lowest hop (enrollment, TLS) to the highest (helper, clock).
     *
     * @return array{0: string, 1: string, 2: string, 3: string} level (ok|warn|bad), hop, why, fix
     */
    public function verdict(array $f): array
    {
        /** @var Agent|null $a */
        $a = $f['agent'];
        $timeout = (int) config('xephyguard.heartbeat_timeout_s');
        if ($a === null) {
            return ['bad', 'Enrollment', 'No agent record for this PC.', 'Enroll the PC again (Add a PC).'];
        }
        if ($a->revoked_at !== null) {
            return ['bad', 'Enrollment', 'The agent certificate was revoked '.$a->revoked_at->diffForHumans().'.', 'Enroll the PC again; the old certificate is refused at :8443.'];
        }
        if ($a->cert_expires_at !== null && $a->cert_expires_at->isPast()) {
            return ['bad', 'mTLS :8443', 'The client certificate expired '.$a->cert_expires_at->diffForHumans().'; nginx refuses the TLS handshake.', 'Enroll the PC again to get a new certificate.'];
        }
        if ($f['seen_ago_s'] === null) {
            return ['bad', 'Agent → :8443', 'Enrolled, but no batch has ever arrived.', 'On the PC: agent service running? Agent config points at this CCC IP? Port 8443 open in the firewall? Read the agent log for "uplink:" lines.'];
        }
        if (! $f['online']) {
            return ['bad', 'Agent → :8443', 'No heartbeat for '.self::age($f['seen_ago_s'])." (timeout {$timeout} s). Last IP: ".($f['pc']->ip ?: 'unknown').'.', 'PC off or asleep, agent service stopped, or the network path to :8443 is blocked. Agent log: "uplink: CCC rejected our credentials" = re-enroll.'];
        }
        if ($f['realtime'] === false) {
            return ['bad', 'Reverb WebSocket', 'Heartbeats arrive over HTTPS, but the agent reports its command WebSocket is down. Commands (close program, screen view, messages) cannot reach it.', 'Check the Reverb service and the nginx /app/ location on :8443 (Origin header). Agent log: "realtime: …".'];
        }
        if ($f['cmd_stuck'] > 0) {
            return ['bad', 'Reverb → agent', $f['cmd_stuck'].' command(s) still "sent" after '.self::STUCK_AFTER_S.' s with no acknowledgement.', 'Press Ping. If it also stays "sent": Reverb is not delivering (service, /app/ proxy) or the agent did not subscribe to private-pc.'.$f['pc']->id.' (agent log "realtime: channel auth failed").'];
        }
        if ($f['last_failed'] !== null && ($f['last_ack_at'] === null || $f['last_failed']->acked_at?->gte($f['last_ack_at']))) {
            $detail = self::resultText($f['last_failed']->result);

            return ['warn', 'Agent (command)', 'Last command "'.$f['last_failed']->type.'" failed on the PC'.($detail !== '' ? ": $detail" : '.'), 'Delivery works; the PC could not carry it out. See the command log below.'];
        }
        if ($f['helpers'] === 0) {
            return ['warn', 'Session helper', 'The agent runs, but no session helper is connected (nobody signed in, or the helper stopped).', 'Screen view, messages and notices need a signed-in user with the helper running.'];
        }
        if ($f['clock_offset_ms'] !== null && abs((int) $f['clock_offset_ms']) > self::CLOCK_WARN_MS) {
            return ['warn', 'Clock', 'PC clock differs from the CCC by '.self::age(intdiv(abs((int) $f['clock_offset_ms']), 1000)).'.', 'Enable NTP on the PC (the CCC still corrects event times).'];
        }
        if ($f['realtime'] === null) {
            return ['warn', 'Reverb WebSocket', 'This agent does not report its WebSocket state; delivery can only be judged from command acks.', 'Press Ping and watch the command log.'];
        }

        return ['ok', '—', 'Heartbeats arrive and commands are acknowledged.', ''];
    }

    /**
     * Recent commands for the log table. Staff message text is never shown, only its length.
     *
     * @return Collection<int, Command>
     */
    public function commands(?int $pcId, ?string $status, int $limit = 100): Collection
    {
        return Command::query()->with('pc:id,name')
            ->when($pcId, fn ($q) => $q->where('pc_id', $pcId))
            ->when($status === 'stuck', fn ($q) => $q->where('status', 'sent')->where('created_at', '<', now()->subSeconds(self::STUCK_AFTER_S)))
            ->when($status && $status !== 'stuck', fn ($q) => $q->where('status', $status))
            ->orderByDesc('id')->limit($limit)->get();
    }

    /** Arguments safe to show: message text and title become their length. */
    public static function argsText(?array $args): string
    {
        $args = $args ?? [];
        foreach (['text', 'title'] as $k) {
            if (isset($args[$k]) && is_string($args[$k])) {
                $args[$k] = mb_strlen($args[$k]).' chars';
            }
        }

        return $args === [] ? '' : mb_strimwidth((string) json_encode($args, JSON_UNESCAPED_SLASHES), 0, 120, '…');
    }

    public static function resultText(?array $result): string
    {
        if (! $result) {
            return '';
        }
        $r = $result['detail'] ?? $result;

        return mb_strimwidth((string) json_encode($r, JSON_UNESCAPED_SLASHES), 0, 160, '…');
    }

    public static function age(?int $s): string
    {
        if ($s === null) {
            return 'never';
        }

        return match (true) {
            $s < 90 => $s.' s',
            $s < 5400 => intdiv($s, 60).' min',
            $s < 172800 => intdiv($s, 3600).' h',
            default => intdiv($s, 86400).' d',
        };
    }
}
