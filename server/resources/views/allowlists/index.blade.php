@extends('layouts.app', ['activePage' => 'allowlists.html'])
@section('title', 'Allowlists')
@section('content')
<div class="doc" x-data="{ createOpen: {{ $errors->any() ? 'true' : 'false' }} }"><div class="optbar"><span class="otitle">Allowlists</span><span class="osub">Named sets of websites a PC may reach in allowlist mode; everything else is refused.</span><span class="grow"></span><button type="button" class="btn btn-sm btn-solid" @click="createOpen = !createOpen"><svg class="i i-sm" aria-hidden="true"><use href="#i-plus"/></svg> New template</button></div><div class="canvas">
  <div class="note" style="margin-bottom:16px"><svg class="i i-sm" aria-hidden="true"><use href="#i-info"/></svg><span>Planned feature: profiles can pick templates (Profiles page), but allowlists are not enforced yet, so they do not change what any PC can reach.</span></div>
  @if ($errors->any())
  <div class="note warn" style="margin-bottom:16px"><svg class="i i-sm" aria-hidden="true"><use href="#i-warn"/></svg><span>{{ $errors->first() }}</span></div>
  @endif

  <form method="post" action="{{ route('allowlists.store') }}" class="panel panel-pad stack" x-show="createOpen" x-cloak style="max-width:none;margin-bottom:16px">
    @csrf
    <div><h2 class="h2">New template</h2><p class="muted small" style="margin-top:2px">The short name is how profiles refer to the template; it cannot be changed later.</p></div>
    <div class="form-grid">
      <label class="field"><span>Name</span><input name="name" class="input" maxlength="96" value="{{ old('name') }}" placeholder="Course website" required></label>
      <label class="field"><span>Short name</span><input name="slug" class="input mono" maxlength="48" pattern="[a-z0-9][a-z0-9\-]{0,47}" value="{{ old('slug') }}" placeholder="course-website" required></label>
    </div>
    <label class="field"><span>Description</span><input name="description" class="input" maxlength="1000" value="{{ old('description') }}" placeholder="What students may use it for"></label>
    <div class="row"><button type="submit" class="btn btn-sm btn-solid">Create template</button><button type="button" class="btn btn-sm btn-quiet" @click="createOpen = false">Cancel</button></div>
  </form>

  <section class="panel"><div class="table-wrap"><table class="tbl">
    <thead><tr><th>Template</th><th>Short name</th><th class="right">Domains</th><th>Source</th></tr></thead>
    <tbody>
    @forelse ($templates as $t)
      <tr>
        <td><a href="{{ route('allowlists.show', $t) }}" style="font-weight:500">{{ $t->name }}</a>@if ($t->description)<div class="tiny muted">{{ $t->description }}</div>@endif</td>
        <td class="mono small">{{ $t->slug }}</td>
        <td class="right nw">@if ($t->entries_count === 0)<span class="muted">none (CCC only)</span>@else{{ $t->enabled_count }}@if ($t->enabled_count !== $t->entries_count)<span class="muted"> of {{ $t->entries_count }}</span>@endif @endif</td>
        <td>@if ($t->builtin)<span class="chip">Built-in</span>@if ($t->edited) <span class="chip watch" title="Changed here; seed updates no longer apply">Edited</span>@endif @else<span class="chip">Staff</span>@endif</td>
      </tr>
    @empty
      <tr><td colspan="4" class="muted" style="padding:18px 16px">No templates yet. Run the bootstrap to add the built-in ones, or create one.</td></tr>
    @endforelse
    </tbody>
  </table></div><div class="tbl-foot">An entry allows that domain and all its subdomains. The CCC (and the exam pages on it) is always reachable.</div></section>
</div></div>
@endsection
