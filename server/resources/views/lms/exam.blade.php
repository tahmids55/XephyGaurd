<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<base href="/">
<title>{{ $attempt->exam->title }} · XephyGuard</title>
<link rel="icon" href="favicon.ico">
<script src="js/theme.js"></script>
<link rel="stylesheet" href="css/xg.css">
</head>
<body>
<div class="backdrop"><div class="window">
  <div class="window-body stack" style="--gap:18px">
    <div style="font-size:20px;font-weight:650;letter-spacing:-.015em">{{ $attempt->exam->title }}</div>
    <div>{{ $attempt->student->name }} · {{ $attempt->student->student_number }}</div>
    <div class="note"><span>Your time ends at <time datetime="{{ $attempt->deadline_at->toIso8601String() }}">{{ $attempt->deadline_at->format('Y-m-d H:i T') }}</time> (server time).</span></div>
    <form method="post" action="{{ route('lms.logout') }}">@csrf<button class="btn btn-block">Sign out</button></form>
  </div>
</div></div>
</body>
</html>
