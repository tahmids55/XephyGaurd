<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\Alert;
use App\Models\NetEvent;
use App\Models\Pc;
use App\Services\PolicyService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Evidence lookup for the red-team harness (eval/harness): what did the CCC see from a PC since T? */
class EvalController extends Controller
{
    public function results(Request $request): JsonResponse
    {
        $d = $request->validate(['pc_ip' => 'required|ip', 'since_ms' => 'required|integer']);
        $pc = Pc::query()->active()->where('ip', $d['pc_ip'])->first();
        $since = CarbonImmutable::createFromTimestampMs($d['since_ms'], config('app.timezone'));
        // What the agent is told now: the harness refuses to run unless this is a Test session (I-EVAL-6).
        $effective = $pc ? app(PolicyService::class)->effective($pc) : null;
        $session = $effective['session'] ?? null;

        return response()->json([
            'pc' => $pc?->only(['id', 'name', 'status', 'mode', 'last_seen_at', 'isolated']),
            'enrolled' => $pc !== null && $pc->agent()->exists(),
            'effective_mode' => $effective ? $effective['profile']->mode : null,
            'session' => $session ? ['id' => $session->id, 'title' => $session->title, 'mode' => $effective['profile']->mode,
                'started_at' => $session->started_at?->toIso8601String()] : null,
            'alerts' => $pc ? Alert::query()->where('pc_id', $pc->id)->where('created_at', '>=', $since)->orderBy('id')
                ->get(['rule_id', 'severity', 'category', 'title', 'occurred_at', 'created_at']) : [],
            'net_events' => NetEvent::query()->where('client_ip', $d['pc_ip'])->where('occurred_at', '>=', $since)->orderBy('id')
                ->limit(500)->get(['host', 'path', 'layer', 'action', 'category', 'occurred_at']),
            'server_time_ms' => now()->getTimestampMs(),
        ]);
    }
}
