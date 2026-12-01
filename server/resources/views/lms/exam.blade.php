@php $open = $attempt->submitted_at === null; @endphp
<!doctype html>
<html lang="en"@if ($open && $attempt->exam->isCode()) class="lms-ide-page"@endif>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<base href="/">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>{{ $attempt->exam->title }} · XephyGuard</title>
<link rel="icon" href="favicon.ico">
<script src="js/theme.js"></script>
<link rel="stylesheet" href="css/xg.css">
@if ($open)
{{-- P5: the teacher's lock / extra time / submit reach this page on its own channel (and by polling) --}}
<meta name="reverb-key" content="{{ config('reverb.apps.apps.0.key') }}">
<script defer src="js/lms-exam.js?v={{ filemtime(public_path('js/lms-exam.js')) }}"></script>
@vite('resources/js/lms/live.js')
@if ($editors)
<script type="application/json" id="lms-editors">{!! json_encode($editors, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) !!}</script>
@vite('resources/js/lms/editor.js')
@endif
@endif
</head>
<body>
@if (! $open)
<div class="backdrop"><div class="window">
  <div class="window-body stack" style="--gap:18px">
    <div style="font-size:20px;font-weight:650;letter-spacing:-.015em">{{ $attempt->exam->title }}</div>
    <div>{{ $attempt->student->name }} · {{ $attempt->student->student_number }}</div>
    <div class="note" role="status"><span>Your answers were submitted at <time datetime="{{ $attempt->submitted_at->toIso8601String() }}">{{ $attempt->submitted_at->copy()->setTimezone($tz)->format('Y-m-d H:i T') }}</time>. Nothing more can be changed.</span></div>
    <form method="post" action="{{ route('lms.logout') }}">@csrf<button class="btn btn-block">Sign out</button></form>
  </div>
</div></div>
@elseif ($attempt->exam->isCode())
@include('lms._ide')
@else
<div class="backdrop" style="place-items:start center">
<main class="window xl" id="lms-exam" style="overflow:visible"
  data-answer-url="{{ route('lms.answers.save', $attempt->id, false) }}"
  data-submit-url="{{ route('lms.submit', $attempt->id, false) }}"
  data-login-url="{{ route('lms.login', [], false) }}"
  data-state-url="{{ route('lms.state', $attempt->id, false) }}"
  data-attempt="{{ $attempt->id }}"
  data-live-channel="lms.attempt.{{ $attempt->id }}"
  data-live-auth="{{ route('lms.broadcasting.auth', [], false) }}"
  data-locked="{{ $attempt->locked ? '1' : '0' }}"
  data-remaining="{{ $attempt->remainingSeconds() }}">
  @include('lms._lock')
  <div class="panel-head" style="position:sticky;top:0;z-index:5;background:var(--surface);border-radius:14px 14px 0 0;flex-wrap:wrap;padding:12px 28px">
    <div style="margin-right:auto">
      <div class="h2">{{ $attempt->exam->title }}</div>
      <div class="small muted">{{ $attempt->student->name }} · {{ $attempt->student->student_number }} · ends <time datetime="{{ $attempt->deadline_at->toIso8601String() }}">{{ $attempt->deadline_at->copy()->setTimezone($tz)->format('H:i T') }}</time></div>
    </div>
    <span class="chip plain" data-save-status role="status" aria-live="polite">Answers save automatically</span>
    <span class="chip solid mono num" data-clock role="timer" aria-label="Time left">--:--</span>
  </div>
  <noscript><div class="note warn" role="alert" style="margin:16px 28px 0"><span>This exam needs JavaScript: without it your answers are not saved.</span></div></noscript>
  @if ($errors->any())
  <div class="note warn" role="alert" style="margin:16px 28px 0"><span>{{ $errors->first() }}</span></div>
  @endif
  <div class="window-body stack" style="--gap:22px">
    @if ($attempt->exam->negative_mark > 0)
    <div class="note"><span>Each wrong answer loses {{ $attempt->exam->negative_mark }} {{ $attempt->exam->negative_mark == 1 ? 'mark' : 'marks' }}. A question left unanswered loses nothing.</span></div>
    @endif
    @forelse ($questions as $question)
    <section class="stack" style="--gap:10px;border-top:1px solid var(--border);padding-top:16px" aria-labelledby="q{{ $question->id }}">
      <div class="row" style="justify-content:space-between"><span class="h2" id="q{{ $question->id }}">Question {{ $loop->iteration }}</span><span class="chip plain">{{ $question->points }} {{ $question->points == 1 ? 'mark' : 'marks' }}</span></div>
      <div style="white-space:pre-wrap;overflow-wrap:anywhere">{{ $question->body }}</div>
      @if ($question->type === 'mcq')
      <div class="stack" style="--gap:6px" role="radiogroup" aria-labelledby="q{{ $question->id }}">
        @foreach ($question->options as $option)
        <label class="check" style="align-items:flex-start;padding:8px 10px;border:1px solid var(--border);border-radius:var(--r);cursor:pointer">
          <input type="radio" name="q{{ $question->id }}" value="{{ $option->id }}" data-question="{{ $question->id }}" autocomplete="off" style="margin-top:3px" @checked((int) $chosen->get($question->id) === $option->id)>
          <span style="white-space:pre-wrap;overflow-wrap:anywhere">{{ $option->body }}</span>
        </label>
        @endforeach
      </div>
      <div><button type="button" class="btn btn-sm btn-quiet" data-clear="{{ $question->id }}">Clear answer</button></div>
      @endif
    </section>
    @empty
    <div class="note"><span>This exam has no questions. Tell your teacher.</span></div>
    @endforelse
    <form method="post" action="{{ route('lms.submit', $attempt->id) }}" data-submit-form>@csrf<button class="btn btn-solid btn-block">Submit exam</button></form>
    <form method="post" action="{{ route('lms.logout') }}">@csrf<button class="btn btn-block btn-quiet">Sign out (the timer keeps running)</button></form>
  </div>
</main>
</div>
@endif
</body>
</html>
