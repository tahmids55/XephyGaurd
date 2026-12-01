{{-- P5: shown by js/lms-exam.js while the teacher has locked this attempt. The server refuses every save, run
     and submit meanwhile; what was saved before the lock is kept. --}}
<div data-lock-overlay role="alertdialog" aria-modal="true" aria-labelledby="lms-lock-title"
  style="display:none;position:fixed;inset:0;z-index:100;place-items:center;padding:24px;background:rgba(0,0,0,.55)">
  <div class="window"><div class="window-body stack" style="--gap:12px">
    <div id="lms-lock-title" style="font-size:18px;font-weight:650"><svg class="i" aria-hidden="true" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2"><rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 018 0v3"/></svg> Your exam is locked</div>
    <div>Your teacher has paused your exam. Wait here until it is unlocked. Your work saved so far is kept.</div>
    <div class="small muted">The timer keeps running while the exam is locked, unless your teacher gives you more time.</div>
  </div></div>
</div>
