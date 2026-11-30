@extends('layouts.app', ['activePage' => 'exams'])
@section('title', $exam->title)
@section('content')
<div class="doc" x-data><div class="optbar"><a class="btn btn-sm btn-quiet" href="{{ route('lms.exams.index') }}"><svg class="i i-sm" aria-hidden="true"><use href="#i-back"/></svg> Exams</a><span class="otitle">{{ $exam->title }}</span><span class="chip {{ ['draft' => 'plain', 'open' => 'ok', 'closed' => 'info'][$exam->status] ?? 'plain' }}">{{ ucfirst($exam->status) }}</span><span class="osub">{{ $entered }} {{ $entered === 1 ? 'student has' : 'students have' }} entered</span></div><div class="canvas ">
  @if ($errors->any())
  <div class="note warn" role="alert" style="margin:12px 20px"><span>{{ $errors->first() }}</span></div>
  @endif
  <section class="panel"><div class="panel-head"><h2 class="h2">Settings</h2>
    @if ($entered === 0)
    <form method="post" action="{{ route('lms.exams.destroy', $exam) }}" @submit="if (! confirm('Delete this exam and its questions?')) $event.preventDefault()">@csrf @method('DELETE')<button class="btn btn-sm btn-danger">Delete exam</button></form>
    @endif
  </div>
    <form class="panel-body stack" method="post" action="{{ route('lms.exams.update', $exam) }}">
      @csrf @method('PUT')
      @include('lms.manage._settings', ['form' => 'exam', 'frozen' => $entered > 0])
      <div><button class="btn btn-solid">Save settings</button></div>
    </form>
  </section>

  @unless ($editable)
  <div class="note" style="margin:12px 20px"><span>{{ $entered > 0 ? 'Students have already entered this exam, so its questions are frozen.' : 'Questions can be changed only while the exam is a draft.' }}</span></div>
  @endunless

  @foreach ($questions as $question)
    @include('lms.manage._question', ['question' => $question, 'number' => $loop->iteration])
  @endforeach

  @if ($editable)
  @php $mine = old('_form') === 'q-new'; $type = $mine ? old('type') : 'mcq'; @endphp
  <section class="panel" x-data="{ type: '{{ $type === 'code' ? 'code' : 'mcq' }}' }"><div class="panel-head"><h2 class="h2">New question</h2></div>
    <form class="panel-body stack" method="post" action="{{ route('lms.questions.store', $exam) }}">
      @csrf
      <input type="hidden" name="_form" value="q-new">
      <div class="form-grid">
        <label class="field"><span>Type</span><select class="select" name="type" x-model="type">
          <option value="mcq" @selected($type !== 'code')>Multiple choice</option>
          <option value="code" @selected($type === 'code')>Code</option>
        </select></label>
        <label class="field"><span>Marks</span><input class="input" type="number" name="points" min="0" max="999" step="0.01" value="{{ $mine ? old('points') : 1 }}" required></label>
        <label class="field" x-show="type === 'code'" x-cloak><span>Language</span><select class="select" name="language" :disabled="type !== 'code'">
          @foreach (\App\Lms\Models\Question::LANGUAGES as $language)
          <option value="{{ $language }}" @selected($mine && old('language') === $language)>{{ $language }}</option>
          @endforeach
        </select></label>
      </div>
      <label class="field"><span>Question text</span><textarea class="textarea" name="body" maxlength="10000" required>{{ $mine ? old('body') : '' }}</textarea></label>
      <label class="field" x-show="type === 'code'" x-cloak><span>Starter code (optional)</span><textarea class="textarea mono" name="starter_code" rows="6" maxlength="16000" spellcheck="false" :disabled="type !== 'code'">
{{ $mine ? old('starter_code') : '' }}</textarea></label>
      <div><button class="btn btn-solid">Add question</button> <span class="muted small">Options and test cases are added after the question.</span></div>
    </form>
  </section>
  @endif
</div></div>
@endsection
