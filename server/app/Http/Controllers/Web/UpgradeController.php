<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Pc;
use App\Services\ReleaseService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Admin-only "Upgrade PCs" page (docs/plan/agent-remote-upgrade.md Step 6, BUG-08.1): a canary upgrade of one PC
 * and a staggered lab-wide rollout, one batch per click. A new batch is refused while the previous one is still in
 * flight, or once failures pass the configured limit, so the admin reviews before more PCs get the installer.
 */
class UpgradeController extends Controller
{
    public function index(ReleaseService $releases)
    {
        return view('admin.upgrades', $this->state($releases));
    }

    /** Live status for the page's poll: per-PC agent_version and rollout state. */
    public function feed(ReleaseService $releases)
    {
        $s = $this->state($releases);

        return response()->json([
            'version' => $s['release']['version'] ?? null,
            'ready' => $s['ready'],
            'counts' => $s['counts'],
            'rows' => $s['rows']->map(fn (array $r) => [
                'id' => $r['pc']->id, 'version' => $r['current_version'], 'online' => $r['online'],
                'state' => $r['state'], 'reason' => $r['reason'], 'eligible' => $r['eligible'], 'skip' => $r['skip'],
            ])->values()->all(),
        ]);
    }

    /** Upgrade one PC first and watch it reconnect on the new version before the lab-wide rollout. */
    public function canary(Request $request, ReleaseService $releases)
    {
        $d = $request->validate([
            'pc' => 'required|integer|min:1',
            'version' => ['required', 'string', 'regex:'.ReleaseService::VERSION_REGEX],
        ]);
        $pc = Pc::query()->active()->with('agent')->findOrFail((int) $d['pc']);

        $status = $releases->rolloutStatus([$pc], $d['version'])[$pc->id];
        if (in_array($status['state'], ['sent', 'launching'], true)) {
            return back()->with('error', "{$pc->name} is already upgrading to v{$d['version']}.");
        }

        try {
            $result = $releases->dispatch([$pc], $request->user(), $d['version'], 1);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
        if ($result['sent'] === []) {
            $reason = $result['skipped'][0]['reason'] ?? 'not eligible';

            return back()->with('error', "{$pc->name} was not upgraded: ".self::reasonText($reason).'.');
        }

        return back()->with('status', "Canary upgrade to v{$result['version']} sent to {$pc->name}. Wait for it to reconnect on the new version before the rollout.");
    }

    /** Sends the next batch of a staggered lab-wide rollout. */
    public function rollout(Request $request, ReleaseService $releases)
    {
        $d = $request->validate([
            'version' => ['required', 'string', 'regex:'.ReleaseService::VERSION_REGEX],
            'batch' => 'required|integer|min:1|max:50',
            'continue_after_failures' => 'nullable|boolean',
        ]);
        $version = $d['version'];
        $pcs = Pc::query()->active()->with('agent')->orderBy('id')->get();

        try {
            $plan = $releases->plan($pcs, $version);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
        $status = $releases->rolloutStatus($pcs, $version);
        $states = collect($status)->countBy('state');

        $inFlight = ($states['sent'] ?? 0) + ($states['launching'] ?? 0);
        if ($inFlight > 0) {
            return back()->with('error', "{$inFlight} PC(s) from the last batch are still upgrading. Wait until they reconnect on v{$version} (or stall after ".ReleaseService::IN_FLIGHT_MINUTES.' min).');
        }
        $failed = $states['failed'] ?? 0;
        $maxFailures = max(0, (int) config('xephyguard.upgrade_max_failures', 0));
        if ($failed > $maxFailures && ! ($d['continue_after_failures'] ?? false)) {
            return back()->with('error', "Rollout halted: {$failed} PC(s) failed to upgrade to v{$version}. Review the reasons, then tick \"continue despite failures\" to send the next batch.");
        }

        // Failed and stalled PCs are left for a manual canary retry; the batch only takes PCs never sent this version.
        $next = collect($plan['eligible'])
            ->filter(fn (array $e) => $status[$e['pc']->id]['state'] === 'none')
            ->take((int) $d['batch'])
            ->map(fn (array $e) => $e['pc']);
        if ($next->isEmpty()) {
            return back()->with('status', "No PCs left to upgrade to v{$version}.");
        }

        try {
            $result = $releases->dispatch($next, $request->user(), $version, (int) $d['batch']);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', 'Batch sent: upgrade to v'.$result['version'].' sent to '.count($result['sent']).' PC(s): '
            .implode(', ', array_column($result['sent'], 'pc_name')).'.');
    }

    public static function reasonText(string $reason): string
    {
        return match ($reason) {
            'retired' => 'retired',
            'offline' => 'offline',
            'test_mode' => 'in Test mode (exam running)',
            'up_to_date' => 'already up to date',
            'no_matching_package' => 'no verified installer for its OS',
            default => str_replace('_', ' ', $reason),
        };
    }

    /**
     * @return array{ready: bool, error: ?string, release: ?array, rows: Collection<int, array>, counts: array<string, int>, max_failures: int}
     */
    private function state(ReleaseService $releases): array
    {
        $inspect = $releases->inspectStagedRelease();
        $release = $inspect['release'];
        $pcs = Pc::query()->active()->with('agent')->orderBy('name')->get();

        $eligible = [];
        $skip = [];
        $status = [];
        if ($release !== null) {
            $plan = $releases->plan($pcs, null, $release);
            foreach ($plan['eligible'] as $e) {
                $eligible[$e['pc']->id] = $e['file'];
            }
            foreach ($plan['skipped'] as $s) {
                $skip[$s['pc']->id] = $s['reason'];
            }
            $status = $releases->rolloutStatus($pcs, $release['version']);
        }

        $rows = $pcs->map(fn (Pc $pc) => [
            'pc' => $pc,
            'os' => $pc->os,
            'online' => $pc->online(),
            'current_version' => $pc->agent?->version,
            'eligible' => isset($eligible[$pc->id]),
            'file' => $eligible[$pc->id] ?? null,
            'skip' => $skip[$pc->id] ?? null,
            'state' => $status[$pc->id]['state'] ?? 'none',
            'reason' => $status[$pc->id]['reason'] ?? null,
        ]);

        return [
            'ready' => $inspect['ready'],
            'error' => $inspect['error'],
            'release' => $release === null ? null : collect($release)->except(['manifest', 'manifest_sig'])->all(),
            'rows' => $rows,
            'counts' => collect(['done', 'sent', 'launching', 'stalled', 'failed', 'none'])
                ->mapWithKeys(fn (string $k) => [$k => $rows->where('state', $k)->count()])->all(),
            'max_failures' => max(0, (int) config('xephyguard.upgrade_max_failures', 0)),
        ];
    }
}
