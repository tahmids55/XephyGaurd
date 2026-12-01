// LMS P6 review page (resources/views/lms/manage/review.blade.php): the replay slider of each code question.
// CSP-safe, no dependencies. The server sends the question's starter code and every tick that changed the
// document, as ops [at, del, ins, kind] in UTF-16 positions (the unit of JavaScript strings), plus `reset` where
// the server kept the editor's own document after a replay it could not follow (AttemptReview::timeline).
// Position k shows the document after the first k frames. Text is shown with textContent only.
(() => {
  const CHECKPOINT = 250; // a document kept every this many frames, so moving back does not replay from 0

  function setup(box) {
    const data = JSON.parse(box.querySelector('[data-replay-data]').textContent);
    const frames = data.frames;
    const slider = box.querySelector('[data-slider]');
    const view = box.querySelector('[data-replay-doc]');
    const label = box.querySelector('[data-replay-label]');
    const checkpoints = [data.base]; // checkpoints[i] = document after i * CHECKPOINT frames
    let pos = 0;
    let doc = data.base;

    const apply = (text, frame) => {
      for (const [at, del, ins] of frame.ops) text = text.slice(0, at) + ins + text.slice(at + del);
      return frame.reset !== null && frame.reset !== undefined ? frame.reset : text;
    };

    function seek(target) {
      target = Math.max(0, Math.min(frames.length, target));
      if (target < pos) {
        // back: start from the nearest known checkpoint at or before the target
        const i = Math.min(Math.floor(target / CHECKPOINT), checkpoints.length - 1);
        pos = i * CHECKPOINT;
        doc = checkpoints[i];
      }
      while (pos < target) {
        doc = apply(doc, frames[pos]);
        pos++;
        if (pos % CHECKPOINT === 0 && checkpoints.length === pos / CHECKPOINT) checkpoints.push(doc);
      }
      view.textContent = doc;
      const frame = frames[pos - 1];
      if (!frame) {
        label.textContent = 'Start (starter code) · ' + doc.length + ' chars';
      } else {
        const time = new Date(frame.t).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
        const kinds = [...new Set(frame.ops.map(op => op[3]).filter(Boolean))].join(', ');
        label.textContent = pos + ' / ' + frames.length + ' · tick ' + frame.seq + ' · ' + time + ' (PC clock) · ' + doc.length + ' chars'
          + (kinds ? ' · ' + kinds : '') + (frame.paste ? ' · paste' : '') + (frame.reset !== null && frame.reset !== undefined ? ' · server resync' : '');
      }
      slider.value = String(pos);
    }

    slider.addEventListener('input', () => seek(Number(slider.value)));
    box.addEventListener('click', e => {
      const step = e.target.closest('[data-step]');
      if (step) seek(pos + Number(step.dataset.step));
    });
    seek(Number(slider.value));
  }

  document.querySelectorAll('[data-replay]').forEach(box => {
    if (box.querySelector('[data-replay-data]')) {
      try { setup(box); } catch (e) { console.warn('LMS replay', e); }
    }
  });
})();
