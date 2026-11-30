// F102 read-only view (/shared): polls /shared/raw and copies text. textContent only, never HTML.
(function () {
  'use strict';
  var latest = '';
  function render(d) {
    latest = typeof d.text === 'string' ? d.text : '';
    document.getElementById('xg-latest').textContent = latest;
    document.getElementById('xg-empty').hidden = latest !== '';
    var box = document.getElementById('xg-history');
    box.textContent = '';
    (Array.isArray(d.earlier) ? d.earlier : []).forEach(function (h) {
      var row = document.createElement('div');
      row.className = 'row';
      row.style.cssText = 'padding:10px 20px;border-bottom:1px solid var(--border);--gap:14px';
      var t = document.createElement('span');
      t.className = 'mono small muted';
      t.textContent = String(h.t || '');
      var v = document.createElement('span');
      v.className = 'grow';
      v.style.cssText = 'white-space:pre-wrap;word-break:break-word';
      v.textContent = String(h.v || '');
      row.append(t, v);
      box.append(row);
    });
  }
  function poll() {
    fetch('shared/raw', { cache: 'no-store', credentials: 'omit' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) { if (d) { render(d); } })
      .catch(function () {});
  }
  document.addEventListener('DOMContentLoaded', function () {
    latest = document.getElementById('xg-latest').textContent;
    document.querySelector('[data-copy="latest"]').addEventListener('click', function () {
      if (navigator.clipboard && latest !== '') { navigator.clipboard.writeText(latest); }
    });
    setInterval(poll, 5000);
  });
})();
