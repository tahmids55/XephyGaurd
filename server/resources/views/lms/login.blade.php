<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<base href="/">
<title>Exam sign in · XephyGuard</title>
<link rel="icon" href="favicon.ico">
<script src="js/theme.js"></script>
<link rel="stylesheet" href="css/xg.css">
<script defer src="js/lms-time.js?v={{ filemtime(public_path('js/lms-time.js')) }}"></script>
</head>
<body>
<div class="backdrop"><div class="window">
  <div class="window-body stack" style="--gap:18px">
    <div class="row" style="--gap:12px;flex-wrap:nowrap"><img src="images/logo-icon-only.svg" alt="" width="44" height="44" style="border-radius:11px"><div><div style="font-size:20px;font-weight:650;letter-spacing:-.015em">XephyGuard</div><div class="muted">Lab exam</div></div></div>
    @if ($errors->any())
    <div class="note warn" role="alert"><span>{{ $errors->first() }}</span></div>
    @endif
    @if ($exams->isEmpty())
    <div class="note"><span>No exam is open. Ask your teacher, then reload this page.</span></div>
    @else
    <form class="stack" method="post" action="{{ route('lms.login') }}">@csrf
      <label class="field"><span>Exam</span><select class="input" style="height:36px" name="exam_id" required>
        @foreach ($exams as $exam)
        <option value="{{ $exam->id }}" data-starts-in="{{ $exam->secondsToStart() }}" @selected((string) old('exam_id') === (string) $exam->id)>{{ $exam->title }}{{ $exam->isOpenSignIn() ? '' : ' (roster students only)' }}</option>
        @endforeach
      </select></label>
      <div class="small" style="font-weight:600" data-exam-countdown data-started="The exam has started." hidden></div>
      <label class="field"><span>Roll / student number</span><input class="input" style="height:36px" name="student_number" value="{{ old('student_number') }}" maxlength="32" autocomplete="off" required></label>
      <label class="field"><span>Exam PIN</span><input class="input" style="height:36px" name="pin" type="password" maxlength="64" autocomplete="off" required></label>
      <button class="btn btn-solid btn-block">Enter exam</button>
    </form>
    @endif
    <div class="note small" role="note"><span><b>{{ $noticeTitle }}.</b> {{ $notice }}</span></div>
    <div class="row small"><a href="{{ route('notice') }}">What does XephyGuard collect?</a></div>
  </div>
</div></div>
</body>
</html>
