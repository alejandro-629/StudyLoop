import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

// Live updates are optional: without a Reverb key the pages fall back to
// polling, and learner sessions never use WebSockets.
const key = import.meta.env.VITE_REVERB_APP_KEY;

if (key) {
  const scheme = import.meta.env.VITE_REVERB_SCHEME ?? 'https';

  window.Pusher = Pusher;
  window.Echo = new Echo({
    broadcaster: 'reverb',
    key,
    wsHost: import.meta.env.VITE_REVERB_HOST ?? window.location.hostname,
    wsPort: Number(import.meta.env.VITE_REVERB_PORT ?? 80),
    wssPort: Number(import.meta.env.VITE_REVERB_PORT ?? 443),
    forceTLS: scheme === 'https',
    enabledTransports: ['ws', 'wss'],
  });
}
