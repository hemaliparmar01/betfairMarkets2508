export function createBroadcastAuthBatch({ endpoint, csrfToken, fetchRequest = globalThis.fetch, schedule = setTimeout, wait = 30 }) {
    const pending = new Map();
    let timer = null;
    function finish(entry, error, data = null) {
        pending.delete(entry.key);
        for (const callback of entry.callbacks) {
            try { callback(error, data); }
            catch (failure) { globalThis.reportError?.(failure); }
        }
    }
    async function send(entries) {
        let result;
        let failure = null;
        try {
            const response = await fetchRequest(endpoint, {
                method: 'POST', credentials: 'same-origin',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken() },
                body: JSON.stringify({ socket_id: entries[0].socketId, channels: entries.map(entry => entry.channelName) }),
            });
            if (!response.ok) throw Object.assign(new Error('Channel authorization failed.'), { status: response.status });
            result = await response.json();
        } catch (error) { failure = error; }
        for (const entry of entries) {
            const authorization = result?.authorizations?.[entry.channelName];
            if (failure) finish(entry, failure);
            else if (typeof authorization?.auth === 'string' && authorization.auth.length > 0) finish(entry, null, authorization);
            else finish(entry, Object.assign(new Error('Channel access denied.'), { status: result?.errors?.[entry.channelName]?.status ?? 403 }));
        }
    }
    function flush() {
        timer = null;
        const sockets = new Map();
        for (const entry of pending.values()) {
            if (entry.sent) continue;
            entry.sent = true;
            if (!sockets.has(entry.socketId)) sockets.set(entry.socketId, []);
            sockets.get(entry.socketId).push(entry);
        }
        for (const entries of sockets.values()) {
            for (let index = 0; index < entries.length; index += 50) void send(entries.slice(index, index + 50));
        }
    }
    return ({ socketId, channelName }, callback) => {
        const key = JSON.stringify([socketId, channelName]);
        if (pending.has(key)) { pending.get(key).callbacks.push(callback); return; }
        pending.set(key, { key, socketId, channelName, callbacks: [callback], sent: false });
        if (timer === null) timer = schedule(flush, wait);
    };
}
