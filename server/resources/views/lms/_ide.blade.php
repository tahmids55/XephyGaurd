{{-- Code playground exam: one question at a time, statement on the left, Monaco editor with input/output on the right. --}}
@php
  $names = ['c' => 'C', 'cpp' => 'C++', 'python' => 'Python', 'java' => 'Java'];
  $files = ['c' => 'main.c', 'cpp' => 'main.cpp', 'python' => 'main.py', 'java' => 'Main.java'];
  $exam = $attempt->exam;
@endphp
<div class="ide" id="lms-exam"
  data-answer-url="{{ route('lms.answers.save', $attempt->id, false) }}"
  data-submit-url="{{ route('lms.submit', $attempt->id, false) }}"
  data-login-url="{{ route('lms.login', [], false) }}"
  data-events-url="{{ route('lms.events', $attempt->id, false) }}"
  data-run-url="{{ route('lms.run', $attempt->id, false) }}"
  data-language-url="{{ route('lms.language', $attempt->id, false) }}"
  data-paste-policy="{{ $exam->paste_policy }}"
  data-state-url="{{ route('lms.state', $attempt->id, false) }}"
  data-attempt="{{ $attempt->id }}"
  data-live-channel="lms.attempt.{{ $attempt->id }}"
  data-live-auth="{{ route('lms.broadcasting.auth', [], false) }}"
  data-locked="{{ $attempt->locked ? '1' : '0' }}"
  data-remaining="{{ $attempt->remainingSeconds() }}">
  @include('lms._lock')
  <header class="ide-top">
    <div class="ide-title">
      <div class="ide-exam">{{ $exam->title }}</div>
      <div class="ide-who">{{ $attempt->student->name }} · {{ $attempt->student->student_number }} · ends <time datetime="{{ $attempt->deadline_at->toIso8601String() }}">{{ $attempt->deadline_at->copy()->setTimezone($tz)->format('H:i T') }}</time></div>
    </div>
    @if ($errors->any())
    <span class="chip alert" role="alert">{{ $errors->first() }}</span>
    @endif
    <span class="chip plain" data-save-status role="status" aria-live="polite">Your code saves automatically</span>
    <span class="chip solid mono num" data-clock role="timer" aria-label="Time left">--:--</span>
    <form method="post" action="{{ route('lms.submit', $attempt->id) }}" data-submit-form>@csrf<button class="btn btn-solid btn-sm">Submit exam</button></form>
    <form method="post" action="{{ route('lms.logout') }}">@csrf<button class="btn btn-sm btn-quiet" title="The timer keeps running">Sign out</button></form>
  </header>
  <noscript><div class="note warn" role="alert" style="margin:12px"><span>This exam needs JavaScript: without it your code is not saved.</span></div></noscript>

  @if ($questions->isEmpty())
  <div class="note" style="margin:16px"><span>This exam has no questions. Tell your teacher.</span></div>
  @else
  <nav class="ide-tabs" role="tablist" aria-label="Questions">
    @foreach ($questions as $question)
    <button type="button" role="tab" id="tab{{ $question->id }}" aria-controls="q{{ $question->id }}" aria-selected="{{ $loop->first ? 'true' : 'false' }}" data-tab="{{ $question->id }}">Question {{ $loop->iteration }} <span class="ide-marks">{{ $question->points }} {{ $question->points == 1 ? 'mark' : 'marks' }}</span></button>
    @endforeach
  </nav>

  @foreach ($questions as $question)
  @php $state = $editors[$question->id]; @endphp
  <section class="ide-q" id="q{{ $question->id }}" role="tabpanel" aria-labelledby="tab{{ $question->id }}" data-panel="{{ $question->id }}" @if (! $loop->first) hidden @endif>
    <aside class="ide-statement">
      <div class="ide-pane-head">Question {{ $loop->iteration }}</div>
      <div class="ide-statement-body">{{ $question->body }}</div>
      @if ($exam->paste_policy === 'block_log')
      <div class="ide-hint">Pasting is turned off for this exam.</div>
      @endif
    </aside>
    <div class="ide-work">
      <div class="ide-toolbar">
        <span class="ide-file mono" data-file="{{ $question->id }}">{{ $files[$state['language']] ?? 'main' }}</span>
        @if (count($state['languages']) > 1)
        <label class="ide-lang"><span class="sr-only">Language</span>
          <select class="select input-sm" data-language="{{ $question->id }}">
            @foreach ($state['languages'] as $language)
            <option value="{{ $language }}" @selected($language === $state['language'])>{{ $names[$language] ?? $language }}</option>
            @endforeach
          </select></label>
        @else
        <span class="chip plain">{{ $names[$state['language']] ?? 'No language' }}</span>
        @endif
        <span class="ide-spacer"></span>
        <button type="button" class="btn btn-sm btn-solid ide-run" data-run="{{ $question->id }}" title="Run (Ctrl+Enter)"><svg viewBox="0 0 16 16" width="12" height="12" aria-hidden="true"><path d="M4 2.5v11l9-5.5z" fill="currentColor"/></svg> Run</button>
      </div>
      <div class="ide-editor" data-editor="{{ $question->id }}" aria-label="Code for question {{ $loop->iteration }}"></div>
      <div class="ide-io">
        <label class="ide-pane"><span class="ide-pane-head">Input</span>
          <textarea class="ide-stdin mono" data-stdin="{{ $question->id }}" spellcheck="false" autocomplete="off" placeholder="Input for your program (stdin)"></textarea></label>
        <div class="ide-pane"><div class="ide-pane-head">Output <span class="ide-run-status" data-run-status="{{ $question->id }}" role="status" aria-live="polite"></span></div>
          <pre class="ide-output mono idle" data-run-output="{{ $question->id }}" tabindex="0">Run your code to see its output here.</pre></div>
      </div>
    </div>
  </section>
  @endforeach
  @endif
</div>
