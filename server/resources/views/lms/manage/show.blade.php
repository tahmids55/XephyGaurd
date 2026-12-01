@extends('layouts.app', ['activePage' => 'exams'])
@section('title', $exam->title)
@section('content')
@php
  $names = ['c' => 'C', 'cpp' => 'C++', 'python' => 'Python', 'java' => 'Java'];
@endphp
{{-- One "Save all" (js/lms-builder.js) sends every changed panel: settings, questions, options, test cases and the
     new questions below, then reloads. Delete buttons act at once. --}}
<div class="doc" x-data data-builder data-type="{{ $exam->type }}"
  data-question-url="{{ route('lms.questions.store', $exam) }}"><div class="optbar"><a class="btn btn-sm btn-quiet" href="{{ route('lms.exams.index') }}"><svg class="i i-sm" aria-hidden="true"><use href="#i-back"/></svg> Exams</a><span class="otitle">{{ $exam->title }}</span><span class="chip {{ ['draft' => 'plain', 'open' => 'ok', 'closed' => 'info'][$exam->status] ?? 'plain' }}">{{ ucfirst($exam->status) }}</span>@if ($exam->status !== 'closed' && ! $exam->hasStarted())<span class="chip watch" data-starts-in="{{ $exam->secondsToStart() }}"></span>@endif @if ($exam->isOpen() && $exam->hasEnded())<span class="chip plain" title="Students already writing can finish. To let new students in, extend the time or change the start time.">Time over at {{ $exam->endsAt()->copy()->setTimezone($tz)->format('H:i') }}: no new sign-ins</span>@endif<span class="osub">{{ $entered }} {{ $entered === 1 ? 'student has' : 'students have' }} entered</span>@if ($exam->isOpen())<form class="row" style="gap:6px;flex-wrap:nowrap" method="post" action="{{ route('lms.exams.extend', $exam) }}" data-immediate @submit="if (! confirm('Make this exam ' + $el.minutes.value + ' min longer? Everyone still writing gets the time, and so does anyone who signs in later.')) $event.preventDefault()">@csrf<input class="input input-sm num" type="number" name="minutes" min="1" max="{{ \App\Lms\Services\AttemptControl::MAX_EXTEND_MIN }}" value="10" style="width:64px" aria-label="Minutes to add" required><button class="btn btn-sm" title="Every student still writing gets these minutes, and the exam ends later"><svg class="i i-sm" aria-hidden="true"><use href="#i-clock"/></svg> Extend time</button></form>@endif @if ($exam->status !== 'closed' && ($exam->status === 'draft' || ! $exam->hasStarted()))<form method="post" action="{{ route('lms.exams.start', $exam) }}" data-immediate style="margin-left:auto" @submit="if (! confirm(@js($exam->status === 'draft' ? 'Open this exam and let students sign in now?' : 'Start this exam now? Students can sign in at once.'))) $event.preventDefault()">@csrf<button class="btn btn-sm btn-solid">Start now</button></form>@endif<a class="btn btn-sm" @if ($exam->status === 'closed' || ($exam->status !== 'draft' && $exam->hasStarted())) style="margin-left:auto" @endif href="{{ route('lms.exams.live', $exam) }}"><svg class="i i-sm" aria-hidden="true"><use href="#i-live"/></svg> Live view</a><a class="btn btn-sm" href="{{ route('lms.exams.results', $exam) }}"><svg class="i i-sm" aria-hidden="true"><use href="#i-report"/></svg> Results</a></div><div class="canvas ">
  @if ($errors->any())
  <div class="note warn" role="alert" style="margin:12px 20px"><span>{{ $errors->first() }}</span></div>
  @endif
  <section class="panel"><div class="panel-head"><h2 class="h2">Settings</h2>
    @if ($entered === 0)
    <form method="post" action="{{ route('lms.exams.destroy', $exam) }}" data-immediate @submit="if (! confirm('Delete this exam and its questions?')) $event.preventDefault()">@csrf @method('DELETE')<button class="btn btn-sm btn-danger">Delete exam</button></form>
    @endif
  </div>
    <form class="panel-body stack" method="post" action="{{ route('lms.exams.update', $exam) }}" data-save="settings" data-label="Settings">
      @csrf @method('PUT')
      @include('lms.manage._settings', ['form' => 'exam', 'frozen' => $entered > 0, 'typeLocked' => $questions->isNotEmpty()])
    </form>
  </section>

  @unless ($editable)
  <div class="note" style="margin:12px 20px"><span>{{ $entered > 0 ? 'Students have already entered this exam, so its questions are frozen.' : 'Questions can be changed only while the exam is a draft.' }}</span></div>
  @endunless

  @foreach ($questions as $question)
    @include('lms.manage._question', ['question' => $question, 'number' => $loop->iteration])
  @endforeach

  @if ($editable)
  <section class="panel"><div class="panel-head"><h2 class="h2">New questions</h2><span class="muted small">Add as many as you need, then press Save all.</span></div>
    <div class="panel-body stack" style="--gap:14px">
      <div class="stack" style="--gap:14px" data-drafts data-start="{{ $questions->count() }}"></div>
      <div><button type="button" class="btn" data-add-draft>+ Add question</button></div>
    </div>
  </section>

  {{-- copied by js/lms-builder.js; the [data-code] / [data-mcq] parts follow the exam type --}}
  <template id="q-draft">
    <div class="stack" data-draft style="--gap:10px;border:1px dashed var(--border-2);border-radius:var(--r);padding:14px">
      <div class="row" style="justify-content:space-between"><strong data-draft-title>New question</strong><button type="button" class="btn btn-sm btn-quiet" data-remove="[data-draft]">Remove</button></div>
      <div class="form-grid">
        <label class="field"><span>Marks</span><input class="input" type="number" data-f="points" min="0" max="999" step="0.01" value="1"></label>
        <label class="field" data-code><span>{{ $exam->language_choice ? 'Language of the starter code' : 'Language' }}</span><select class="select" data-f="language">
          @foreach (\App\Lms\Models\Question::LANGUAGES as $language)
          <option value="{{ $language }}">{{ $names[$language] }}</option>
          @endforeach
        </select></label>
      </div>
      <label class="field"><span>Question text</span><textarea class="textarea" data-f="body" maxlength="10000"></textarea></label>
      <label class="field" data-code><span>Starter code (optional)</span><textarea class="textarea mono" data-f="starter_code" rows="5" maxlength="16000" spellcheck="false"></textarea></label>
      <div class="stack" style="--gap:8px" data-code>
        <div class="label">Test cases (run when the exam is graded)</div>
        <div class="stack" style="--gap:8px" data-cases></div>
        <div><button type="button" class="btn btn-sm" data-add-case>+ Add test case</button></div>
      </div>
      <div class="stack" style="--gap:8px" data-mcq>
        <div class="label">Options (mark the one correct answer)</div>
        <div class="stack" style="--gap:6px" data-options></div>
        <div><button type="button" class="btn btn-sm" data-add-option>+ Add option</button></div>
      </div>
    </div>
  </template>
  <template id="q-draft-case">
    <div class="stack" data-case style="--gap:8px;border:1px solid var(--border);border-radius:var(--r);padding:12px">
      <div class="form-grid">
        <label class="field"><span>Input (stdin)</span><textarea class="textarea mono" data-f="stdin" maxlength="16000" spellcheck="false"></textarea></label>
        <label class="field"><span>Expected output (stdout)</span><textarea class="textarea mono" data-f="expected_stdout" maxlength="65535" spellcheck="false"></textarea></label>
      </div>
      <div class="row">
        <label class="check"><span>Marks</span> <input class="input input-sm" style="width:90px" type="number" data-f="points" min="0" max="999" step="0.01" value="1"></label>
        <label class="check"><input type="checkbox" data-f="hidden" checked> Hidden from students</label>
        <button type="button" class="btn btn-sm btn-quiet" data-remove="[data-case]">Remove test case</button>
      </div>
    </div>
  </template>
  <template id="q-draft-option">
    <div class="row" data-option style="flex-wrap:nowrap">
      <input class="input" style="flex:1" data-f="body" maxlength="2000" placeholder="Option text" aria-label="Option text">
      <label class="check nw"><input type="radio" data-f="is_correct"> Correct</label>
      <button type="button" class="btn btn-sm btn-quiet" data-remove="[data-option]">Remove</button>
    </div>
  </template>
  @endif

  <div class="savebar" style="margin-top:12px;flex-wrap:wrap">
    <span class="small muted" data-save-note role="status" aria-live="polite">No unsaved changes.</span>
    <span style="flex:1"></span>
    <button type="button" class="btn btn-solid" data-save-all>Save all</button>
  </div>
</div></div>
<script defer src="js/lms-time.js?v={{ filemtime(public_path('js/lms-time.js')) }}"></script>
<script defer src="js/lms-builder.js?v={{ filemtime(public_path('js/lms-builder.js')) }}"></script>
@endsection
