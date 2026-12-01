<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\AgentCommand;
use App\Models\Command;
use App\Models\Event;
use App\Models\Pc;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Commands to agents travel over the agent's private Reverb channel (private-pc.{id}).
 * Every type has its own argument rules (S-30, docs/PROTOCOL.md "Commands"): unknown arguments are dropped,
 * invalid ones are refused with 422 before anything is stored or sent.
 */
class CommandBus
{
    public const TYPES = ['policy_updated', 'message', 'kill', 'isolate_notice', 'rescan', 'ping', 'flush', 'screen_lease', 'process_lease', 'evidence_snapshot', 'upgrade'];

    public const RESCAN_TARGETS = ['processes', 'network', 'ports', 'devices', 'extensions', 'artifacts', 'all'];

    /** @return array<string, array<string, string|array<int, string>>> */
    private static function rules(): array
    {
        return [
            'policy_updated' => [],
            'message' => ['text' => 'required|string|max:500', 'title' => 'nullable|string|max:120', 'urgent' => 'nullable|boolean'],
            // pid 0/1 and negatives are never valid targets (I-SERVER-40); start_time only together with a pid.
            'kill' => ['exe' => 'required_without:pid|nullable|string|max:128', 'pid' => 'nullable|integer|min:2',
                'start_time' => 'nullable|integer|min:1'],
            'isolate_notice' => ['isolated' => 'required|boolean'],
            'rescan' => ['what' => ['required', 'string', 'in:'.implode(',', self::RESCAN_TARGETS)]],
            'ping' => [],
            'flush' => [],
            'screen_lease' => ['ttl_s' => 'required|integer|min:1|max:3600'],   // the agent's own cap
            'process_lease' => ['ttl_s' => 'required|integer|min:1|max:60'],    // the agent's own cap
            // F123: sent only by AutoScreenshotRequester; the nonce is single-use proof for the upload.
            'evidence_snapshot' => ['alert_id' => 'required|integer|min:1', 'nonce' => ['required', 'string', 'regex:/^[0-9a-f]{32}$/']],
            // BUG-08.1: admin-only signed remote agent upgrade (docs/PROTOCOL.md).
            'upgrade' => [
                'version' => ['required', 'string', 'regex:'.ReleaseService::VERSION_REGEX],
                'file' => ['required', 'string', 'regex:'.ReleaseService::FILE_REGEX],
                'sha256' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/'],
                'manifest' => 'required|string|max:16384',
                'manifest_sig' => 'required|string|max:512',
            ],
        ];
    }

    public function send(Pc $pc, string $type, array $args = [], ?User $by = null): Command
    {
        abort_unless(in_array($type, self::TYPES, true), 422, 'unknown command');
        if ($type === 'upgrade' && $by !== null && $by->role !== 'admin') {
            abort(403, 'only admins may dispatch agent upgrades');
        }
        $args = $this->validated($pc, $type, $args);
        $cmd = Command::create(['pc_id' => $pc->id, 'user_id' => $by?->id, 'type' => $type, 'args' => $args]);
        broadcast(new AgentCommand($cmd));

        return $cmd;
    }

    /** @param iterable<Pc> $pcs */
    public function sendMany(iterable $pcs, string $type, array $args = [], ?User $by = null): int
    {
        $n = 0;
        foreach ($pcs as $pc) {
            $this->send($pc, $type, $args, $by);
            $n++;
        }

        return $n;
    }

    /** The allow-listed arguments, or a ValidationException. */
    public function validated(Pc $pc, string $type, array $args): array
    {
        $args = Validator::make($args, self::rules()[$type])->validate();
        if ($type === 'kill' && ! isset($args['pid'])) {
            unset($args['start_time']);
        }
        // The dashboard sends start_time as a digit string (beyond JavaScript's 2^53); the agent gets an exact int.
        if ($type === 'kill' && isset($args['start_time'])) {
            $args['start_time'] = (int) $args['start_time'];
        }
        if ($type === 'kill' && isset($args['pid'])) {
            $this->requireRunning($pc, (int) $args['pid'], isset($args['start_time']) ? (int) $args['start_time'] : null);
        }

        return $args;
    }

    /**
     * A pid kill must target a process in the PC's latest process snapshot (same start time when one is given).
     * Exception: the agent lists only its top 250 processes, re-sorted by activity every 2 s, so a process the staff
     * member saw can drop out of a cut-off list. When the latest list is cut off (total_running > listed) and the
     * kill names the start time, it goes ahead: the agent kills only that exact pid + start time and never a
     * kill_exempt process (docs/THREAT_MODEL.md). A pid without a start time, or a full list, stays strict.
     */
    private function requireRunning(Pc $pc, int $pid, ?int $start): void
    {
        $snap = Event::query()->where('pc_id', $pc->id)->where('type', 'process_snapshot')->orderByDesc('seq')->first();
        $list = is_array($snap?->data['list'] ?? null) ? $snap->data['list'] : [];
        foreach ($list as $p) {
            if (is_array($p) && ($p['pid'] ?? null) === $pid) {
                if ($start === null || ! isset($p['start']) || $p['start'] === $start) {
                    return;
                }
                // Listed with another start time: the pid was reused, the process the staff member saw is gone.
                throw ValidationException::withMessages(['pid' => 'This process has ended (its process id is now used by another program).']);
            }
        }
        $total = $snap?->data['total_running'] ?? null;
        if ($start !== null && is_int($total) && $total > count($list)) {
            return;
        }
        throw ValidationException::withMessages(['pid' => 'This process is not in the PC\'s latest process list.']);
    }
}
