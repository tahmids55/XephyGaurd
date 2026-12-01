// LMS live control (P5): listens on one private Reverb channel and re-sends each `attempt.changed` push as a
// DOM event (`xg:lms-live`, detail = Attempt::state()) for the page's own script (js/lms-exam.js on the
// student's exam page, js/lms-live.js on the teacher's live grid). The page names the channel and the auth
// endpoint on one element: data-live-channel and data-live-auth. Those scripts also poll, so a page whose
// push does not arrive (Reverb down, socket blocked) still follows within seconds.
import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

const meta = (n) => document.querySelector(`meta[name="${n}"]`)?.content;
const host = document.querySelector('[data-live-channel]');
const channel = host?.dataset.liveChannel;
const key = meta('reverb-key');

if (channel && key) {
    // Reverb is reached through nginx on the same origin (path /app), as on the dashboard (resources/js/echo.js).
    const secure = window.location.protocol === 'https:';
    const echo = new Echo({
        broadcaster: 'reverb',
        Pusher,
        key,
        wsHost: window.location.hostname,
        wsPort: Number(window.location.port || (secure ? 443 : 80)),
        wssPort: Number(window.location.port || 443),
        forceTLS: secure,
        enabledTransports: ['ws', 'wss'],
        authEndpoint: host.dataset.liveAuth || '/broadcasting/auth',
        auth: { headers: { 'X-CSRF-TOKEN': meta('csrf-token'), Accept: 'application/json' } },
    });
    echo.private(channel).listen('.attempt.changed', (state) => {
        document.dispatchEvent(new CustomEvent('xg:lms-live', { detail: state }));
    });
}
