// LMS code playground (docs/plan/LMS_PLAN.md P4): one Monaco editor (the VS Code engine) per code question,
// bundled by Vite (lab PCs have no internet). Every change is recorded as ops {at, del, ins, kind} in UTF-16
// offsets; once a second the visible editor emits a tick with its ops, key counts, focus, cursor and the
// document's SHA-256 before and after. Ticks are sent every 5 s (every 1 s in the last 30 s), oldest first,
// retried until the server acknowledges them; the server replays the ops and keeps the code. Pastes and drops
// are recorded with their full text. The page follows the site's light/dark theme.
import * as monaco from 'monaco-editor/esm/vs/editor/edcore.main';
import 'monaco-editor/esm/vs/basic-languages/cpp/cpp.contribution';
import 'monaco-editor/esm/vs/basic-languages/python/python.contribution';
import 'monaco-editor/esm/vs/basic-languages/java/java.contribution';
import EditorWorker from 'monaco-editor/esm/vs/editor/editor.worker?worker';
import { sha256 } from './sha256.js';
import '../../css/lms-ide.css';

self.MonacoEnvironment = { getWorker: () => new EditorWorker() };

(() => {
  const root = document.getElementById('lms-exam');
  const config = document.getElementById('lms-editors');
  if (!root || !config) return;

  const MAX_TICKS = 120; // per request, as the server accepts
  const MAX_PASTES = 20;
  const MAX_TEXT = 64 * 1024;
  const BULK_CHARS = 15; // as the server's EditorReplay::BULK_CHARS
  const FILES = { c: 'main.c', cpp: 'main.cpp', python: 'main.py', java: 'Main.java' };
  const token = document.querySelector('meta[name="csrf-token"]').content;
  const status = root.querySelector('[data-save-status]');
  const blockPaste = root.dataset.pastePolicy === 'block_log';
  let endsAt = performance.now() + Number(root.dataset.remaining) * 1000; // moved by lms:time (more time, P5)
  const editors = new Map(); // question id -> editor state
  let active = null; // the editor that ticks every second (the visible one)
  let lastCopy = null; // text last copied or cut in any exam editor, to tell internal pastes apart
  let sending = null;
  let failing = false;
  let leaving = false;
  let ended = false;
  let locked = root.dataset.locked === '1'; // P5: the teacher's lock; lms-exam.js sends lms:lock on a change

  const now = () => Date.now();
  const show = (text, kind) => {
    status.textContent = text;
    status.className = 'chip ' + kind;
  };
  const post = (url, body) => fetch(url, {
    method: 'POST',
    credentials: 'same-origin',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token },
    body: JSON.stringify(body),
    signal: AbortSignal.timeout(15000),
  });
  const leave = url => {
    leaving = true;
    window.location.assign(url);
  };
  const normalize = text => text.replace(/\r\n?/g, '\n');
  const sameText = (a, b) => a !== null && b !== null && normalize(a).replace(/\n$/, '') === normalize(b).replace(/\n$/, '');
  const nonBlank = text => text.replace(/\s+/g, '').length;
  const linesIn = (text, doc) => text.split('\n').every(line => line === '' || doc.includes(line));

  // ---- theme: the site's data-theme (set by js/theme.js from the saved choice or the system setting) ----
  const isDark = () => document.documentElement.dataset.theme === 'dark';
  function defineThemes() {
    const css = getComputedStyle(document.documentElement);
    const hex = name => {
      const v = css.getPropertyValue(name).trim();
      return /^#[0-9a-f]{6}$/i.test(v) ? v : null;
    };
    const colors = {};
    const surface = hex('--surface');
    if (surface) colors['editor.background'] = surface;
    if (surface) colors['editorGutter.background'] = surface;
    monaco.editor.defineTheme('xg', { base: isDark() ? 'vs-dark' : 'vs', inherit: true, rules: [], colors });
    monaco.editor.setTheme('xg');
  }
  new MutationObserver(defineThemes).observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
  window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', e => {
    let mode = 'system';
    try { mode = localStorage.getItem('xg-theme') || 'system'; } catch (err) {}
    if (mode === 'system') document.documentElement.dataset.theme = e.matches ? 'dark' : 'light';
  });

  // ---- recording ----
  function recordPaste(ed, via, text, at) {
    const capped = text.slice(0, MAX_TEXT);
    ed.pastes.push({
      seq: ed.seq,
      at,
      text: capped,
      chars: capped.length,
      lines: capped === '' ? 0 : normalize(capped).split('\n').length,
      via,
      source: sameText(capped, lastCopy) ? 'internal' : 'external',
      blocked: blockPaste,
    });
    ed.lastActivity = now();
  }

  // What Monaco puts on the clipboard: the selections, or whole lines when nothing is selected.
  function copiedText(ed) {
    const model = ed.editor.getModel();
    const selections = ed.editor.getSelections() || [];
    if (selections.some(s => !s.isEmpty())) {
      return selections.filter(s => !s.isEmpty()).map(s => model.getValueInRange(s)).join('\n');
    }
    return selections.map(s => model.getLineContent(s.positionLineNumber) + '\n').join('');
  }

  function kindOf(ed, event, changes) {
    if (event.isUndoing) return 'undo';
    if (event.isRedoing) return 'redo';
    if (ed.pending) return ed.pending;
    if (changes.every(c => c.text === '')) return 'delete';
    // line moves and copies (Alt+Up/Down, Shift+Alt+Up/Down) re-insert lines that are already there
    if (changes.some(c => nonBlank(c.text) > BULK_CHARS) && changes.every(c => linesIn(normalize(c.text), ed.shadow))) return 'move';
    return 'type';
  }

  function onChange(ed, event) {
    if (event.isFlush) return;
    // offsets are into the document before the event; applied from the end backwards each stays valid
    const changes = [...event.changes].sort((a, b) => b.rangeOffset - a.rangeOffset);
    const kind = kindOf(ed, event, changes);
    ed.pending = null; // a paste or drop marks only the change it caused
    for (const c of changes) {
      const ins = normalize(c.text);
      ed.ops.push({ at: c.rangeOffset, del: c.rangeLength, ins, kind });
      ed.shadow = ed.shadow.slice(0, c.rangeOffset) + ins + ed.shadow.slice(c.rangeOffset + c.rangeLength);
    }
    ed.lastActivity = now();
  }

  function create(questionId, start) {
    const host = root.querySelector('[data-editor="' + questionId + '"]');
    if (!host) return;
    const model = monaco.editor.createModel(start.doc, start.language || 'plaintext');
    model.setEOL(monaco.editor.EndOfLineSequence.LF); // the server hashes text with \n line breaks
    const editor = monaco.editor.create(host, {
      model,
      theme: 'xg',
      automaticLayout: true,
      fontFamily: getComputedStyle(document.documentElement).getPropertyValue('--f-mono').trim() || 'Consolas, monospace',
      fontSize: 14,
      lineHeight: 21,
      tabSize: 4,
      insertSpaces: true,
      minimap: { enabled: true },
      scrollBeyondLastLine: false,
      renderWhitespace: 'selection',
      bracketPairColorization: { enabled: true },
      guides: { bracketPairs: true, indentation: true },
      smoothScrolling: true,
      cursorBlinking: 'smooth',
      padding: { top: 10 },
      fixedOverflowWidgets: true,
      // an exam: no suggestions, snippets or hints, and no edits that bypass the paste record
      quickSuggestions: false,
      suggestOnTriggerCharacters: false,
      wordBasedSuggestions: 'off',
      snippetSuggestions: 'none',
      parameterHints: { enabled: false },
      inlineSuggest: { enabled: false },
      acceptSuggestionOnEnter: 'off',
      tabCompletion: 'off',
      hover: { enabled: false },
      links: false,
      codeLens: false,
      contextmenu: false,
      dragAndDrop: false,
      dropIntoEditor: { enabled: false },
      pasteAs: { enabled: false },
      formatOnPaste: false,
      autoIndentOnPaste: false,
      copyWithSyntaxHighlighting: false,
      ariaLabel: host.getAttribute('aria-label') || 'Code editor',
    });
    const ed = {
      id: Number(questionId), seq: start.seq, ops: [], keys: 0, backspaces: 0, lastActivity: now(),
      pastes: [], queue: [], doc: model.getValue(), hash: '', shadow: model.getValue(), editor, pending: null,
      language: start.language,
    };
    ed.hash = sha256(ed.doc);

    model.onDidChangeContent(event => onChange(ed, event));
    editor.onDidFocusEditorText(() => { active = ed; });
    editor.onKeyDown(e => {
      ed.keys++;
      if (e.keyCode === monaco.KeyCode.Backspace || e.keyCode === monaco.KeyCode.Delete) ed.backspaces++;
      ed.lastActivity = now();
    });
    editor.addCommand(monaco.KeyCode.F1, () => {}); // no command palette (its commands rewrite text unrecorded)
    editor.addCommand(monaco.KeyMod.CtrlCmd | monaco.KeyCode.Enter, () => run(ed));

    // Capture phase on the host: runs before Monaco's own handlers on its hidden textarea.
    host.addEventListener('copy', () => { lastCopy = copiedText(ed); }, true);
    host.addEventListener('cut', () => { lastCopy = copiedText(ed); }, true);
    host.addEventListener('paste', e => {
      const text = e.clipboardData ? e.clipboardData.getData('text/plain') : '';
      const sel = editor.getSelection();
      recordPaste(ed, 'paste', text, sel ? model.getOffsetAt(sel.getStartPosition()) : 0);
      if (blockPaste) {
        e.preventDefault();
        e.stopPropagation();
        show('Pasting is turned off for this exam', 'watch');
        return;
      }
      // marks the change Monaco makes for this paste (normally inside this event; at most 0.5 s later)
      ed.pending = 'paste';
      setTimeout(() => { if (ed.pending === 'paste') ed.pending = null; }, 500);
    }, true);
    host.addEventListener('dragover', e => { e.preventDefault(); }, true);
    host.addEventListener('drop', e => {
      e.preventDefault();
      e.stopPropagation();
      const text = e.dataTransfer ? e.dataTransfer.getData('text/plain') : '';
      const target = editor.getTargetAtClientPoint(e.clientX, e.clientY);
      const pos = (target && target.position) || editor.getPosition();
      recordPaste(ed, 'drop', text, pos ? model.getOffsetAt(pos) : 0);
      if (blockPaste || !text || !pos || ended) return;
      ed.pending = 'drop';
      editor.executeEdits('drop', [{ range: new monaco.Range(pos.lineNumber, pos.column, pos.lineNumber, pos.column), text, forceMoveMarkers: true }]);
      ed.pending = null;
      editor.focus();
    }, true);

    editors.set(ed.id, ed);
    if (!active) active = ed;
  }

  // One tick: the ops since the last one and the document hash before and after them.
  function emit(ed) {
    const model = ed.editor.getModel();
    const prev = ed.hash;
    if (ed.ops.length) {
      ed.doc = model.getValue(); // a new string only when the text changed, so idle ticks share it
      ed.hash = sha256(ed.doc);
      ed.shadow = ed.doc;
    }
    const pos = ed.editor.getPosition();
    ed.queue.push({
      tick: {
        seq: ed.seq,
        t: now(),
        ops: ed.ops,
        keys: ed.keys,
        backspaces: ed.backspaces,
        idle_ms: Math.max(0, now() - ed.lastActivity),
        focus: document.hasFocus() && ed.editor.hasTextFocus(),
        cursor: pos ? model.getOffsetAt(pos) : 0,
        doc_len: model.getValueLength(),
        doc_hash: ed.hash,
        prev_hash: prev,
      },
      doc: ed.doc,
    });
    ed.seq++;
    ed.ops = [];
    ed.keys = 0;
    ed.backspaces = 0;
  }

  const hasPending = ed => ed.ops.length > 0 || ed.pastes.some(p => p.seq === ed.seq);

  function tickAll() {
    if (ended) return;
    for (const ed of editors.values()) if (ed === active || hasPending(ed)) emit(ed);
  }

  // ---- sending ----
  async function sendOne(ed) {
    let items = ed.queue.slice(0, MAX_TICKS);
    let pastes = ed.pastes.filter(p => p.seq <= items[items.length - 1].tick.seq);
    if (pastes.length > MAX_PASTES) {
      const cut = pastes[MAX_PASTES - 1].seq;
      items = items.filter(item => item.tick.seq <= cut);
      pastes = pastes.filter(p => p.seq <= cut).slice(0, MAX_PASTES);
    }
    const last = items[items.length - 1];
    let res = null;
    try {
      res = await post(root.dataset.eventsUrl, { question_id: ed.id, ticks: items.map(i => i.tick), pastes, doc: last.doc });
    } catch (e) {}
    const drop = seq => {
      ed.queue = ed.queue.filter(item => item.tick.seq > seq);
      ed.pastes = ed.pastes.filter(p => p.seq > seq);
    };
    if (res && res.ok) {
      const data = await res.json().catch(() => ({}));
      drop(typeof data.acked_seq === 'number' ? data.acked_seq : last.tick.seq);
      return 'ok';
    }
    if (res && res.status === 422) {
      // Never accepted, and retrying cannot change that: drop it rather than block every later tick.
      console.warn('LMS editor batch refused', await res.text().catch(() => ''));
      drop(last.tick.seq);
      return 'ok';
    }
    if (res && res.status === 409) { leave(window.location.href); return 'over'; }
    if (res && [401, 403, 419].includes(res.status)) { leave(root.dataset.loginUrl); return 'over'; }
    failing = true;
    if (res && res.status === 423) show('Locked by the teacher. Your code is not being saved.', 'alert');
    else show('Code not saved. Retrying…', 'alert');
    return 'retry';
  }

  async function drain() {
    for (const ed of editors.values()) {
      while (ed.queue.length) {
        if (await sendOne(ed) !== 'ok') return false;
      }
    }
    if (failing) {
      failing = false;
      show('All changes saved', 'ok');
    }
    return true;
  }

  function send() {
    if (!sending) sending = drain().finally(() => { sending = null; });
    return sending;
  }

  function schedule() {
    if (ended) return;
    const left = (endsAt - performance.now()) / 1000;
    setTimeout(() => { send().finally(schedule); }, left < 30 ? 1000 : 5000);
  }

  // Called by lms-exam.js before a submit: true once every tick is acknowledged.
  window.xgLmsFlush = async () => {
    for (const ed of editors.values()) if (hasPending(ed)) emit(ed);
    if (sending) await sending;
    return send();
  };

  // ---- run ----
  async function run(ed) {
    const button = root.querySelector('[data-run="' + ed.id + '"]');
    const out = root.querySelector('[data-run-output="' + ed.id + '"]');
    const note = root.querySelector('[data-run-status="' + ed.id + '"]');
    const stdin = root.querySelector('[data-stdin="' + ed.id + '"]');
    if (!button || button.disabled || ended) return;
    button.disabled = true;
    note.textContent = 'Running…';
    note.className = 'ide-run-status';
    let res = null;
    try {
      res = await post(root.dataset.runUrl, { question_id: ed.id, code: ed.editor.getValue(), stdin: stdin ? stdin.value : '' });
    } catch (e) {}
    const data = res ? await res.json().catch(() => ({})) : {};
    if (res && res.ok) {
      const ok = data.status === 'ok' || data.exit_code === 0;
      note.textContent = [data.status, data.exit_code === null ? null : 'exit ' + data.exit_code,
        data.time_ms === null ? null : data.time_ms + ' ms'].filter(Boolean).join(' · ') + (data.truncated ? ' · output cut at 64 KB' : '');
      note.className = 'ide-run-status ' + (ok ? 'ok' : 'bad');
      out.className = 'ide-output mono';
      out.textContent = data.stdout || '';
      if (data.stderr) {
        const err = document.createElement('span');
        err.className = 'err';
        err.textContent = (data.stdout ? '\n' : '') + data.stderr;
        out.appendChild(err);
      }
      if (!data.stdout && !data.stderr) out.textContent = '(no output)';
    } else if (res && res.status === 409) {
      leave(window.location.href);
    } else if (res && [401, 403, 419].includes(res.status)) {
      leave(root.dataset.loginUrl);
    } else {
      note.textContent = (data && data.message) || 'The code did not run. Check the connection and try again.';
      note.className = 'ide-run-status bad';
    }
    const wait = res && res.status === 429 ? Number(data.retry_after || 3) * 1000 : 0;
    setTimeout(() => { if (!ended && !locked) button.disabled = false; }, wait);
  }

  // ---- language choice: the code is kept, only highlighting and Run's language change ----
  async function chooseLanguage(ed, select) {
    const previous = ed.language;
    const language = select.value;
    select.disabled = true;
    let res = null;
    try {
      res = await post(root.dataset.languageUrl, { question_id: ed.id, language });
    } catch (e) {}
    select.disabled = ended || locked;
    if (res && res.ok) {
      ed.language = language;
      monaco.editor.setModelLanguage(ed.editor.getModel(), language);
      const file = root.querySelector('[data-file="' + ed.id + '"]');
      if (file) file.textContent = FILES[language] || 'main';
      return;
    }
    select.value = previous;
    if (res && res.status === 409) leave(window.location.href);
    else if (res && [401, 403, 419].includes(res.status)) leave(root.dataset.loginUrl);
    else show('The language was not changed. Try again.', 'alert');
  }

  // ---- question tabs ----
  function showQuestion(id) {
    root.querySelectorAll('[data-tab]').forEach(tab => tab.setAttribute('aria-selected', tab.dataset.tab === String(id) ? 'true' : 'false'));
    root.querySelectorAll('[data-panel]').forEach(panel => { panel.hidden = panel.dataset.panel !== String(id); });
    const ed = editors.get(Number(id));
    if (ed) {
      if (active && active !== ed && hasPending(active)) emit(active);
      active = ed;
      ed.editor.focus();
    }
  }

  root.addEventListener('click', e => {
    const tab = e.target.closest('[data-tab]');
    if (tab) return showQuestion(tab.dataset.tab);
    const button = e.target.closest('[data-run]');
    const ed = button && editors.get(Number(button.dataset.run));
    if (ed) run(ed);
  });
  root.addEventListener('keydown', e => {
    const tab = e.target.closest('[data-tab]');
    if (!tab || !['ArrowLeft', 'ArrowRight'].includes(e.key)) return;
    const tabs = [...root.querySelectorAll('[data-tab]')];
    const next = tabs[(tabs.indexOf(tab) + (e.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length];
    next.focus();
    showQuestion(next.dataset.tab);
  });
  root.addEventListener('change', e => {
    const select = e.target.closest('[data-language]');
    const ed = select && editors.get(Number(select.dataset.language));
    if (ed) chooseLanguage(ed, select);
  });

  // Sent by lms-exam.js: the time is up (no more edits) or the page is being left on purpose.
  root.addEventListener('lms:ended', () => {
    ended = true;
    for (const ed of editors.values()) ed.editor.updateOptions({ readOnly: true });
    root.querySelectorAll('select').forEach(el => { el.disabled = true; });
  });
  root.addEventListener('lms:leave', () => { leaving = true; });

  // Sent by lms-exam.js (P5): the teacher locked or unlocked the attempt, or gave more time.
  function applyLock() {
    for (const ed of editors.values()) ed.editor.updateOptions({ readOnly: ended || locked });
    root.querySelectorAll('select, [data-run]').forEach(el => { el.disabled = ended || locked; });
  }
  root.addEventListener('lms:lock', e => {
    locked = !!(e.detail && e.detail.locked);
    applyLock();
    if (!locked && !ended) send(); // what was queued during the lock
  });
  root.addEventListener('lms:time', e => {
    if (e.detail && typeof e.detail.remaining_s === 'number') endsAt = performance.now() + e.detail.remaining_s * 1000;
  });

  window.addEventListener('beforeunload', e => {
    if (leaving || ended) return;
    if ([...editors.values()].some(ed => ed.queue.length || ed.ops.length)) {
      e.preventDefault();
      e.returnValue = '';
    }
  });

  defineThemes();
  for (const [questionId, start] of Object.entries(JSON.parse(config.textContent))) create(questionId, start);
  if (locked) applyLock();
  else if (active) active.editor.focus();
  setInterval(tickAll, 1000);
  schedule();
})();
