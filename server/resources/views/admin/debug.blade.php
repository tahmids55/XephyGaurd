@extends('layouts.app', ['activePage' => 'debug.html'])
@section('title', 'Diagnostics')
@section('content')
@use('App\Services\AgentDiagnostics', 'D')
@php
  $bad = $rows->where('level', 'bad')->count();
  $warn = $rows->where('level', 'warn')->count();
  $stateText = ['ok' => 'OK', 'warn' => 'Warning', 'bad' => 'Broken', 'unknown' => 'Not checked'];
@endphp
<div class="doc"><div class="optbar"><span class="otitle">Diagnostics</span><span class="osub">Agent ↔ CCC link: <b>{{ $bad }}</b> broken, <b>{{ $warn }}</b> warning, {{ $rows->count() - $bad - $warn }} OK · {{ $generated->format('H:i:s') }}</span><span class="grow"></span><a class="btn" href="{{ route('admin.debug.json', request()->query()) }}" target="_blank" rel="noopener">JSON report</a><a class="btn btn-solid" href="{{ route('admin.debug', request()->query()) }}"><svg class="i i-sm"><use href="#i-refresh"/></svg> Reload</a></div><div class="canvas pad">

<section class="panel" style="margin-bottom:12px">
  <div class="panel-head"><h2 class="h2">1. Server chain</h2><span class="small muted">Every agent message passes these hops in order. A red hop breaks every PC.</span></div>
  <ol class="diag-flow">
    @foreach($chain as $hop)
      <li class="{{ $hop['state'] === 'unknown' ? '' : $hop['state'] }}" title="{{ collect($hop['failing'])->map(fn ($c) => $c['check'].': '.$c['detail'])->implode("\n") }}">
        <b>{{ $hop['label'] }}</b><span class="diag-v {{ $hop['state'] }}">{{ $stateText[$hop['state']] }}</span>
      </li>
    @endforeach
  </ol>
  @php $failing = collect($chain)->pluck('failing')->flatten(1); @endphp
  @if($failing->isNotEmpty())
    <table class="tbl tight"><thead><tr><th>Check</th><th>Result</th><th>Fix</th></tr></thead><tbody>
      @foreach($failing as $c)
        <tr><td class="nw"><b>{{ $c['check'] }}</b></td><td>{{ $c['detail'] }}</td><td>{{ $c['fix'] }}</td></tr>
      @endforeach
    </tbody></table>
  @endif
</section>

<section class="panel" style="margin-bottom:12px">
  <div class="panel-head"><h2 class="h2">2. Per-PC link</h2><span class="small muted">"Where" names the first hop that fails. Ping sends a harmless <code>ping</code> command; its ack proves the command path.</span></div>
  <div class="table-wrap" style="overflow:auto"><table class="tbl tight">
    <thead><tr><th>PC</th><th>Status</th><th>Where</th><th>Why / what to do</th><th>Last heartbeat</th><th>WebSocket</th><th>Queue</th><th>Helpers</th><th>Agent</th><th>Cert expires</th><th>Cmds 24 h</th><th>Ack median</th><th></th></tr></thead>
    <tbody>
    @forelse($rows as $r)
      <tr>
        <td class="nw"><b>{{ $r['pc']->name }}</b><div class="small muted mono">{{ $r['pc']->ip ?: '—' }}</div></td>
        <td><span class="diag-v {{ $r['level'] }}">{{ $stateText[$r['level']] }}</span></td>
        <td class="nw">{{ $r['where'] }}</td>
        <td style="min-width:28ch">{{ $r['why'] }}@if($r['fix'] !== '')<div class="small muted">→ {{ $r['fix'] }}</div>@endif</td>
        <td class="nw">{{ $r['seen_ago_s'] === null ? 'never' : D::age($r['seen_ago_s']).' ago' }}</td>
        <td class="nw">{{ $r['realtime'] === null ? '—' : ($r['realtime'] ? 'connected' : 'down') }}</td>
        <td class="num">{{ $r['queue_depth'] ?? '—' }}</td>
        <td class="num">{{ $r['helpers'] ?? '—' }}</td>
        <td class="mono nw">{{ $r['agent']?->version ?? '—' }}</td>
        <td class="nw">{{ $r['agent']?->cert_expires_at?->format('Y-m-d') ?? '—' }}</td>
        <td class="nw"><a href="{{ route('admin.debug', ['pc' => $r['pc']->id]) }}#log">{{ $r['cmd_total'] }}</a>@if($r['cmd_stuck']) · <span class="diag-v bad">{{ $r['cmd_stuck'] }} stuck</span>@endif @if($r['cmd_failed']) · <span class="diag-v warn">{{ $r['cmd_failed'] }} failed</span>@endif</td>
        <td class="num nw">{{ $r['ack_median_ms'] === null ? '—' : $r['ack_median_ms'].' ms' }}</td>
        <td><form method="post" action="{{ route('admin.debug.ping', $r['pc']) }}">@csrf<button class="btn btn-sm" type="submit" @disabled(! $r['agent'])>Ping</button></form></td>
      </tr>
    @empty
      <tr><td colspan="13" class="muted">No PCs enrolled yet. Start with Lab → Add a PC.</td></tr>
    @endforelse
    </tbody>
  </table></div>
</section>

<section class="panel" id="log" style="margin-bottom:12px">
  <div class="panel-head"><h2 class="h2">3. Command log</h2><span class="small muted">Newest 100. "sent" = pushed to Reverb, no ack yet; "stuck" = still sent after {{ D::STUCK_AFTER_S }} s.</span></div>
  <form class="diag-filter" method="get" action="{{ route('admin.debug') }}">
    <label class="small">PC <select class="select select-sm" name="pc"><option value="">All PCs</option>@foreach($rows as $r)<option value="{{ $r['pc']->id }}" @selected(($filter['pc'] ?? null) == $r['pc']->id)>{{ $r['pc']->name }}</option>@endforeach</select></label>
    <label class="small">Status <select class="select select-sm" name="status"><option value="">Any</option>@foreach(['stuck', 'sent', 'ok', 'failed', 'ignored', 'local'] as $s)<option value="{{ $s }}" @selected(($filter['status'] ?? null) === $s)>{{ $s }}</option>@endforeach</select></label>
    <button class="btn btn-sm" type="submit">Filter</button>
    @if($filter)<a class="small" href="{{ route('admin.debug') }}#log">Clear</a>@endif
  </form>
  <div class="table-wrap" style="overflow:auto"><table class="tbl tight">
    <thead><tr><th>#</th><th>Sent</th><th>PC</th><th>Type</th><th>Status</th><th>Ack after</th><th>Arguments</th><th>Agent result</th></tr></thead>
    <tbody>
    @forelse($commands as $c)
      @php
        $isStuck = $c->status === 'sent' && $c->created_at->lt(now()->subSeconds(D::STUCK_AFTER_S));
        $cls = $isStuck ? 'bad' : ($c->status === 'failed' ? 'warn' : ($c->status === 'ok' ? 'ok' : ''));
      @endphp
      <tr>
        <td class="mono">{{ $c->id }}</td>
        <td class="nw">{{ $c->created_at->format('m-d H:i:s') }}</td>
        <td class="nw">{{ $c->pc?->name ?? '—' }}</td>
        <td class="mono nw">{{ $c->type }}</td>
        <td class="nw"><span class="diag-v {{ $cls }}">{{ $isStuck ? 'stuck' : $c->status }}</span></td>
        <td class="num nw">{{ $c->acked_at ? number_format(max(0, $c->created_at->diffInMilliseconds($c->acked_at)) / 1000, 1).' s' : '—' }}</td>
        <td class="mono small">{{ D::argsText($c->args) }}</td>
        <td class="mono small">{{ D::resultText($c->result) }}</td>
      </tr>
    @empty
      <tr><td colspan="8" class="muted">No commands match.</td></tr>
    @endforelse
    </tbody>
  </table></div>
</section>

<section class="panel">
  <div class="panel-head"><h2 class="h2">4. Logs to read next</h2></div>
  <table class="tbl tight"><thead><tr><th>Where</th><th>Linux</th><th>Windows</th><th>Look for</th></tr></thead><tbody>
    <tr><td><b>Agent (lab PC)</b></td><td class="mono small">/var/log/xephyguard/agent.log</td><td class="mono small">C:\ProgramData\XephyGuard\logs\agent.log</td><td class="small"><code>uplink:</code> (HTTPS to :8443), <code>realtime:</code> (WebSocket / commands), <code>policy:</code></td></tr>
    <tr><td><b>CCC web / API</b></td><td class="mono small">&lt;data&gt;/storage/logs/laravel.log</td><td class="mono small">&lt;data&gt;\storage\logs\laravel.log</td><td class="small">exceptions on <code>/api/agent/v1/*</code></td></tr>
    <tr><td><b>CCC services</b></td><td class="mono small">journalctl -u 'xephyguard-*'</td><td class="mono small">&lt;data&gt;\logs\&lt;service&gt;.*.log</td><td class="small">nginx (TLS handshake, 4xx on /app/), reverb, worker</td></tr>
  </tbody></table>
  <p class="small muted" style="padding:8px 12px">Full guide: docs/DEBUGGING.md. CLI equivalent of the server chain: <code class="mono">xephyguard-ccc doctor</code>.</p>
</section>

</div></div>
@endsection
