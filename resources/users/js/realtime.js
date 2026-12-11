import Echo from 'laravel-echo';
import Pusher from 'pusher-js';
import { createBroadcastAuthBatch } from './broadcastAuthBatch.js';

let lifecycleBound = false;
export function getRealtime() {
    if (!window.Echo && import.meta.env.VITE_REVERB_APP_KEY) {
        window.Pusher = Pusher;
        const endpoint = document.querySelector('meta[name="broadcast-auth-batch-url"]')?.content;
        window.Echo = new Echo({
            broadcaster: 'reverb', key: import.meta.env.VITE_REVERB_APP_KEY,
            wsHost: import.meta.env.VITE_REVERB_HOST,
            wsPort: import.meta.env.VITE_REVERB_PORT ?? 80,
            wssPort: import.meta.env.VITE_REVERB_PORT ?? 443,
            forceTLS: (import.meta.env.VITE_REVERB_SCHEME ?? 'https') === 'https',
            enabledTransports: ['ws', 'wss'],
            ...(endpoint ? { channelAuthorization: { customHandler: createBroadcastAuthBatch({
                endpoint, csrfToken: () => document.querySelector('meta[name="csrf-token"]')?.content ?? '',
            }) } } : {}),
        });
    }
    if (window.Echo && !lifecycleBound) {
        lifecycleBound = true;
        window.addEventListener('pagehide', () => window.Echo?.disconnect());
        window.addEventListener('pageshow', event => { if (event.persisted) window.Echo?.connect(); });
    }
    return window.Echo ?? null;
}
