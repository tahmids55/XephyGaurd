// LMS exam builder (resources/views/lms/manage/show.blade.php): one "Save all" for the whole page (CSP-safe,
// no dependencies). It sends, in order: the settings (an exam being opened is opened last, after its questions
// exist), every changed question / option / test case form, then each new question with its options or test
// cases; it stops at the first refusal and shows why. Typed text is never dropped silently: leaving the page
// with unsaved changes asks first. Delete buttons ([data-immediate]) still act at once.
(() => {
  const root = document.querySelector('[data-builder]');
  if (!root) return;

  const token = document.querySelector('meta[name="csrf-token"]').content;
  const note = root.querySelector('[data-save-note]');
  const button = root.querySelector('[data-save-all]');
  const drafts = root.querySelector('[data-drafts]');
  const dirty = new Set(); // forms changed since the page loaded
  let saving = false;
  let leaving = false;
  let draftCount = 0;

  const typeSelect = root.querySelector('form[data-save="settings"] [name="type"]');
  const examType = () => (typeSelect && typeSelect.value) || root.dataset.type;

  // ---- unsaved state ----
  const draftHasContent = draft => [...draft.querySelectorAll('[data-f]')].some(el =>
    (el.matches('textarea, input[data-f="body"]') && el.value.trim() !== ''));
  const unsaved = () => dirty.size > 0 || (drafts && [...drafts.querySelectorAll('[data-draft]')].some(draftHasContent));

  function refresh() {
    if (saving) return;
    note.className = 'small muted';
    note.style.color = '';
    note.textContent = unsaved() ? 'You have unsaved changes. Press Save all to keep them.' : 'No unsaved changes.';
  }

  function mark(el) {
    const form = el.closest('form');
    if (form && form.matches('[data-save]')) dirty.add(form);
    refresh();
  }
  root.addEventListener('input', e => mark(e.target));
  root.addEventListener('change', e => mark(e.target));

  // Enter in a field, or any leftover submit, saves everything instead of one form.
  root.addEventListener('submit', e => {
    if (e.defaultPrevented) return;
    const form = e.target;
    if (form.matches('[data-immediate]')) {
      if (unsaved() && !window.confirm('You have unsaved changes on this page. Continue and lose them?\n\nCancel, then press Save all first.')) {
        e.preventDefault();
        return;
      }
      leaving = true;
      return;
    }
    e.preventDefault();
    saveAll();
  });

  window.addEventListener('beforeunload', e => {
    if (!leaving && unsaved()) {
      e.preventDefault();
      e.returnValue = '';
    }
  });

  // ---- new questions ----
  const clone = id => document.getElementById(id).content.firstElementChild.cloneNode(true);

  function showType(draft) {
    const code = examType() === 'code';
    draft.querySelectorAll('[data-code]').forEach(el => { el.hidden = !code; });
    draft.querySelectorAll('[data-mcq]').forEach(el => { el.hidden = code; });
  }

  function addCase(draft) {
    draft.querySelector('[data-cases]').appendChild(clone('q-draft-case'));
  }

  function addOption(draft) {
    const row = clone('q-draft-option');
    row.querySelector('[data-f="is_correct"]').name = draft.dataset.radio; // one correct per question
    draft.querySelector('[data-options]').appendChild(row);
  }

  function addDraft(focus) {
    draftCount++;
    const draft = clone('q-draft');
    draft.dataset.radio = 'correct-' + draftCount;
    addCase(draft);
    addOption(draft);
    addOption(draft);
    drafts.appendChild(draft);
    renumber();
    showType(draft);
    if (focus) draft.querySelector('[data-f="body"]').focus();
  }

  function renumber() {
    const start = Number(drafts.dataset.start || 0);
    drafts.querySelectorAll('[data-draft]').forEach((draft, i) => {
      draft.querySelector('[data-draft-title]').textContent = 'New question ' + (start + i + 1);
    });
  }

  if (drafts) {
    root.addEventListener('click', e => {
      const add = e.target.closest('[data-add-draft]');
      if (add) return addDraft(true);
      const draft = e.target.closest('[data-draft]');
      if (!draft) return;
      if (e.target.closest('[data-add-case]')) return addCase(draft);
      if (e.target.closest('[data-add-option]')) return addOption(draft);
      const remove = e.target.closest('[data-remove]');
      if (remove) {
        const target = remove.closest(remove.dataset.remove);
        if (target === draft && draftHasContent(draft) && !window.confirm('Remove this new question?')) return;
        target.remove();
        renumber();
        refresh();
      }
    });
    if (typeSelect) typeSelect.addEventListener('change', () => drafts.querySelectorAll('[data-draft]').forEach(showType));
    addDraft(false);
  }

  // What one new question sends; null when nothing was typed in it.
  function draftPayload(draft) {
    if (!draftHasContent(draft)) return null;
    const value = (scope, name) => {
      const el = scope.querySelector('[data-f="' + name + '"]');
      return el.type === 'checkbox' || el.type === 'radio' ? el.checked : el.value;
    };
    const payload = { body: value(draft, 'body').trim(), points: value(draft, 'points') };
    if (examType() === 'code') {
      payload.language = value(draft, 'language');
      payload.starter_code = value(draft, 'starter_code');
      payload.test_cases = [...draft.querySelectorAll('[data-case]')]
        .filter(c => value(c, 'stdin') !== '' || value(c, 'expected_stdout') !== '')
        .map(c => ({ stdin: value(c, 'stdin'), expected_stdout: value(c, 'expected_stdout'), points: value(c, 'points'), hidden: value(c, 'hidden') }));
    } else {
      payload.options = [...draft.querySelectorAll('[data-option]')]
        .filter(o => value(o, 'body').trim() !== '')
        .map(o => ({ body: value(o, 'body').trim(), is_correct: value(o, 'is_correct') }));
    }
    return payload;
  }

  // ---- saving ----
  class Refused extends Error {
    constructor(message, el) { super(message); this.el = el; }
  }

  async function check(res, el, label) {
    if (res.ok) return;
    let message = 'it could not be saved (error ' + res.status + ').';
    if (res.status === 419) message = 'your session expired. Copy your text, reload the page and sign in again.';
    if (res.status === 422) {
      const data = await res.json().catch(() => ({}));
      const errors = data.errors ? Object.values(data.errors).flat() : [];
      message = errors[0] || data.message || 'it was refused.';
    }
    throw new Refused(label + ': ' + message, el);
  }

  async function sendForm(form, data) {
    let res;
    try {
      res = await fetch(form.action, {
        method: 'POST', // _method inside the form data says PUT where needed
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        body: data || new FormData(form),
      });
    } catch (e) {
      throw new Refused(form.dataset.label + ': the server could not be reached.', form);
    }
    await check(res, form, form.dataset.label);
  }

  async function sendDraft(draft, payload) {
    let res;
    try {
      res = await fetch(root.dataset.questionUrl, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token },
        body: JSON.stringify(payload),
      });
    } catch (e) {
      throw new Refused(draft.querySelector('[data-draft-title]').textContent + ': the server could not be reached.', draft);
    }
    await check(res, draft, draft.querySelector('[data-draft-title]').textContent);
  }

  // A form that added something must not be sent twice if a later step fails.
  function done(form) {
    dirty.delete(form);
    if (/^new-/.test(form.dataset.save || '')) {
      form.querySelectorAll('input:not([type=hidden]), textarea, select').forEach(el => { el.disabled = true; });
    }
  }

  async function saveAll() {
    if (saving) return;
    if (!unsaved()) {
      note.textContent = 'Nothing to save.';
      return;
    }
    // Closing submits every attempt still being written (ExamController::update), so ask first.
    const closingStatus = root.querySelector('form[data-save="settings"] [name="status"]');
    const writing = closingStatus ? Number(closingStatus.dataset.writing || 0) : 0;
    if (closingStatus && closingStatus.value === 'closed' && closingStatus.dataset.original !== 'closed' && writing > 0 &&
        !window.confirm(`${writing} ${writing === 1 ? 'student is' : 'students are'} still writing this exam. ` +
          'Closing it submits their answers now and they cannot continue.\n\nClose the exam?')) {
      return;
    }
    saving = true;
    button.disabled = true;
    note.className = 'small muted';
    note.style.color = '';
    note.textContent = 'Saving…';
    root.querySelectorAll('.save-failed').forEach(el => { el.classList.remove('save-failed'); el.style.outline = ''; });
    const settings = root.querySelector('form[data-save="settings"]');
    const status = settings && settings.querySelector('[name="status"]');
    const opening = status && status.value === 'open' && status.dataset.original !== 'open';
    try {
      if (settings && dirty.has(settings)) {
        const data = new FormData(settings);
        if (opening) data.set('status', status.dataset.original); // opened after its questions are saved
        await sendForm(settings, data);
        if (!opening) done(settings);
      }
      for (const form of root.querySelectorAll('form[data-save]')) {
        if (form === settings || !dirty.has(form)) continue;
        if (form.dataset.save === 'new-option' && form.querySelector('[name="body"]').value.trim() === '') {
          dirty.delete(form);
          continue;
        }
        await sendForm(form);
        done(form);
      }
      for (const draft of drafts ? [...drafts.querySelectorAll('[data-draft]')] : []) {
        const payload = draftPayload(draft);
        if (payload) {
          await sendDraft(draft, payload);
          drafts.dataset.start = String(Number(drafts.dataset.start || 0) + 1); // later drafts keep their numbers
        }
        draft.remove();
      }
      if (opening) {
        const data = new FormData(settings);
        data.delete('pin'); // already set in the first step
        await sendForm(settings, data);
        done(settings);
      }
      leaving = true;
      note.textContent = 'Saved. Reloading…';
      window.location.reload();
    } catch (err) {
      saving = false;
      button.disabled = false;
      note.className = 'small';
      note.style.color = 'var(--alert)';
      note.textContent = err instanceof Refused ? err.message + ' Nothing after it was saved yet.' : 'Saving failed. Try again.';
      if (err.el) {
        err.el.classList.add('save-failed');
        err.el.style.outline = '2px solid var(--alert)';
        err.el.scrollIntoView({ block: 'center', behavior: 'smooth' });
      }
      if (drafts && !drafts.querySelector('[data-draft]')) addDraft(false);
      renumber();
    }
  }

  button.addEventListener('click', saveAll);
  refresh();
})();
