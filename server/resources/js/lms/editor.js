// LMS code questions (docs/plan/LMS_PLAN.md P4): one CodeMirror 6 editor per code question, bundled by Vite
// (lab PCs have no internet). Every change is recorded as ops {at, del, ins, kind}; once a second the active
// editor emits a tick with its ops, key counts, focus, cursor and the document's SHA-256 before and after.
// Ticks are sent every 5 s (every 1 s in the last 30 s), oldest first, retried until the server acknowledges
// them; the server replays the ops and keeps the code. Pastes and drops are recorded with their full text.
import { EditorState, Compartment } from '@codemirror/state';
import { EditorView, keymap, lineNumbers, highlightActiveLine, highlightActiveLineGutter, drawSelection } from '@codemirror/view';
import { defaultKeymap, history, historyKeymap, indentWithTab } from '@codemirror/commands';
import { indentOnInput, bracketMatching, syntaxHighlighting, defaultHighlightStyle } from '@codemirror/language';
import { closeBrackets, closeBracketsKeymap } from '@codemirror/autocomplete';
import { cpp } from '@codemirror/lang-cpp';
import { python } from '@codemirror/lang-python';
import { java } from '@codemirror/lang-java';
import { sha256 } from './sha256.js';

(() => {
  const root = document.getElementById('lms-exam');
  const config = document.getElementById('lms-editors');
  if (!root || !config) return;

  const MAX_TICKS = 120; // per request, as the server accepts
  const MAX_PASTES = 20;
  const MAX_TEXT = 64 * 1024;
  const token = document.querySelector('meta[name="csrf-token"]').content;
  const status = root.querySelector('[data-save-status]');
  const blockPaste = root.dataset.pastePolicy === 'block_log';
  const endsAt = performance.now() + Number(root.dataset.remaining) * 1000;
  const languages = { c: cpp, cpp, python, java };
  const editable = new Compartment();
  const editors = new Map(); // question id -> editor state
  let active = null; // the editor that ticks every second (the last one focused)
  let lastCopy = null; // text last copied or cut in any exam editor, to tell internal pastes apart
  let sending = null;
  let leaving = false;
  let ended = false;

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

  function kindOf(tr) {
    if (tr.isUserEvent('input.paste')) return 'paste';
    if (tr.isUserEvent('input.drop') || tr.isUserEvent('move.drop')) return 'drop';
    // line moves and copies (Alt+Up/Down, Shift+Alt+Up/Down) re-insert text that is already there
    if (tr.isUserEvent('move') || tr.isUserEvent('input.copyline')) return 'move';
    if (tr.isUserEvent('undo')) return 'undo';
    if (tr.isUserEvent('redo')) return 'redo';
    if (tr.isUserEvent('delete')) return 'delete';
    if (tr.isUserEvent('input')) return 'type';
    return 'other';
  }

  // What CodeMirror puts on the clipboard: the selected text, or whole lines when nothing is selected.
  function copiedText(state) {
    const ranges = state.selection.ranges;
    if (ranges.some(r => !r.empty)) return ranges.filter(r => !r.empty).map(r => state.sliceDoc(r.from, r.to)).join('\n');
    return ranges.map(r => state.doc.lineAt(r.head).text).join('\n');
  }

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

  function create(questionId, start) {
    const host = root.querySelector('[data-editor="' + questionId + '"]');
    if (!host) return;
    const ed = {
      id: Number(questionId), seq: start.seq, ops: [], keys: 0, backspaces: 0, lastActivity: now(),
      pastes: [], queue: [], doc: '', hash: '', view: null,
    };
    const language = languages[start.language];
    ed.view = new EditorView({
      parent: host,
      state: EditorState.create({
        doc: start.doc,
        extensions: [
          lineNumbers(), highlightActiveLineGutter(), highlightActiveLine(), history(), drawSelection(),
          indentOnInput(), bracketMatching(), closeBrackets(), syntaxHighlighting(defaultHighlightStyle, { fallback: true }),
          keymap.of([...closeBracketsKeymap, ...defaultKeymap, ...historyKeymap, indentWithTab]),
          language ? language() : [],
          editable.of([]),
          EditorState.tabSize.of(4),
          EditorView.contentAttributes.of({ spellcheck: 'false', autocorrect: 'off', autocapitalize: 'off' }),
          EditorView.theme({
            '&': { backgroundColor: 'var(--surface)', color: 'var(--text)', fontSize: '14px', minHeight: '240px' },
            '.cm-scroller': { fontFamily: 'var(--f-mono)', minHeight: '240px', maxHeight: '60vh' },
            '.cm-gutters': { backgroundColor: 'var(--surface-2)', color: 'var(--muted)', border: 'none' },
            '.cm-activeLine, .cm-activeLineGutter': { backgroundColor: 'var(--surface-3)' },
            '&.cm-focused': { outline: '2px solid var(--accent)', outlineOffset: '-2px' },
          }),
          EditorView.updateListener.of(update => {
            if (update.focusChanged && update.view.hasFocus) active = ed;
            if (!update.docChanged) return;
            for (const tr of update.transactions) {
              if (!tr.docChanged) continue;
              const kind = kindOf(tr);
              const changes = [];
              tr.changes.iterChanges((fromA, toA, fromB, toB, inserted) => {
                changes.push({ at: fromA, del: toA - fromA, ins: inserted.toString(), kind });
              });
              // From the end backwards, so each op's position is still valid after the ones before it.
              ed.ops.push(...changes.reverse());
            }
            ed.lastActivity = now();
          }),
          EditorView.domEventHandlers({
            keydown(event) {
              ed.keys++;
              if (event.key === 'Backspace' || event.key === 'Delete') ed.backspaces++;
              ed.lastActivity = now();
              return false;
            },
            copy(event, view) { lastCopy = copiedText(view.state); return false; },
            cut(event, view) { lastCopy = copiedText(view.state); return false; },
            dragstart(event, view) { lastCopy = copiedText(view.state); return false; },
            paste(event, view) {
              const text = event.clipboardData ? event.clipboardData.getData('text/plain') : '';
              recordPaste(ed, 'paste', text, view.state.selection.main.from);
              if (!blockPaste) return false;
              event.preventDefault();
              show('Pasting is turned off for this exam', 'watch');
              return true;
            },
            drop(event, view) {
              const text = event.dataTransfer ? event.dataTransfer.getData('text/plain') : '';
              const at = view.posAtCoords({ x: event.clientX, y: event.clientY });
              recordPaste(ed, 'drop', text, at === null ? view.state.selection.main.from : at);
              if (!blockPaste) return false;
              event.preventDefault();
              return true;
            },
          }),
        ],
      }),
    });
    ed.doc = ed.view.state.doc.toString();
    ed.hash = sha256(ed.doc);
    editors.set(ed.id, ed);
    if (!active) active = ed;
  }

  // One tick: the ops since the last one and the document hash before and after them.
  function emit(ed) {
    const state = ed.view.state;
    const prev = ed.hash;
    if (ed.ops.length) {
      ed.doc = state.doc.toString(); // a new string only when the text changed, so idle ticks share it
      ed.hash = sha256(ed.doc);
    }
    ed.queue.push({
      tick: {
        seq: ed.seq,
        t: now(),
        ops: ed.ops,
        keys: ed.keys,
        backspaces: ed.backspaces,
        idle_ms: Math.max(0, now() - ed.lastActivity),
        focus: document.hasFocus() && ed.view.hasFocus,
        cursor: state.selection.main.head,
        doc_len: state.doc.length,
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

  function tickAll() {
    if (ended) return;
    for (const ed of editors.values()) {
      if (ed === active || ed.ops.length || ed.pastes.some(p => p.seq === ed.seq)) emit(ed);
    }
  }

  // The oldest unacknowledged ticks of one editor, with the pastes made during them.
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
    if (res && res.status === 423) { show('Locked by the teacher. Your code is not being saved.', 'alert'); return 'retry'; }
    show('Code not saved. Retrying…', 'alert');
    return 'retry';
  }

  async function drain() {
    for (const ed of editors.values()) {
      while (ed.queue.length) {
        const result = await sendOne(ed);
        if (result !== 'ok') return false;
      }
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
    for (const ed of editors.values()) if (ed.ops.length || ed.pastes.some(p => p.seq === ed.seq)) emit(ed);
    if (sending) await sending;
    return send();
  };

  async function run(ed, button) {
    const out = root.querySelector('[data-run-output="' + ed.id + '"]');
    const note = root.querySelector('[data-run-status="' + ed.id + '"]');
    const stdin = root.querySelector('[data-stdin="' + ed.id + '"]');
    button.disabled = true;
    note.textContent = 'Running…';
    let res = null;
    try {
      res = await post(root.dataset.runUrl, { question_id: ed.id, code: ed.view.state.doc.toString(), stdin: stdin ? stdin.value : '' });
    } catch (e) {}
    const data = res ? await res.json().catch(() => ({})) : {};
    if (res && res.ok) {
      const parts = [data.status, data.exit_code === null ? null : 'exit ' + data.exit_code, data.time_ms === null ? null : data.time_ms + ' ms'];
      note.textContent = parts.filter(Boolean).join(' · ') + (data.truncated ? ' · output cut at 64 KB' : '');
      out.textContent = (data.stdout || '') + (data.stderr ? (data.stdout ? '\n' : '') + data.stderr : '');
      if (!out.textContent) out.textContent = '(no output)';
      out.hidden = false;
    } else if (res && res.status === 409) {
      leave(window.location.href);
    } else if (res && [401, 403, 419].includes(res.status)) {
      leave(root.dataset.loginUrl);
    } else {
      note.textContent = (data && data.message) || 'The code did not run. Check the connection and try again.';
    }
    const wait = res && res.status === 429 ? Number(data.retry_after || 3) * 1000 : 0;
    setTimeout(() => { if (!ended) button.disabled = false; }, wait);
  }

  root.addEventListener('click', e => {
    const button = e.target.closest('[data-run]');
    const ed = button && editors.get(Number(button.dataset.run));
    if (ed) run(ed, button);
  });

  // Sent by lms-exam.js: the time is up (no more edits) or the page is being left on purpose.
  root.addEventListener('lms:ended', () => {
    ended = true;
    for (const ed of editors.values()) {
      ed.view.dispatch({ effects: editable.reconfigure([EditorState.readOnly.of(true), EditorView.editable.of(false)]) });
    }
  });
  root.addEventListener('lms:leave', () => { leaving = true; });

  window.addEventListener('beforeunload', e => {
    if (leaving || ended) return;
    const pending = [...editors.values()].some(ed => ed.queue.length || ed.ops.length);
    if (pending) {
      e.preventDefault();
      e.returnValue = '';
    }
  });

  for (const [questionId, start] of Object.entries(JSON.parse(config.textContent))) create(questionId, start);
  setInterval(tickAll, 1000);
  schedule();
})();
