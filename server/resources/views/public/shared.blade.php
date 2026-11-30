<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<base href="/">
<title>Shared by your teacher · XephyGuard</title>
<link rel="icon" href="favicon.ico">
<script src="js/theme.js"></script>
<link rel="stylesheet" href="css/xg.css">
<script defer src="js/shared.js?v={{ filemtime(public_path('js/shared.js')) }}"></script>
</head>
<body>
{{-- F102 read-only view for lab PCs: text only, never who shared it; refreshed by js/shared.js from /shared/raw. --}}
<div class="canvas narrow" style="padding-top:32px">
  <div class="row" style="--gap:10px;margin-bottom:18px"><img src="images/logo-icon-only.svg" alt="" width="28" height="28" style="border-radius:7px"><b>Shared by your teacher</b><span class="chip plain" style="margin-left:auto">Read only</span></div>
  <section class="panel">
    <div class="panel-head"><h2 class="h2">Latest</h2><button class="btn btn-sm" type="button" data-copy="latest">Copy</button></div>
    <div class="panel-body"><pre id="xg-latest" class="mono" style="white-space:pre-wrap;word-break:break-word;margin:0">{{ $text }}</pre>
      <p id="xg-empty" class="muted" @if($text !== '') hidden @endif>Nothing shared yet.</p></div>
  </section>
  <section class="panel">
    <div class="panel-head"><h2 class="h2">Earlier</h2></div>
    <div id="xg-history">
      @foreach($earlier as $h)
        <div class="row" style="padding:10px 20px;border-bottom:1px solid var(--border);--gap:14px"><span class="mono small muted">{{ $h['t'] }}</span><span class="grow" style="white-space:pre-wrap;word-break:break-word">{{ $h['v'] }}</span></div>
      @endforeach
    </div>
  </section>
</div>
</body>
</html>
