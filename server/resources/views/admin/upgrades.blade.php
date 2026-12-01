@extends('layouts.app', ['activePage' => 'upgrades.html'])
@section('title', 'Agent upgrades')
@section('content')
@use('App\Http\Controllers\Web\UpgradeController', 'U')
@php
  $ver = $release['version'] ?? null;
  $stateText = ['done' => 'Upgraded', 'sent' => 'Sent, waiting', 'launching' => 'Installing', 'stalled' => 'Stalled', 'failed' => 'Failed', 'none' => '—'];
  $canaryPcs = $rows->where('eligible', true);
@endphp
<script type="application/json" id="xg-page-data">{!! json_encode([
  'feed' => route('admin.upgrades.json'),
  'states' => $stateText,
  'rows' => $rows->mapWithKeys(fn ($r) => [$r['pc']->id => ['version' => $r['current_version'], 'state' => $r['state'], 'reason' => $r['reason'], 'online' => $r['online']]]),
  'counts' => $counts,
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
<div class="doc" x-data="upgradesPage"><div class="optbar"><span class="otitle">Agent upgrades</span><span class="osub">@if($ver)Staged release <b class="mono">v{{ $ver }}</b>@if($release['built'] ?? null) · built {{ $release['built'] }}@endif @else No signed release staged @endif · <b x-text="counts.done">{{ $counts['done'] }}</b> of {{ $rows->count() }} PCs upgraded · CLI: <code class="mono">php artisan xephyguard:upgrade-agents</code></span><span class="grow"></span><a class="btn btn-solid" href="{{ route('admin.upgrades') }}"><svg class="i i-sm"><use href="#i-refresh"/></svg> Reload</a></div><div class="canvas pad">

<section class="panel panel-pad stack" style="margin-bottom:12px">
  <h2 class="h2">Staged release</h2>
  @if($release)
    <table class="tbl tight"><thead><tr><th>File</th><th>Platform</th><th>SHA-256</th><th>On disk</th></tr></thead><tbody>
      @foreach($release['files'] as $name => $f)
        <tr><td class="mono nw">{{ $name }}</td><td>{{ $f['platform'] }} / {{ $f['arch'] }}</td><td class="mono small">{{ substr($f['sha256'], 0, 16) }}…</td>
          <td><span class="{{ $f['present'] && $f['hash_valid'] ? 'tick-ok' : 'tick-bad' }}">{{ ! $f['present'] ? 'Missing' : ($f['hash_valid'] ? 'Hash matches' : 'Hash mismatch') }}</span></td></tr>
      @endforeach
    </tbody></table>
  @endif
  @if($error)
    <p class="small tick-bad">{{ $error }}</p>
  @endif
  <p class="small muted">Releases are signed offline (<code class="mono">scripts/release.sh --release-sign-key</code>); each PC checks the signature, SHA-256 and version itself before it installs. PCs in Test mode, offline PCs and PCs already on this version are always skipped.</p>
</section>

@if($ready && $ver)
<div class="cols-main" style="margin-bottom:12px">
  <section class="panel panel-pad stack"><h2 class="h2">1. Canary: one PC first</h2>
    <form method="post" action="{{ route('admin.upgrades.canary') }}" class="row" style="gap:8px;flex-wrap:wrap">@csrf
      <input type="hidden" name="version" value="{{ $ver }}">
      <select name="pc" required @disabled($canaryPcs->isEmpty())>
        @forelse($canaryPcs as $r)
          <option value="{{ $r['pc']->id }}">{{ $r['pc']->name }} ({{ $r['current_version'] ?? 'unknown' }}, {{ $r['os'] ?? 'unknown OS' }})</option>
        @empty
          <option value="">No eligible PC</option>
        @endforelse
      </select>
      <button class="btn btn-solid" type="submit" @disabled($canaryPcs->isEmpty()) @click="confirmSend($event, 'Upgrade this PC to v{{ $ver }}? The agent restarts during the install.')">Upgrade canary PC</button>
    </form>
    <p class="small muted">Wait until the canary shows <b>Upgraded</b> (it reconnected and reports v{{ $ver }}) before the rollout. A failed PC can be retried here.</p>
  </section>
  <section class="panel panel-pad stack"><h2 class="h2">2. Staggered rollout</h2>
    <form method="post" action="{{ route('admin.upgrades.rollout') }}" class="stack">@csrf
      <input type="hidden" name="version" value="{{ $ver }}">
      <label class="row" style="gap:8px">Batch size <input type="number" name="batch" value="10" min="1" max="50" style="width:6em"></label>
      <label class="row small" style="gap:6px"><input type="hidden" name="continue_after_failures" value="0"><input type="checkbox" name="continue_after_failures" value="1"> Continue despite failures (more than {{ $max_failures }})</label>
      <div><button class="btn btn-solid" type="submit" @click="confirmSend($event, 'Send v{{ $ver }} to the next batch of PCs?')">Upgrade next batch</button></div>
    </form>
    <p class="small muted">Each click sends one batch. The next batch is refused while PCs of the last batch are still installing, and halts once failures pass the limit.</p>
  </section>
</div>
@endif

<section class="panel">
  <div class="panel-head"><h2 class="h2">PCs</h2><span class="small muted">Updates every 5 s · <span x-text="counts.sent + counts.launching">{{ $counts['sent'] + $counts['launching'] }}</span> in progress · <span x-text="counts.failed">{{ $counts['failed'] }}</span> failed</span></div>
  <div class="table-wrap" style="overflow:auto"><table class="tbl tight"><thead><tr><th>PC</th><th>OS</th><th>Agent version</th><th>Plan</th><th>Upgrade status</th></tr></thead><tbody>
    @forelse($rows as $r)
      @php $id = $r['pc']->id; @endphp
      <tr>
        <td class="nw"><b>{{ $r['pc']->name }}</b> <span class="small muted" x-text="rows[{{ $id }}]?.online ? '' : 'offline'">{{ $r['online'] ? '' : 'offline' }}</span></td>
        <td class="small">{{ $r['os'] ?? 'unknown' }}</td>
        <td class="mono" x-text="rows[{{ $id }}]?.version ?? 'unknown'">{{ $r['current_version'] ?? 'unknown' }}</td>
        <td class="small">{{ $r['eligible'] ? 'Will get '.$r['file'] : ($r['skip'] ? 'Skip: '.U::reasonText($r['skip']) : '—') }}</td>
        <td><span :class="cls({{ $id }})" x-text="label({{ $id }})">{{ $stateText[$r['state']] }}@if($r['reason']) ({{ $r['reason'] }})@endif</span></td>
      </tr>
    @empty
      <tr><td colspan="5" class="muted small">No enrolled PCs.</td></tr>
    @endforelse
  </tbody></table></div>
</section>

</div></div>
@endsection
