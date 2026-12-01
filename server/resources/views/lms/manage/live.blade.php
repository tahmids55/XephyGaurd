@extends('layouts.app', ['activePage' => 'exams'])
@section('title', 'Live · '.$exam->title)
@section('content')
{{-- LMS P5 live control. The grid is drawn by js/lms-live.js from live.json (polled every 5 s, and at once on
     a push on the exam's channel). Every control is audited and refused for submitted students. --}}
<div class="doc" id="lms-live"
  data-feed-url="{{ route('lms.exams.live.json', $exam, false) }}"
  data-lock-url="{{ route('lms.exams.lock', $exam, false) }}"
  data-extend-url="{{ route('lms.exams.extend', $exam, false) }}"
  data-submit-url="{{ route('lms.exams.force_submit', $exam, false) }}"
  data-move-url="{{ route('lms.exams.move', $exam, false) }}"
  data-review-base="{{ url('/lms/exams/'.$exam->id.'/review') }}/"
  data-live-channel="lms.exam.{{ $exam->id }}"
  data-tz="{{ $tz }}"><div class="optbar"><a class="btn btn-sm btn-quiet" href="{{ route('lms.exams.show', $exam) }}"><svg class="i i-sm" aria-hidden="true"><use href="#i-back"/></svg> Exam</a><span class="otitle">{{ $exam->title }}</span><span class="chip {{ ['draft' => 'plain', 'open' => 'ok', 'closed' => 'info'][$exam->status] ?? 'plain' }}">{{ ucfirst($exam->status) }}</span><span class="osub" data-live-summary></span><a class="btn btn-sm" style="margin-left:auto" href="{{ route('lms.exams.results', $exam) }}"><svg class="i i-sm" aria-hidden="true"><use href="#i-report"/></svg> Results</a></div><div class="canvas ">
  <section class="panel">
    <div class="panel-head" style="flex-wrap:wrap;gap:8px">
      <h2 class="h2" style="margin-right:auto">Students</h2>
      <span class="small muted" data-live-note role="status" aria-live="polite"></span>
      <button type="button" class="btn btn-sm" data-all="lock"><svg class="i i-sm" aria-hidden="true"><use href="#i-lock"/></svg> Lock all</button>
      <button type="button" class="btn btn-sm" data-all="unlock">Unlock all</button>
      <label class="row" style="gap:6px"><span class="small">Extend all by</span>
        <input class="input input-sm num" type="number" min="1" max="{{ \App\Lms\Services\AttemptControl::MAX_EXTEND_MIN }}" value="5" style="width:64px" data-extend-minutes aria-label="Minutes to add"><span class="small">min</span></label>
      <button type="button" class="btn btn-sm" data-all="extend"><svg class="i i-sm" aria-hidden="true"><use href="#i-clock"/></svg> Extend</button>
      <button type="button" class="btn btn-sm btn-danger" data-all="submit">Submit all</button>
    </div>
    <div class="table-wrap"><table class="tbl">
      <thead><tr><th>Student</th><th>PC</th><th>State</th><th>Time left</th><th>Last activity</th><th class="num">Pastes</th><th class="num">Flags</th><th>Actions</th></tr></thead>
      <tbody data-live-rows><tr><td colspan="8" class="muted" style="padding:18px 16px">Loading…</td></tr></tbody>
    </table></div>
    <div class="panel-body small muted">Flags come from the server's replay of each code editor (seq gap, hash mismatch, bulk insert…): they are for review, not a penalty. A lock does not stop the clock: extend the time to give minutes back.</div>
  </section>
</div></div>
<script type="application/json" id="lms-live-data">{!! json_encode($grid, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) !!}</script>
<script defer src="js/lms-live.js?v={{ filemtime(public_path('js/lms-live.js')) }}"></script>
@vite('resources/js/lms/live.js')
@endsection
