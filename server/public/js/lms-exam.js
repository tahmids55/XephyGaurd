// LMS exam page: autosave per answer, countdown, auto-submit at the deadline (CSP-safe, no dependencies).
// The server decides the deadline; this clock only shows it and asks for the submit. Code questions are run
// by the Vite-bundled editor (resources/js/lms/editor.js), which exposes window.xgLmsFlush and listens for
// the `lms:ended`, `lms:leave`, `lms:lock` and `lms:time` events sent here.
// Teacher control (P5): the lock, extra time and a forced submit arrive as pushes (`xg:lms-live`, from
// resources/js/lms/live.js) and, in case a push is lost, by polling the attempt's state every few seconds.
(() => {
  const root = document.getElementById('lms-exam');
  if (!root) return;

  const token = document.querySelector('meta[name="csrf-token"]').content;
  const status = root.querySelector('[data-save-status]');
  const clock = root.querySelector('[data-clock]');
  const form = root.querySelector('[data-submit-form]');
  const unsaved = new Map(); // question id -> option id (null = cleared) not yet confirmed by the server
  let endsAt = performance.now() + Number(root.dataset.remaining) * 1000; // monotonic: the PC clock is not used
  let saving = null;
  let retry = null;
  let ending = false;
  let locked = root.dataset.locked === '1';
  const overlay = root.querySelector('[data-lock-overlay]');
  const STATE_POLL_MS = 5000;

  const show = (text, kind) => {
    status.textContent = text;
    status.className = 'chip ' + kind;
  };

  const post = (url, body) => fetch(url, {
    method: 'POST',
    credentials: 'same-origin',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token },
    body: JSON.stringify(body),
    signal: AbortSignal.timeout(10000),
  });

  // Signed out, exam closed, or another student signed in on this browser: nothing more can be saved here.
  const signedOut = res => [401, 403, 419].includes(res.status);
  const leave = url => {
    unsaved.clear(); // no "unsaved changes" prompt on a forced navigation
    root.dispatchEvent(new Event('lms:leave'));
    window.location.assign(url);
  };

  async function drain() {
    clearTimeout(retry);
    while (unsaved.size) {
      const [question, option] = unsaved.entries().next().value;
      show('Saving…', 'plain');
      let res;
      try {
        res = await post(root.dataset.answerUrl, { question_id: question, option_id: option });
      } catch (e) {
        res = null;
      }
      if (res && res.ok) {
        const data = await res.json().catch(() => ({}));
        if (typeof data.remaining_s === 'number') endsAt = performance.now() + data.remaining_s * 1000;
        // keep it queued if the student changed the answer while this request was in flight
        if (unsaved.get(question) === option) unsaved.delete(question);
      } else if (res && res.status === 409) {
        leave(window.location.href); // over: the reload shows the submitted page
        return false;
      } else if (res && res.status === 423) {
        // kept queued: sent again as soon as the teacher unlocks
        setLocked(true);
        show('Locked by the teacher. Not saved yet.', 'alert');
        return false;
      } else if (res && signedOut(res)) {
        leave(root.dataset.loginUrl);
        return false;
      } else {
        show('Not saved. Retrying…', 'alert');
        retry = setTimeout(save, 3000);
        return false;
      }
    }
    show('All answers saved', 'ok');
    return true;
  }

  // One request at a time, so an older choice can never overwrite a newer one.
  function save() {
    if (!saving) saving = drain().finally(() => { saving = null; });
    return saving;
  }

  function choose(question, option) {
    unsaved.set(question, option);
    save();
  }

  root.addEventListener('change', e => {
    const input = e.target.closest('input[data-question]');
    if (input) choose(Number(input.dataset.question), Number(input.value));
  });

  root.addEventListener('click', e => {
    const button = e.target.closest('[data-clear]');
    if (!button) return;
    const question = Number(button.dataset.clear);
    const checked = root.querySelector('input[data-question="' + question + '"]:checked');
    if (!checked) return;
    checked.checked = false;
    choose(question, null);
  });

  form.addEventListener('submit', async e => {
    e.preventDefault();
    if (locked) {
      window.alert('Your exam is locked by the teacher, so it cannot be submitted now.');
      return;
    }
    if (!window.confirm('Submit the exam? You cannot change your answers afterwards.')) return;
    const button = form.querySelector('button');
    button.disabled = true;
    // code editors first: their last ticks must reach the server before the attempt closes
    const codeSaved = typeof window.xgLmsFlush === 'function' ? await window.xgLmsFlush() : true;
    if (await save() && codeSaved) {
      root.dispatchEvent(new Event('lms:leave'));
      form.submit();
    } else {
      button.disabled = false;
      window.alert('Some answers or code are not saved yet, so the exam was not submitted. Check the connection and try again.');
    }
  });

  async function timeUp() {
    clearTimeout(retry);
    root.querySelectorAll('input, button, textarea').forEach(el => { el.disabled = true; });
    root.dispatchEvent(new Event('lms:ended'));
    show('Time is up. Submitting…', 'watch');
    let res = null;
    try {
      res = await post(root.dataset.submitUrl, {});
    } catch (e) {}
    if (res && res.ok) leave(window.location.href);
    else if (res && signedOut(res)) leave(root.dataset.loginUrl);
    else setTimeout(timeUp, 3000); // the server also submits overdue attempts by itself
  }

  function tick() {
    if (ending) return;
    const left = Math.max(0, Math.ceil((endsAt - performance.now()) / 1000));
    const two = n => String(n).padStart(2, '0');
    const hours = Math.floor(left / 3600);
    clock.textContent = (hours ? hours + ':' : '') + two(Math.floor(left / 60) % 60) + ':' + two(left % 60);
    if (left <= 300) clock.className = 'chip alert mono num';
    if (left === 0) {
      ending = true;
      timeUp();
    }
  }

  // ---- teacher control (P5) ----
  function setLocked(value) {
    if (value === locked && overlay && overlay.style.display === (value ? 'grid' : 'none')) return;
    locked = value;
    root.dataset.locked = value ? '1' : '0'; // read by the editor when it starts
    if (overlay) overlay.style.display = value ? 'grid' : 'none';
    if (!ending) {
      root.querySelectorAll('input[data-question], [data-clear], [data-submit-form] button').forEach(el => { el.disabled = value; });
    }
    root.dispatchEvent(new CustomEvent('lms:lock', { detail: { locked: value } }));
    if (!value && unsaved.size) save();
  }

  function applyState(state) {
    if (!state || ending) return;
    if (state.submitted) {
      leave(window.location.href); // submitted by the teacher (or the deadline): the reload shows it
      return;
    }
    if (typeof state.remaining_s === 'number') {
      endsAt = performance.now() + state.remaining_s * 1000;
      root.dispatchEvent(new CustomEvent('lms:time', { detail: { remaining_s: state.remaining_s } }));
      if (state.remaining_s > 300) clock.className = 'chip solid mono num';
    }
    if (typeof state.locked === 'boolean') setLocked(state.locked);
  }

  document.addEventListener('xg:lms-live', e => {
    if (e.detail && String(e.detail.attempt_id) === root.dataset.attempt) applyState(e.detail);
  });

  async function pollState() {
    if (ending) return;
    try {
      const res = await fetch(root.dataset.stateUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' },
        signal: AbortSignal.timeout(10000) });
      if (res.ok) applyState(await res.json());
      else if (signedOut(res)) leave(root.dataset.loginUrl);
    } catch (e) {}
    setTimeout(pollState, STATE_POLL_MS);
  }

  window.addEventListener('beforeunload', e => {
    if (unsaved.size) {
      e.preventDefault();
      e.returnValue = '';
    }
  });

  tick();
  setInterval(tick, 250);
  setLocked(locked);
  setTimeout(pollState, STATE_POLL_MS);
})();
