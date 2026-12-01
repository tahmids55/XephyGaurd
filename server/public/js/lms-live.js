// LMS P5: the teacher's live grid of one exam (resources/views/lms/manage/live.blade.php). CSP-safe, no
// dependencies. Rows come from live.json: polled every 5 s and fetched at once when a push arrives on the
// exam's channel (`xg:lms-live`, from resources/js/lms/live.js). Every value is written with textContent.
(() => {
  const root = document.getElementById('lms-live');
  if (!root) return;

  const POLL_MS = 5000;
  const token = document.querySelector('meta[name="csrf-token"]').content;
  const rows = root.querySelector('[data-live-rows]');
  const note = root.querySelector('[data-live-note]');
  const summary = root.querySelector('[data-live-summary]');
  const minutesInput = root.querySelector('[data-extend-minutes]');
  let grid = null;
  let receivedAt = performance.now();
  let busy = false;
  let pending = null;

  // the flag types of the server's replay (app/Lms/Services/EditorReplay.php, EditorEventController)
  const FLAG_NAMES = { seq_gap: 'seq gap', hash_mismatch: 'hash mismatch', doc_mismatch: 'document mismatch',
    bulk_insert: 'bulk insert', bad_op: 'invalid edit', paste_not_blocked: 'paste not blocked' };

  const el = (tag, cls, text) => {
    const node = document.createElement(tag);
    if (cls) node.className = cls;
    if (text !== undefined && text !== null) node.textContent = String(text);
    return node;
  };
  const two = n => String(n).padStart(2, '0');
  const clock = s => {
    const h = Math.floor(s / 3600);
    return (h ? h + ':' : '') + two(Math.floor(s / 60) % 60) + ':' + two(s % 60);
  };
  const ago = iso => {
    if (!iso) return null;
    const s = Math.max(0, Math.round((Date.now() - Date.parse(iso)) / 1000));
    if (s < 60) return s + ' s ago';
    if (s < 3600) return Math.floor(s / 60) + ' min ago';
    return Math.floor(s / 3600) + ' h ago';
  };
  const elapsed = () => (performance.now() - receivedAt) / 1000;
  const left = a => Math.max(0, Math.ceil(a.remaining_s - elapsed()));

  function setNote(text, bad) {
    note.textContent = text || '';
    note.style.color = bad ? 'var(--alert)' : '';
  }

  function stateChip(a) {
    if (a.submitted) return el('span', 'chip info', 'Submitted');
    if (a.locked) return el('span', 'chip alert', 'Locked');
    if (left(a) === 0) return el('span', 'chip watch', 'Time up');
    return el('span', 'chip ok', 'Writing');
  }

  function actionButton(label, action, a, cls) {
    const b = el('button', 'btn btn-sm ' + (cls || ''), label);
    b.type = 'button';
    b.dataset.action = action;
    b.dataset.attempt = a.attempt_id;
    return b;
  }

  function render() {
    if (!grid) return;
    const list = grid.attempts || [];
    rows.replaceChildren();
    if (!list.length) {
      const td = el('td', 'muted', 'No student has entered this exam yet.');
      td.colSpan = 8;
      td.style.padding = '18px 16px';
      rows.appendChild(el('tr')).appendChild(td);
    }
    let writing = 0;
    let locked = 0;
    let submitted = 0;
    for (const a of list) {
      if (a.submitted) submitted++;
      else if (a.locked) locked++;
      else writing++;
      const tr = el('tr');
      const who = el('td', 'name');
      who.appendChild(el('div', '', a.student || '—'));
      who.appendChild(el('div', 'small muted mono', a.student_number || ''));
      tr.appendChild(who);
      tr.appendChild(el('td', 'nw', a.pc || '—'));
      tr.appendChild(el('td')).appendChild(stateChip(a));
      const time = el('td', 'nw mono num', a.submitted ? '—' : clock(left(a)));
      time.dataset.left = a.attempt_id;
      tr.appendChild(time);
      const seen = el('td', 'nw', ago(a.last_seen_at) || '—');
      seen.dataset.seen = a.attempt_id;
      tr.appendChild(seen);
      tr.appendChild(el('td', 'num', a.pastes));
      const flags = el('td', 'num', a.flags);
      const kinds = Object.entries(a.flag_kinds || {});
      if (kinds.length) {
        flags.title = kinds.map(([k, n]) => (FLAG_NAMES[k] || k.replace(/_/g, ' ')) + ': ' + n).join('\n');
        flags.style.color = 'var(--watch)';
        flags.style.fontWeight = '600';
      }
      tr.appendChild(flags);
      const actions = el('td', 'nw');
      const review = el('a', 'btn btn-sm btn-quiet', 'Review');
      review.href = root.dataset.reviewBase + encodeURIComponent(a.attempt_id);
      actions.appendChild(review);
      actions.appendChild(document.createTextNode(' '));
      if (!a.submitted) {
        actions.appendChild(a.locked ? actionButton('Unlock', 'unlock', a) : actionButton('Lock', 'lock', a));
        actions.appendChild(document.createTextNode(' '));
        actions.appendChild(actionButton('+ time', 'extend', a));
        actions.appendChild(document.createTextNode(' '));
        actions.appendChild(actionButton('Submit', 'submit', a, 'btn-danger'));
      }
      if (a.movable) {
        actions.appendChild(document.createTextNode(' '));
        actions.appendChild(actionButton('Move to another PC', 'move', a));
      }
      tr.appendChild(actions);
      rows.appendChild(tr);
    }
    summary.textContent = `${list.length} entered · ${writing} writing · ${locked} locked · ${submitted} submitted`;
  }

  // between feeds: only the countdowns and "last activity" move
  function tick() {
    if (!grid) return;
    for (const a of grid.attempts || []) {
      const time = rows.querySelector('[data-left="' + a.attempt_id + '"]');
      if (time && !a.submitted) time.textContent = clock(left(a));
      const seen = rows.querySelector('[data-seen="' + a.attempt_id + '"]');
      if (seen) seen.textContent = ago(a.last_seen_at) || '—';
    }
  }

  function accept(data) {
    if (!data || !Array.isArray(data.attempts)) return;
    grid = data;
    receivedAt = performance.now();
    render();
  }

  async function refresh() {
    if (busy) { pending = true; return; }
    busy = true;
    try {
      const res = await fetch(root.dataset.feedUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' },
        signal: AbortSignal.timeout(10000) });
      if (res.status === 401 || res.status === 419) { window.location.reload(); return; }
      if (res.ok) {
        accept(await res.json());
        if (note.dataset.stale) { delete note.dataset.stale; setNote(''); }
      } else {
        note.dataset.stale = '1';
        setNote('Live data not updated (HTTP ' + res.status + ').', true);
      }
    } catch (e) {
      note.dataset.stale = '1';
      setNote('Live data not updated: no connection to the server.', true);
    } finally {
      busy = false;
      if (pending) { pending = null; refresh(); }
    }
  }

  async function control(action, attemptId) {
    const minutes = Number(minutesInput.value);
    const one = attemptId !== null;
    const picked = one ? grid.attempts.find(a => String(a.attempt_id) === String(attemptId)) || {} : {};
    const who = one ? picked.student || (picked.student_number ? 'roll ' + picked.student_number : 'this student') : 'every student still writing';
    if (action === 'extend' && !(minutes >= 1 && minutes <= Number(minutesInput.max))) {
      setNote('Enter the minutes to add (1 to ' + minutesInput.max + ').', true);
      return;
    }
    if (action === 'submit' && !window.confirm('Submit the exam now for ' + who + '? This cannot be undone.')) return;
    if (action === 'move' && !window.confirm('Let ' + who + ' sign in again from another PC? Their work is kept; this PC stops working for them once the other PC signs in.')) return;
    if (action === 'lock' && !one && !window.confirm('Lock the exam for ' + who + '? They cannot save, run or submit until unlocked.')) return;
    const url = { lock: root.dataset.lockUrl, unlock: root.dataset.lockUrl, extend: root.dataset.extendUrl, submit: root.dataset.submitUrl, move: root.dataset.moveUrl }[action];
    const body = one ? { attempt_id: Number(attemptId) } : {};
    if (action === 'lock' || action === 'unlock') body.locked = action === 'lock';
    if (action === 'extend') body.minutes = minutes;
    root.querySelectorAll('button[data-action], button[data-all]').forEach(b => { b.disabled = true; });
    setNote('Working…');
    let res = null;
    try {
      res = await fetch(url, { method: 'POST', credentials: 'same-origin', signal: AbortSignal.timeout(30000),
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token },
        body: JSON.stringify(body) });
    } catch (e) {}
    const data = res ? await res.json().catch(() => ({})) : {};
    root.querySelectorAll('button[data-all]').forEach(b => { b.disabled = false; });
    if (res && res.ok) {
      accept(data);
      const done = { lock: 'locked', unlock: 'unlocked', extend: 'given ' + minutes + ' more min', submit: 'submitted', move: 'free to sign in from another PC' }[action];
      // "Extend all" makes the whole exam longer (students who sign in later get it too)
      const whole = action === 'extend' && !one ? 'Exam extended by ' + minutes + ' min. ' : '';
      setNote(whole + data.changed + (data.changed === 1 ? ' student ' : ' students ') + done + '.');
    } else {
      render();
      const message = data && (data.message || (data.errors && Object.values(data.errors)[0]));
      setNote((Array.isArray(message) ? message[0] : message) || 'Not done: no connection to the server.', true);
    }
  }

  root.addEventListener('click', e => {
    const row = e.target.closest('button[data-action]');
    if (row) return control(row.dataset.action, row.dataset.attempt);
    const all = e.target.closest('button[data-all]');
    if (all) control(all.dataset.all, null);
  });

  document.addEventListener('xg:lms-live', () => refresh());

  try {
    accept(JSON.parse(document.getElementById('lms-live-data').textContent));
  } catch (e) {}
  setInterval(tick, 1000);
  setInterval(() => { if (!document.hidden) refresh(); }, POLL_MS);
})();
