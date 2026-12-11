import { getRealtime } from './realtime.js';
import '../css/platform-alerts.css';

export function startPlatformAlerts(alertContainer = document.getElementById('alert-popup-container')) {
    if (!alertContainer || alertContainer.dataset.alertsStarted === '1') return null;
    alertContainer.dataset.alertsStarted = '1';
    const storageKey = `bf:platform-alerts:${alertContainer.dataset.customerId}`;
    let saved;
    try { saved = JSON.parse(sessionStorage.getItem(storageKey) || 'null'); } catch { saved = null; }
    const initialSince = Number(alertContainer.dataset.since);
    let since = Number.isFinite(saved?.since) ? Math.max(saved.since, initialSince - 90) : initialSince;
    let popupCursor = Number.isSafeInteger(saved?.cursor) && saved.cursor >= 0 ? saved.cursor : 0;
    const receivedAlerts = new Set(Array.isArray(saved?.ids) ? saved.ids.filter(id => typeof id === 'string').slice(-200) : []);
    let active = true;
    let polling = false;
    let stopped = false;
    let request = null;
    const persist = () => {
        try { sessionStorage.setItem(storageKey, JSON.stringify({ since, cursor: popupCursor, ids: [...receivedAlerts] })); } catch { /* Alerts also work when storage is disabled. */ }
    };
    const notificationRequest = async (url, method, body, signal) => {
        const response = await fetch(url, {
            method, credentials: 'same-origin', cache: 'no-store', signal,
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '' },
            ...(body === undefined ? {} : { body: JSON.stringify(body) }),
        });
        if (!response.ok) throw Object.assign(new Error('Unable to update platform alerts.'), { status: response.status });
        return response.json();
    };
    const updateNotificationStatus = state => {
        alertContainer.dataset.popupEnabled = state.popup_enabled ? '1' : '0';
        if (!state.popup_enabled) alertContainer.replaceChildren();
        if ('connected' in state) document.dispatchEvent(new CustomEvent('bf:notifications-changed', { detail: state }));
    };
    const showPlatformAlert = alert => {
        const id = String(alert.alert_id ?? '');
        if (!active || document.hidden || alertContainer.dataset.popupEnabled !== '1' || !['ltd', 'goal'].includes(alert.alert_type) || !id || receivedAlerts.has(id)) return;
        if (Number.isFinite(alert.created_at) && (alert.created_at < Date.now() / 1000 - 90 || alert.created_at > Date.now() / 1000 + 5)) return;
        if (!alert.templates?.en || typeof alert.match !== 'string') return;
        receivedAlerts.add(id);
        if (receivedAlerts.size > 200) receivedAlerts.delete(receivedAlerts.values().next().value);
        persist();
        const language = document.documentElement.lang.toLowerCase().split('-')[0];
        const t = alert.templates[language] || alert.templates.en;
        const popup = document.createElement('article');
        popup.className = 'bf-platform-alert';
        popup.setAttribute('role', 'status');
        popup.innerHTML = `<header><strong data-title></strong><button type="button" data-close aria-label="${(globalThis.bfTranslations?.["Close"] ?? "Close")}">×</button></header><p data-live></p><p data-match></p><p data-league></p><p data-time></p><p data-odds></p><p data-strategy></p><footer><a data-view></a><button type="button" data-mute></button></footer>`;
        popup.querySelector('[data-title]').textContent = `${alert.alert_type === 'goal' ? '⚽' : '🔔'} ${t.title}`;
        popup.querySelector('[data-live]').textContent = alert.alert_type === 'goal' ? '' : t.status_label;
        popup.querySelector('[data-match]').textContent = `⚽ ${alert.match}`;
        popup.querySelector('[data-league]').textContent = `🏆 ${alert.league}`;
        const clock = alert.minute == null ? '' : `${alert.minute}' ${t.minute_label}`;
        popup.querySelector('[data-time]').textContent = alert.match_status === 'Prematch' ? t.status_label
            : `${t.score_label}: ${alert.score ?? '—'}${clock ? ' · ' + clock : ''}`;
        const quote = alert.betfair_back ?? (alert.match_status == null ? alert.draw_lay : null);
        popup.querySelector('[data-odds]').textContent = alert.alert_type === 'ltd' ? `📈 ${t.odds_label}: ${quote == null ? '—' : Number(quote).toFixed(2)}` : '';
        popup.querySelector('[data-strategy]').textContent = alert.alert_type === 'goal'
            ? `${!alert.result_status || alert.result_status === 'won' ? '✅' : '📣'} ${t.status_label}` : `🎯 ${t.strategy_label}`;
        const view = popup.querySelector('[data-view]');
        view.textContent = t.view_btn;
        const target = new URL(alert.url || '/', window.location.origin);
        view.href = target.origin === window.location.origin ? target.href : '/';
        const mute = popup.querySelector('[data-mute]');
        mute.textContent = `🔕 ${t.mute_btn || ((globalThis.bfTranslations?.["Don't show again"] ?? "Don't show again"))}`;
        mute.addEventListener('click', async () => {
            if (!window.confirm((globalThis.bfTranslations?.["Disable platform pop-up alerts? Telegram preferences will stay unchanged."] ?? "Disable platform pop-up alerts? Telegram preferences will stay unchanged."))) return;
            mute.disabled = true;
            try {
                updateNotificationStatus(await notificationRequest(alertContainer.dataset.preferencesUrl, 'PATCH', { popup_enabled: false }), true);
            } catch (error) {
                mute.textContent = error.message;
                mute.disabled = false;
            }
        });
        let remaining = Math.min(25000, alert.created_at ? Math.max(0, (alert.created_at + 90) * 1000 - Date.now()) : 25000);
        let started = performance.now();
        let dismiss = setTimeout(() => popup.remove(), remaining);
        popup.querySelector('[data-close]').addEventListener('click', () => { clearTimeout(dismiss); popup.remove(); });
        popup.addEventListener('mouseenter', () => { clearTimeout(dismiss); remaining = Math.max(0, remaining - (performance.now() - started)); });
        popup.addEventListener('mouseleave', () => { started = performance.now(); dismiss = setTimeout(() => popup.remove(), remaining); });
        if (alertContainer.children.length >= 3) alertContainer.firstElementChild.remove();
        alertContainer.append(popup);
        if (!window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) popup.animate?.([{ transform: 'translateX(110%)', opacity: 0 }, { transform: 'translateX(0)', opacity: 1 }], { duration: 300 });
    };
    let echo = null;
    try { echo = getRealtime(); } catch { /* HTTP recovery remains available if the WebSocket cannot initialize. */ }
    echo?.private(`customers.${alertContainer.dataset.customerId}.alerts`)
        .listen('.notifications.changed', updateNotificationStatus)
        .listen('.notification.tested', state => document.dispatchEvent(new CustomEvent('bf:notification-tested', { detail: state })))
        .listen('.alert.received', showPlatformAlert);
    const poll = async () => {
        if (!Number.isFinite(since)) since = Number(alertContainer.dataset.since);
        if (polling || stopped || !active || document.hidden || !Number.isFinite(since) || !alertContainer.dataset.popupsUrl) return;
        polling = true;
        const controller = new AbortController();
        request = controller;
        try {
            const url = new URL(alertContainer.dataset.popupsUrl, window.location.origin);
            url.searchParams.set('after', popupCursor);
            url.searchParams.set('since', Math.floor(since));
            const data = await notificationRequest(url, 'GET', undefined, controller.signal);
            if (!active || controller.signal.aborted) return;
            updateNotificationStatus(data);
            if (Array.isArray(data.alerts)) data.alerts.forEach(showPlatformAlert);
            if (Number.isSafeInteger(data.cursor) && data.cursor >= popupCursor) popupCursor = data.cursor;
            persist();
        } catch (error) {
            if ([401, 403, 419].includes(error.status)) { stopped = true; alertContainer.replaceChildren(); }
        } finally {
            if (request === controller) { request = null; polling = false; }
        }
    };
    let timer = window.setInterval(poll, 5000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) poll(); });
    window.addEventListener('pagehide', () => {
        active = false; persist(); request?.abort(); request = null; polling = false;
        window.clearInterval(timer); alertContainer.replaceChildren();
    });
    window.addEventListener('pageshow', event => {
        active = true;
        if (event.persisted) timer = window.setInterval(poll, 5000);
        poll();
    });
    echo?.connector?.pusher?.connection?.bind('connected', poll);
    const initialPoll = poll();
    return { initialPoll, poll };
}

startPlatformAlerts();
