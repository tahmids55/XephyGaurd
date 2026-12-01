@extends('layouts.app', ['activePage' => 'exams'])
@section('title', 'Exams')
@section('content')
<div class="doc"><div class="optbar"><span class="otitle">Exams</span><span class="osub">Students sign in at <a href="{{ route('lms.login') }}">/lms/login</a> with their student number and the exam PIN.</span></div><div class="canvas ">
  @if ($errors->any())
  <div class="note warn" role="alert" style="margin:12px 20px"><span>{{ $errors->first() }}</span></div>
  @endif
  <section class="panel"><div class="table-wrap"><table class="tbl">
    <thead><tr><th>Exam</th><th>Type</th><th>Status</th><th>Starts</th><th>Minutes</th><th>Questions</th><th>Entered</th><th>Submitted</th><th></th></tr></thead>
    <tbody>
      @forelse ($exams as $exam)
      <tr>
        <td class="name"><a href="{{ route('lms.exams.show', $exam) }}">{{ $exam->title }}</a></td>
        <td class="nw">{{ $exam->isCode() ? 'Code playground' : 'MCQ' }}</td>
        <td><span class="chip {{ ['draft' => 'plain', 'open' => 'ok', 'closed' => 'info'][$exam->status] ?? 'plain' }}">{{ ucfirst($exam->status) }}</span></td>
        <td class="nw">{{ $exam->starts_at?->copy()->setTimezone($tz)->format('Y-m-d H:i') ?? 'When opened' }}@if ($exam->status === 'open' && ! $exam->hasStarted())<br><span class="small muted" data-starts-in="{{ $exam->secondsToStart() }}"></span>@endif</td>
        <td class="num">{{ $exam->duration_min }}</td>
        <td class="num">{{ $exam->questions_count }}</td>
        <td class="num">{{ $exam->attempts_count }}</td>
        <td class="num">{{ $exam->submitted_count }}</td>
        <td class="nw">@if ($exam->status !== 'closed' && ($exam->status === 'draft' || ! $exam->hasStarted()))<form method="post" action="{{ route('lms.exams.start', $exam) }}" style="display:inline" x-data @submit="if (! confirm('Start this exam now? Students can sign in at once.')) $event.preventDefault()">@csrf<button class="btn btn-sm btn-solid">Start now</button></form> @endif @if ($exam->attempts_count > 0)<a class="btn btn-sm" href="{{ route('lms.exams.live', $exam) }}">Live</a> <a class="btn btn-sm" href="{{ route('lms.exams.results', $exam) }}">Results</a>@endif</td>
      </tr>
      @empty
      <tr><td colspan="9" class="muted" style="padding:18px 16px">No exams yet. Create one below.</td></tr>
      @endforelse
    </tbody>
  </table></div>
  @if ($exams->hasPages())
  <div class="tbl-foot">
    @if (! $exams->onFirstPage())<a class="btn btn-sm" href="{{ $exams->previousPageUrl() }}">Prev</a>@endif
    @if ($exams->hasMorePages())<a class="btn btn-sm" href="{{ $exams->nextPageUrl() }}">Next</a>@endif
  </div>
  @endif
  </section>
  <section class="panel"><div class="panel-head"><h2 class="h2">New exam</h2></div>
    <form class="panel-body stack" method="post" action="{{ route('lms.exams.store') }}">
      @csrf
      @include('lms.manage._settings', ['form' => 'exam-new', 'exam' => null])
      <div><button class="btn btn-solid">Create exam</button></div>
    </form>
  </section>
</div></div>
<script defer src="js/lms-time.js?v={{ filemtime(public_path('js/lms-time.js')) }}"></script>
@endsection
