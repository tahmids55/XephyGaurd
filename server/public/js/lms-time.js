// LMS start countdowns and the timezone check (no inline script: the CSP allows 'self' only).
// [data-starts-in="<s>"]: seconds until the exam starts, by the server clock at render time; the text counts down
// from it with this page's own monotonic clock, so a wrong PC clock does not matter. At zero it shows its
// data-started text. On the exam sign-in page, [data-exam-countdown] follows the selected <option data-starts-in>.
// [data-tz-check] (rendered with display:none): shown when this computer's UTC offset differs from the lab
// timezone's (data-lab-offset, minutes).
(() => {
  const loaded = performance.now();
  const left = s => Math.max(0, Math.ceil(Number(s) - (performance.now() - loaded) / 1000));
  const two = n => String(n).padStart(2, '0');
  const offset = min => (min < 0 ? '-' : '+') + two(Math.floor(Math.abs(min) / 60)) + ':' + two(Math.abs(min) % 60);

  function format(s) {
    const d = Math.floor(s / 86400);
    const h = Math.floor((s % 86400) / 3600);
    const m = Math.floor((s % 3600) / 60);
    if (d > 0) return `${d} d ${h} h`;
    if (h > 0) return `${h} h ${two(m)} min`;
    return `${two(m)}:${two(s % 60)}`;
  }

  function show(el, seconds) {
    const s = left(seconds);
    el.textContent = s > 0 ? (el.dataset.prefix ?? 'Starts in ') + format(s) : (el.dataset.started ?? 'Started');
    el.classList.toggle('is-started', s === 0);
  }

  const timers = [...document.querySelectorAll('[data-starts-in]')].filter(el => el.tagName !== 'OPTION');
  const examCountdown = document.querySelector('[data-exam-countdown]');
  const examSelect = document.querySelector('select[name="exam_id"]');

  function tick() {
    timers.forEach(el => show(el, el.dataset.startsIn));
    if (examCountdown && examSelect) {
      const option = examSelect.selectedOptions[0];
      const seconds = option ? Number(option.dataset.startsIn || 0) : 0;
      examCountdown.hidden = !option || seconds === 0;
      if (!examCountdown.hidden) show(examCountdown, seconds);
    }
  }
  if (timers.length || examCountdown) {
    tick();
    setInterval(tick, 1000);
    if (examSelect) examSelect.addEventListener('change', tick);
  }

  document.querySelectorAll('[data-tz-check]').forEach(el => {
    const here = -new Date().getTimezoneOffset();
    const lab = Number(el.dataset.labOffset);
    if (Number.isNaN(lab) || here === lab) return;
    el.querySelector('[data-tz-text]').textContent =
      `Times here are in the lab timezone ${el.dataset.labTz} (UTC${offset(lab)}), but this computer is on UTC${offset(here)}. ` +
      'A start time you type is read as lab time. An admin can change the lab timezone under Lab → Settings.';
    el.style.display = ''; // starts as display:none (.note's display:flex would beat [hidden])
  });
})();
