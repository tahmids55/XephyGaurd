<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Alert;
use App\Models\Event;
use App\Models\Lab;
use App\Models\LabSession;
use App\Models\Pc;
use App\Models\Profile;
use App\Models\Seat;
use App\Services\AllowlistLabels;
use App\Services\Audit;
use App\Services\EventIngestor;
use App\Services\InspectorQueries;
use App\Support\LabTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index(EventIngestor $ingestor)
    {
        $lab = Lab::current();
        $session = LabSession::activeFor($lab->id);
        $pcs = Pc::query()->active()->where('lab_id', $lab->id)->with('agent:id,pc_id,version')->orderBy('name')->get();
        $ingestor->reconcileLiveScores($pcs, $session);
        $allowlist = AllowlistLabels::forSession($session);

        return view('dashboard.live', [
            'lab' => $lab,
            'session' => $session?->load('profile'),
            'allowlist' => $allowlist,
            'seats' => Seat::query()->where('lab_id', $lab->id)->get(['id', 'label', 'x', 'y']),
            'pcs' => $pcs->map(fn ($p) => $p->tile() + self::allowlistTile($allowlist, $p->id) + [
                'hostname' => $p->hostname,
                'ip' => $p->ip,
                'os_version' => $p->os_version,
                'capabilities' => $p->capabilities,
                'agent_version' => $p->agent?->version,
            ]),
            'profiles' => Profile::query()->orderBy('mode')->get(['id', 'name', 'mode']),
            'recentAlerts' => $this->recentAlerts(),
        ]);
    }

    /**
     * F135 Step 9: the PC's allowlist templates ("Python documentation, C++ reference"; null = not on an allowlist) and
     * whether that differs from the session's own (a per-PC override), so the map marks only the PCs that differ.
     *
     * @param  array{session: ?string, pcs: array<int, string>, overrides: array<int, ?string>}  $allowlist
     * @return array{allowlist: ?string, allowlist_override: bool}
     */
    private static function allowlistTile(array $allowlist, int $pcId): array
    {
        $own = $allowlist['pcs'][$pcId] ?? null;

        return ['allowlist' => $own, 'allowlist_override' => array_key_exists($pcId, $allowlist['overrides']) && $own !== $allowlist['session']];
    }

    /**
     * Live lab feed, polled by the dashboard: seat tiles, alerts and a lab-wide event timeline.
     * Same data and role as the seat map + inspector; nothing new is collected.
     */
    public function feed(): JsonResponse
    {
        $lab = Lab::current();
        $session = LabSession::activeFor($lab->id);
        $pcs = Pc::query()->active()->where('lab_id', $lab->id)->get();
        $allowlist = AllowlistLabels::forSession($session);
        $names = $pcs->pluck('name', 'id');
        $since = $session?->started_at ?? now()->subHours(24);
        $tz = LabTime::zone();
        $events = $pcs->isEmpty() ? collect() : Event::query()->whereIn('pc_id', $pcs->pluck('id'))
            ->where('occurred_at', '>=', $since)
            ->whereNotIn('type', self::FEED_SKIP)
            ->latest('occurred_at')->latest('id')->limit(80)
            ->get(['id', 'pc_id', 'type', 'occurred_at', 'data', 'user']);

        return response()->json([
            'tiles' => $pcs->map(fn ($p) => $p->tile() + self::allowlistTile($allowlist, $p->id)
                + ['capabilities' => $p->capabilities])->values(),
            'alerts' => $this->recentAlerts(),
            'events' => $events->map(fn ($e) => [
                'id' => $e->id, 'pc_id' => $e->pc_id, 'pc' => $names[$e->pc_id] ?? ('PC-'.$e->pc_id),
                'type' => $e->type, 'at' => LabTime::fmt($e->occurred_at, $tz), 'user' => $e->user,
                'summary' => InspectorQueries::summarize($e->type, $e->data ?? []),
            ])->values(),
        ]);
    }

    /** Noisy or bulk event types left out of the lab-wide feed (still in the per-PC inspector; command_result in neither: screen_lease acks). */
    private const FEED_SKIP = ['key_stats', 'heartbeat', 'process_snapshot', 'extension_scan', 'artifact_scan', 'window_focus', 'process_stop', 'command_result'];

    /** Open alerts (newest 500) plus the 30 most recently reviewed, in the dashboard's payload shape. */
    private function recentAlerts()
    {
        return Alert::query()->whereNull('acknowledged_at')
            ->with(['pc:id,name,retired_at', 'acknowledger:id,name'])
            ->latest('occurred_at')->limit(500)->get()
            ->concat(
                Alert::query()->whereNotNull('acknowledged_at')
                    ->with(['pc:id,name,retired_at', 'acknowledger:id,name'])
                    ->latest('acknowledged_at')->limit(30)->get()
            )
            ->map(fn ($a) => $a->broadcastPayload() + [
                'pc_retired' => $a->pc?->retired_at !== null,
                'occurred_at_iso' => $a->occurred_at?->toIso8601String(),
                'ago_min' => $a->occurred_at ? max(0, (int) $a->occurred_at->diffInMinutes(now())) : 0,
                'acked' => $a->acknowledged_at !== null,
                'by' => $a->acknowledger?->name ?? '',
                'note' => $a->comment ?? '',
            ])->values();
    }

    /** Detail drawer: timeline, processes, network log, key-rate chart, paste log. */
    /** Read-only: the live score is kept current where alerts and sessions change (EventIngestor, SessionManager). */
    public function pc(Request $request, Pc $pc, InspectorQueries $inspector): JsonResponse
    {
        $session = LabSession::activeFor($pc->lab_id);

        return response()->json($inspector->forPc($pc, $session, (bool) $request->user()?->hasRole('instructor')));
    }

    /** Seat-map editor: saves the grid layout (drag-and-drop) and PC-to-seat assignment. */
    public function saveLayout(Request $request)
    {
        $lab = Lab::current();
        $d = $request->validate([
            'cols' => 'required|integer|min:1|max:30', 'rows' => 'required|integer|min:1|max:30',
            'tiles' => 'present|array', 'tiles.*.pc_id' => 'required|integer', 'tiles.*.x' => 'required|integer|min:0',
            'tiles.*.y' => 'required|integer|min:0', 'tiles.*.label' => 'nullable|string|max:32',
        ]);
        DB::transaction(function () use ($lab, $d) {
            $lab->update(['grid_cols' => $d['cols'], 'grid_rows' => $d['rows']]);
            Pc::query()->where('lab_id', $lab->id)->update(['seat_id' => null]);
            Seat::query()->where('lab_id', $lab->id)->delete();
            foreach ($d['tiles'] as $t) {
                $seat = Seat::create(['lab_id' => $lab->id, 'x' => $t['x'], 'y' => $t['y'],
                    'label' => $t['label'] ?? chr(65 + $t['y']).($t['x'] + 1)]);
                Pc::query()->where('lab_id', $lab->id)->whereKey($t['pc_id'])->update(['seat_id' => $seat->id]);
            }
        });
        Audit::log('lab.layout', $lab, ['tiles' => count($d['tiles'])]);

        return response()->json(['ok' => true]);
    }
}
