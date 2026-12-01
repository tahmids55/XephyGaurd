@extends('layouts.app', ['activePage' => 'exams'])
@section('title', 'Results · '.$exam->title)
@section('content')
{{-- LMS P6: every student's automatic score, the teacher's override and the score that counts. Scores are
     suggestions for review; nothing here penalises a student by itself. --}}
<div class="doc" x-data><div class="optbar"><a class="btn btn-sm btn-quiet" href="{{ route('lms.exams.show', $exam) }}"><svg class="i i-sm" aria-hidden="true"><use href="#i-back"/></svg> Exam</a><span class="otitle">Results · {{ $exam->title }}</span><span class="osub">{{ $attempts->count() }} entered · {{ $attempts->whereNotNull('submitted_at')->count() }} submitted · out of {{ rtrim(rtrim(number_format($max, 2, '.', ''), '0'), '.') }}</span>
  <a class="btn btn-sm" style="margin-left:auto" href="{{ route('lms.exams.live', $exam) }}"><svg class="i i-sm" aria-hidden="true"><use href="#i-live"/></svg> Live view</a>
  <a class="btn btn-sm" href="{{ route('lms.exams.results.csv', $exam) }}"><svg class="i i-sm" aria-hidden="true"><use href="#i-download"/></svg> Export CSV</a>
  @if ($exam->isCode())
  <form method="post" action="{{ route('lms.exams.grade', $exam) }}" @submit="if (! confirm('Grade every submitted attempt again? Their test cases run again.')) $event.preventDefault()">@csrf<button class="btn btn-sm"><svg class="i i-sm" aria-hidden="true"><use href="#i-refresh"/></svg> Grade all again</button></form>
  @endif
</div><div class="canvas ">
  @if ($errors->any())
  <div class="note warn" role="alert" style="margin:12px 20px"><span>{{ $errors->first() }}</span></div>
  @endif
  <section class="panel"><div class="table-wrap"><table class="tbl">
    <thead><tr><th>Student</th><th>PC</th><th>Submitted</th><th>Grading</th><th class="num">Automatic</th><th class="num">Teacher</th><th class="num">Counts</th><th class="num">Pastes</th><th class="num">Flags</th><th></th></tr></thead>
    <tbody>
      @forelse ($attempts as $attempt)
      @php $count = $counts->get($attempt->id); @endphp
      <tr>
        <td class="name">{{ $attempt->student?->name }} <span class="small muted mono">{{ $attempt->student?->student_number }}</span></td>
        <td class="nw">{{ $attempt->pc?->name ?: ($attempt->pc?->hostname ?: '—') }}</td>
        <td class="nw">{{ $attempt->submitted_at?->copy()->setTimezone($tz)->format('Y-m-d H:i') ?? 'Still writing' }}</td>
        <td class="nw">
          @if ($attempt->submitted_at === null)<span class="chip plain">—</span>
          @elseif ($attempt->grade_error)<span class="chip alert" title="{{ $attempt->grade_error }}">Failed</span>
          @elseif ($attempt->graded_at)<span class="chip ok">Graded</span>
          @else<span class="chip watch">Grading…</span>@endif
        </td>
        <td class="num">{{ $attempt->score ?? '—' }}</td>
        <td class="num">{{ $attempt->teacher_score ?? '—' }}</td>
        <td class="num" style="font-weight:650">{{ $attempt->finalScore() ?? '—' }}</td>
        <td class="num">{{ (int) ($count->pastes ?? 0) }}</td>
        <td class="num">{{ (int) ($count->flags ?? 0) }}</td>
        <td class="nw"><a class="btn btn-sm" href="{{ route('lms.exams.review', [$exam, $attempt]) }}">Review</a></td>
      </tr>
      @empty
      <tr><td colspan="10" class="muted" style="padding:18px 16px">No student has entered this exam yet.</td></tr>
      @endforelse
    </tbody>
  </table></div>
  <div class="panel-body small muted">The automatic score is a suggestion: code questions score the points of the test cases that pass (output compared ignoring trailing spaces and blank lines). A teacher's score, when set, is the one that counts. Pastes and flags are for review, not a penalty.</div>
  </section>
</div></div>
@endsection
