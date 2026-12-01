@extends('layouts.app', ['activePage' => 'exams'])
@section('title', 'Review · '.$attempt->displayName())
@section('content')
@php
  $names = ['c' => 'C', 'cpp' => 'C++', 'python' => 'Python', 'java' => 'Java'];
  $fmt = fn ($n) => $n === null ? '—' : rtrim(rtrim(number_format((float) $n, 2, '.', ''), '0'), '.');
  $pcTime = fn ($ms) => $ms ? \Illuminate\Support\Carbon::createFromTimestampMs($ms)->setTimezone($tz)->format('H:i:s') : '—';
  $flagNames = ['seq_gap' => 'Seq gap', 'hash_mismatch' => 'Hash mismatch', 'doc_mismatch' => 'Document mismatch',
    'bulk_insert' => 'Bulk insert', 'bad_op' => 'Invalid edit', 'paste_not_blocked' => 'Paste not blocked'];
  $runStatus = ['ok' => 'OK', 'runtime_error' => 'Runtime error', 'compile_error' => 'Compile error', 'time_limit' => 'Time limit',
    'output_limit' => 'Output limit', 'killed' => 'Killed', 'runner_error' => 'Runner error'];
@endphp
{{-- LMS P6: one attempt for review. Shows exam work only (answers, code, edits, pastes, runs) and the XephyGuard
     alerts of the same PC; every view is audited. The automatic score is a suggestion; the teacher decides. --}}
<div class="doc" x-data id="lms-review"><div class="optbar"><a class="btn btn-sm btn-quiet" href="{{ route('lms.exams.results', $exam) }}"><svg class="i i-sm" aria-hidden="true"><use href="#i-back"/></svg> Results</a><span class="otitle">{{ $attempt->displayName() }}</span><span class="osub mono">{{ $attempt->roll }}@unless ($attempt->student) (not on the roster)@endunless · {{ $exam->title }}</span></div><div class="canvas ">
  @if ($errors->any())
  <div class="note warn" role="alert" style="margin:12px 20px"><span>{{ $errors->first() }}</span></div>
  @endif

  <section class="panel"><div class="panel-head"><h2 class="h2">Score</h2>
    @if ($attempt->submitted_at === null)<span class="chip plain">Still writing</span>
    @elseif ($attempt->grade_error)<span class="chip alert">{{ $attempt->grade_error }}</span>
    @elseif ($attempt->graded_at)<span class="chip ok">Graded {{ $attempt->graded_at->copy()->setTimezone($tz)->format('H:i') }}</span>
    @else<span class="chip watch">Grading…</span>@endif
  </div>
    <div class="panel-body stack" style="--gap:14px">
      <div class="row" style="gap:24px;flex-wrap:wrap">
        <div><div class="small muted">PC</div>{{ $attempt->pc?->name ?: ($attempt->pc?->hostname ?: '—') }}</div>
        <div><div class="small muted">Started</div>{{ $attempt->started_at->copy()->setTimezone($tz)->format('Y-m-d H:i:s') }}</div>
        <div><div class="small muted">Submitted</div>{{ $attempt->submitted_at?->copy()->setTimezone($tz)->format('Y-m-d H:i:s') ?? '—' }}</div>
        <div><div class="small muted">Automatic</div><span class="num">{{ $fmt($attempt->score) }} / {{ $fmt($max) }}</span></div>
        <div><div class="small muted">Counts</div><span class="num" style="font-weight:650">{{ $fmt($attempt->finalScore()) }}</span>@if ($attempt->teacher_score !== null) <span class="small muted">(teacher's)</span>@endif</div>
      </div>
      @if ($attempt->submitted_at !== null)
      <form method="post" action="{{ route('lms.exams.score', [$exam, $attempt]) }}" class="stack" style="--gap:10px">
        @csrf
        <div class="row" style="gap:12px;flex-wrap:wrap;align-items:flex-end">
          <label class="field" style="width:160px"><span>Teacher's score</span><input class="input num" type="number" name="teacher_score" min="0" step="0.01" value="{{ old('teacher_score', $attempt->teacher_score) }}" placeholder="{{ $fmt($attempt->score) }}"></label>
          <span class="small muted" style="padding-bottom:8px">Leave empty to use the automatic score.</span>
        </div>
        <label class="field"><span>Comment</span><textarea class="input" name="comment" rows="2" maxlength="2000">{{ old('comment', $attempt->comment) }}</textarea></label>
        <div class="row" style="gap:8px"><button class="btn btn-solid btn-sm">Save score</button></div>
      </form>
      @if ($exam->isCode())
      <form method="post" action="{{ route('lms.exams.grade', $exam) }}" @submit="if (! confirm('Grade this attempt again? Its test cases run again.')) $event.preventDefault()">@csrf<input type="hidden" name="attempt_id" value="{{ $attempt->id }}"><button class="btn btn-sm"><svg class="i i-sm" aria-hidden="true"><use href="#i-refresh"/></svg> Grade again</button></form>
      @endif
      @endif
    </div>
  </section>

  @foreach ($items as $item)
  @php $q = $item['question']; $answer = $item['answer']; @endphp
  <section class="panel" aria-labelledby="rq{{ $q->id }}">
    <div class="panel-head"><h2 class="h2" id="rq{{ $q->id }}">Question {{ $item['number'] }}</h2>
      <span class="chip plain num">{{ $fmt($answer?->auto_score) }} / {{ $fmt($item['max']) }}</span>
      @if ($q->type === 'code')<span class="chip plain">{{ $names[$item['language']] ?? 'No language' }}</span>@endif
    </div>
    <div class="panel-body stack" style="--gap:16px">
      <div style="white-space:pre-wrap;overflow-wrap:anywhere">{{ $q->body }}</div>

      @if ($q->type === 'mcq')
      <div class="stack" style="--gap:6px">
        @foreach ($q->options as $option)
        @php $chosen = $answer?->option_id === $option->id; @endphp
        <div class="row" style="gap:8px;padding:6px 10px;border:1px solid var(--border);border-radius:var(--r);{{ $chosen ? 'background:var(--surface-2)' : '' }}">
          <span style="white-space:pre-wrap;overflow-wrap:anywhere;margin-right:auto">{{ $option->body }}</span>
          @if ($option->is_correct)<span class="chip ok">Correct</span>@endif
          @if ($chosen)<span class="chip {{ $option->is_correct ? 'ok' : 'alert' }}">Chosen</span>@endif
        </div>
        @endforeach
        @if (! $answer?->option_id)<div class="small muted">No answer.</div>@endif
      </div>
      @else
      {{-- grade results --}}
      <div>
        <h3 class="h3">Test cases</h3>
        @if ($q->testCases->isEmpty())
        <div class="small muted">This question has no test cases, so it scores 0 until a teacher sets a score.</div>
        @else
        <div class="table-wrap"><table class="tbl">
          <thead><tr><th>#</th><th>Result</th><th>Status</th><th class="num">Points</th><th class="num">Time</th><th>Details</th></tr></thead>
          <tbody>
          @foreach ($item['tests'] as $n => $test)
          @php $run = $test['run']; @endphp
          <tr>
            <td class="nw">{{ $n + 1 }}@if ($test['case']->hidden) <span class="small muted">hidden</span>@endif</td>
            <td>@if (! $run)<span class="chip plain">Not run</span>@elseif ($run->passed)<span class="chip ok">Passed</span>@else<span class="chip alert">Failed</span>@endif</td>
            <td class="nw">{{ $run ? ($runStatus[$run->status] ?? $run->status) : '—' }}</td>
            <td class="num">{{ $fmt($test['case']->points) }}</td>
            <td class="num">{{ $run?->time_ms !== null ? $run->time_ms.' ms' : '—' }}</td>
            <td><details><summary class="small">Input and output</summary>
              <div class="stack small" style="--gap:6px;margin-top:6px">
                <div><div class="muted">Input</div><pre class="mono" style="white-space:pre-wrap;margin:0">{{ $test['case']->stdin }}</pre></div>
                <div><div class="muted">Expected</div><pre class="mono" style="white-space:pre-wrap;margin:0">{{ $test['case']->expected_stdout }}</pre></div>
                @if ($run)
                <div><div class="muted">Output</div><pre class="mono" style="white-space:pre-wrap;margin:0">{{ $run->stdout }}</pre></div>
                @if ($run->stderr !== null && $run->stderr !== '')<div><div class="muted">Errors</div><pre class="mono" style="white-space:pre-wrap;margin:0;color:var(--alert)">{{ $run->stderr }}</pre></div>@endif
                @endif
              </div></details></td>
          </tr>
          @endforeach
          </tbody>
        </table></div>
        @endif
      </div>

      {{-- final code, with the lines that came from pastes marked --}}
      @php
        $pastedLines = collect($item['pastes'])->flatMap(fn ($p) => $p['trace']['lines'])->unique()->flip();
      @endphp
      <div>
        <h3 class="h3">Final code</h3>
        @if ($item['final'] === '')
        <div class="small muted">No code was written.</div>
        @else
        <pre class="mono" style="margin:0;padding:8px 0;border:1px solid var(--border);border-radius:var(--r);overflow:auto;max-height:520px">@foreach (explode("\n", $item['final']) as $ln => $line)<span style="display:block;padding:0 10px;{{ $pastedLines->has($ln + 1) ? 'background:var(--watch-soft)' : '' }}"><span class="muted" style="display:inline-block;width:3.5em;user-select:none">{{ $ln + 1 }}</span>{{ $line }}</span>@endforeach</pre>
        @if ($pastedLines->isNotEmpty())<div class="small muted" style="margin-top:4px">Highlighted lines match a line of a paste.</div>@endif
        @endif
      </div>

      {{-- replay slider (js/lms-review.js) --}}
      <div class="stack" style="--gap:8px" data-replay="{{ $q->id }}">
        <h3 class="h3">Replay</h3>
        @if ($item['timeline']['frames'] === [])
        <div class="small muted">No edits were recorded.</div>
        @else
        <script type="application/json" data-replay-data>{!! json_encode($item['timeline'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) !!}</script>
        <div class="row" style="gap:8px;flex-wrap:wrap">
          <button type="button" class="btn btn-sm" data-step="-1" aria-label="Previous edit">‹</button>
          <input type="range" min="0" max="{{ count($item['timeline']['frames']) }}" value="{{ count($item['timeline']['frames']) }}" step="1" data-slider style="flex:1;min-width:200px" aria-label="Replay position">
          <button type="button" class="btn btn-sm" data-step="1" aria-label="Next edit">›</button>
          <span class="small mono" data-replay-label role="status" aria-live="polite"></span>
        </div>
        @if ($item['timeline']['cut'])<div class="small muted">Only the first {{ \App\Lms\Services\AttemptReview::MAX_FRAMES }} edits are shown.</div>@endif
        <pre class="mono" data-replay-doc style="margin:0;padding:8px 10px;border:1px solid var(--border);border-radius:var(--r);overflow:auto;max-height:420px;white-space:pre"></pre>
        @endif
      </div>

      <div>
        <h3 class="h3">Pastes ({{ count($item['pastes']) }})</h3>
        @forelse ($item['pastes'] as $paste)
        <details style="border-top:1px solid var(--border);padding:6px 0">
          <summary class="small">{{ $pcTime($paste['t']) }} · {{ $paste['via'] ?? 'paste' }} · {{ ($paste['source'] ?? '') === 'internal' ? 'copied inside the exam editor' : 'from outside the editor' }} · {{ $paste['chars'] ?? 0 }} chars, {{ $paste['lines'] ?? 0 }} lines
            @if (! empty($paste['blocked']))<span class="chip plain">blocked</span>@endif
            · @if ($paste['trace']['total'] === 0)<span class="muted">too short to trace</span>@else {{ $paste['trace']['kept'] }} of {{ $paste['trace']['total'] }} lines in the final code @if ($paste['trace']['lines'] !== [])(line {{ implode(', ', $paste['trace']['lines']) }})@endif @endif
          </summary>
          <pre class="mono" style="white-space:pre-wrap;margin:6px 0 0;padding:8px 10px;background:var(--surface-2);border-radius:var(--r)">{{ $paste['text'] ?? '' }}</pre>
        </details>
        @empty
        <div class="small muted">No pastes.</div>
        @endforelse
      </div>

      <div>
        <h3 class="h3">Runs by the student ({{ count($item['runs']) }})</h3>
        @forelse ($item['runs'] as $run)
        <details style="border-top:1px solid var(--border);padding:6px 0">
          <summary class="small">{{ $run->created_at->copy()->setTimezone($tz)->format('H:i:s') }} · {{ $names[$run->language] ?? $run->language }} · {{ $runStatus[$run->status] ?? ($run->status ?? ($run->exit_code === 0 ? 'OK' : 'exit '.$run->exit_code)) }}@if ($run->time_ms !== null) · {{ $run->time_ms }} ms @endif</summary>
          <div class="stack small" style="--gap:6px;margin-top:6px">
            @if ($run->stdin !== null && $run->stdin !== '')<div><div class="muted">Input</div><pre class="mono" style="white-space:pre-wrap;margin:0">{{ $run->stdin }}</pre></div>@endif
            <div><div class="muted">Output</div><pre class="mono" style="white-space:pre-wrap;margin:0">{{ $run->stdout }}</pre></div>
            @if ($run->stderr !== null && $run->stderr !== '')<div><div class="muted">Errors</div><pre class="mono" style="white-space:pre-wrap;margin:0;color:var(--alert)">{{ $run->stderr }}</pre></div>@endif
          </div>
        </details>
        @empty
        <div class="small muted">The student did not run the code.</div>
        @endforelse
      </div>

      <div>
        <h3 class="h3">Flags ({{ count($item['flags']) }})</h3>
        @forelse ($item['flags'] as $flag)
        <div class="small" style="border-top:1px solid var(--border);padding:4px 0"><span class="chip watch">{{ $flagNames[$flag['type'] ?? ''] ?? ($flag['type'] ?? 'flag') }}</span> tick {{ $flag['seq'] ?? '?' }}@if (isset($flag['chars'])) · {{ $flag['chars'] }} chars @endif @if (isset($flag['kind'])) · {{ $flag['kind'] }} @endif</div>
        @empty
        <div class="small muted">No flags: the server's replay matched the editor.</div>
        @endforelse
      </div>
      @endif
    </div>
  </section>
  @endforeach

  <section class="panel"><div class="panel-head"><h2 class="h2">XephyGuard alerts on this PC</h2><span class="small muted">{{ $exam->lab_session_id ? 'In the exam\'s lab session' : 'Between start and submit' }}</span></div>
    @if ($alerts->isEmpty())
    <div class="panel-body small muted">{{ $attempt->pc_id ? 'No alerts.' : 'The student signed in from a PC the CCC does not know, so there are no alerts to show.' }}</div>
    @else
    <div class="table-wrap"><table class="tbl">
      <thead><tr><th>Time</th><th>Severity</th><th>Alert</th><th>Rule</th></tr></thead>
      <tbody>
      @foreach ($alerts as $alert)
      <tr>
        <td class="nw">{{ $alert->occurred_at?->copy()->setTimezone($tz)->format('H:i:s') }}</td>
        <td><span class="chip {{ ['critical' => 'alert', 'high' => 'alert', 'medium' => 'watch'][$alert->severity] ?? 'plain' }}">{{ ucfirst((string) $alert->severity) }}</span></td>
        <td><a href="{{ route('alerts.show', $alert) }}">{{ $alert->title }}</a></td>
        <td class="mono small">{{ $alert->rule_id }}</td>
      </tr>
      @endforeach
      </tbody>
    </table></div>
    @endif
  </section>
</div></div>
<script defer src="js/lms-review.js?v={{ filemtime(public_path('js/lms-review.js')) }}"></script>
@endsection
