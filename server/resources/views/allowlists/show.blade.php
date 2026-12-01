@extends('layouts.app', ['activePage' => 'allowlists.html'])
@section('title', $tpl->name.' · Allowlists')
@section('content')
<div class="doc" x-data="{ editOpen: {{ $errors->has('name') || $errors->has('description') ? 'true' : 'false' }}, importOpen: {{ $errors->has('file') || $errors->has('text') ? 'true' : 'false' }} }"><div class="optbar"><a class="btn btn-sm btn-quiet" href="{{ route('allowlists.index') }}" aria-label="All templates"><svg class="i i-sm" aria-hidden="true"><use href="#i-back"/></svg></a><span class="otitle">{{ $tpl->name }}</span><span class="osub mono">{{ $tpl->slug }}</span><span class="grow"></span>@if ($tpl->builtin)<span class="chip">Built-in</span>@if ($tpl->edited) <span class="chip watch">Edited</span>@endif @else<span class="chip">Staff</span>@endif<button type="button" class="btn btn-sm" @click="editOpen = !editOpen">Rename</button>@unless ($tpl->builtin)<form method="post" action="{{ route('allowlists.destroy', $tpl) }}" style="display:inline" @submit="if (!confirm('Delete this template and all its domains?')) $event.preventDefault()">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-danger">Delete template</button></form>@endunless</div><div class="canvas">
  @if ($errors->any())
  <div class="note warn" style="margin-bottom:16px"><svg class="i i-sm" aria-hidden="true"><use href="#i-warn"/></svg><span>{{ $errors->first() }}</span></div>
  @endif
  @if (session('refused'))
  <div class="note warn" style="margin-bottom:16px"><svg class="i i-sm" aria-hidden="true"><use href="#i-warn"/></svg><div><div>Not imported:</div><ul class="small" style="margin:4px 0 0 16px">@foreach (session('refused') as $why)<li>{{ $why }}</li>@endforeach</ul></div></div>
  @endif
  @if ($tpl->description)<p class="muted" style="margin:0 0 12px">{{ $tpl->description }}</p>@endif
  <p class="muted small" style="margin:0 0 12px">@if ($usedBy->isEmpty())Not used by any profile.@else Used by: {{ $usedBy->pluck('name')->implode(', ') }}@endif</p>
  @if ($tpl->builtin && ! $tpl->edited)
  <div class="note" style="margin-bottom:16px"><svg class="i i-sm" aria-hidden="true"><use href="#i-info"/></svg><span>Built-in template: it follows <span class="mono">data/allowlists/{{ $tpl->slug }}.yaml</span> until you change it here. After a change, updates of that file no longer apply to it.</span></div>
  @endif

  <form method="post" action="{{ route('allowlists.update', $tpl) }}" class="panel panel-pad stack" x-show="editOpen" x-cloak style="max-width:none;margin-bottom:16px">
    @csrf
    <div class="form-grid">
      <label class="field"><span>Name</span><input name="name" class="input" maxlength="96" value="{{ old('name', $tpl->name) }}" required></label>
      <label class="field"><span>Description</span><input name="description" class="input" maxlength="1000" value="{{ old('description', $tpl->description) }}"></label>
    </div>
    <div class="row"><button type="submit" class="btn btn-sm btn-solid">Save</button><button type="button" class="btn btn-sm btn-quiet" @click="editOpen = false">Cancel</button></div>
  </form>

  <div class="toolbar"><span class="muted small">{{ $entries->where('enabled', true)->count() }} allowed · {{ $entries->count() }} of at most {{ $max }}</span><span class="grow"></span><button type="button" class="btn btn-sm" @click="importOpen = !importOpen"><svg class="i i-sm" aria-hidden="true"><use href="#i-upload"/></svg> Import list</button></div>
  <form method="post" action="{{ route('allowlists.add', $tpl) }}" class="row" style="padding:12px 20px;background:var(--surface-2);border-bottom:1px solid var(--border)">
    @csrf
    <input name="value" class="input input-sm mono" style="flex:1;min-width:220px" maxlength="255" value="{{ old('value') }}" placeholder="Allow a site, e.g. docs.python.org" required>
    <input name="note" class="input input-sm" style="width:220px" maxlength="255" value="{{ old('note') }}" placeholder="Why (optional)">
    <button type="submit" class="btn btn-sm btn-solid">Allow site</button>
  </form>
  <form method="post" action="{{ route('allowlists.import', $tpl) }}" enctype="multipart/form-data" class="panel-body stack" x-show="importOpen" x-cloak style="background:var(--surface-2);border-bottom:1px solid var(--border)">
    @csrf
    <p class="muted small" style="margin:0">One domain per line; <span class="mono">#</span> starts a comment. IP addresses and paths are refused for now.</p>
    <textarea name="text" class="textarea mono" rows="5" placeholder="docs.python.org"></textarea>
    <label class="field"><span>Or upload a text file</span><input type="file" name="file" class="input input-sm" accept=".txt,.csv,.list"></label>
    <div class="row"><button type="submit" class="btn btn-sm btn-solid">Import</button><button type="button" class="btn btn-sm btn-quiet" @click="importOpen = false">Cancel</button></div>
  </form>

  <section class="panel"><div class="table-wrap"><table class="tbl">
    <thead><tr><th>Domain (and subdomains)</th><th>Source</th><th>Note</th><th class="right">Allowed</th></tr></thead>
    <tbody>
    @forelse ($entries as $e)
      <tr @if (! $e->enabled) style="opacity:.5" @endif>
        <td class="mono">{{ $e->value }}</td>
        <td class="muted">{{ $e->source === 'seed' ? 'built-in' : $e->source }}</td>
        <td class="muted small">{{ $e->note }}</td>
        <td class="right nw">
          <form method="post" action="{{ route('allowlists.delete', $e) }}" style="display:inline" @submit="if (!confirm('Remove this domain from the template?')) $event.preventDefault()">
            @csrf @method('DELETE')
            <button type="submit" class="btn btn-sm btn-quiet" title="Remove" aria-label="Remove {{ $e->value }}" style="margin-right:8px"><svg class="i i-sm" aria-hidden="true"><use href="#i-trash"/></svg></button>
          </form>
          <form method="post" action="{{ route('allowlists.toggle', $e) }}" style="display:inline">
            @csrf
            <label class="switch" style="vertical-align:middle"><input type="checkbox" @checked($e->enabled) @change="$el.form.submit()" aria-label="Allow {{ $e->value }}"><i></i></label>
          </form>
        </td>
      </tr>
    @empty
      <tr><td colspan="4" class="muted" style="padding:18px 16px">No domains: a PC using only this template reaches nothing but the CCC.</td></tr>
    @endforelse
    </tbody>
  </table></div><div class="tbl-foot">Each template lists the asset and CDN hosts its sites need. A site on a blocklist stays blocked even if it is allowed here.</div></section>
</div></div>
@endsection
