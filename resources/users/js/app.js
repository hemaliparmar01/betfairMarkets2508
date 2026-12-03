import { preserveLiveLayout } from './liveLayout.js';
window.preserveLiveLayout = preserveLiveLayout;
import { createMarketChartLoader } from './marketCharts.js';
const marketCharts = createMarketChartLoader();
window.replaceMatchDetailContent = marketCharts.replaceContent;
import { createMarketQuoteStream, mergeMarketQuote, marketStreamKey, marketHasActiveLiquidity } from './marketActivityStream.js';
window.createMarketQuoteStream = createMarketQuoteStream;
window.mergeMarketQuote = mergeMarketQuote;
window.marketStreamKey = marketStreamKey;
window.marketHasActiveLiquidity = marketHasActiveLiquidity;
import { updateFixtureRows } from './auth/dom.js';
import { watchSubscriptionStatus } from './subscriptionStatus.js';
import { bindCheckoutConsent } from './checkoutConsent.js';
import { flashMarketValue } from './marketValueFlash.js';
import { createMarketRefreshLoop } from './marketRefreshLoop.js';
window.createMarketRefreshLoop = createMarketRefreshLoop;
window.flashMarketValue = flashMarketValue;
document.querySelectorAll('[data-checkout-consent]').forEach(bindCheckoutConsent);
watchSubscriptionStatus(document.querySelector('[data-subscription-status]'));
window.updateFixtureRows = updateFixtureRows;
import { watchRacingFeed } from './racingFeed.js';
import Echo from 'laravel-echo';
import Pusher from 'pusher-js';
import { createBroadcastAuthBatch } from './broadcastAuthBatch.js';

window.Pusher = Pusher;
window.watchRacingFeed = watchRacingFeed;
const batchAuthEndpoint = document.querySelector('meta[name="broadcast-auth-batch-url"]')?.content;

window.Echo = new Echo({
    broadcaster: 'reverb',
    key: import.meta.env.VITE_REVERB_APP_KEY,
    wsHost: import.meta.env.VITE_REVERB_HOST,
    wsPort: import.meta.env.VITE_REVERB_PORT ?? 80,
    wssPort: import.meta.env.VITE_REVERB_PORT ?? 443,
    forceTLS: (import.meta.env.VITE_REVERB_SCHEME ?? 'https') === 'https',
    enabledTransports: ['ws', 'wss'],
    ...(batchAuthEndpoint ? { channelAuthorization: { customHandler: createBroadcastAuthBatch({
        endpoint: batchAuthEndpoint,
        csrfToken: () => document.querySelector('meta[name="csrf-token"]')?.content ?? '',
    }) } } : {}),
});

const realtimeClient = window.Echo.connector.pusher;

window.addEventListener('pagehide', () => {
    realtimeClient.disconnect();
    notificationViewActive = false;
    clearTimeout(connectionExpiry);
    clearInterval(connectionPolling);
    connectionPolling = null;
    connectionStatusRequest?.abort();
    connectionStatusRequest = null;
});

window.addEventListener('pageshow', (event) => {
    if (event.persisted) {
        realtimeClient.connect();
        notificationViewActive = true;
        if (notificationPage && latestNotificationState) updateNotificationStatus(latestNotificationState);
    }
});

document.querySelector('[data-locale-switch]')?.addEventListener('submit', (event) => {
    if (event.submitter?.value) window.updateBrandingAssets?.(event.submitter.value);
    const target = new URL(window.location.href);
    const filter = document.querySelector('.filter-pill.active');
    const market = document.querySelector('.market-dropdown');
    if (filter) target.searchParams.set('type', filter.dataset.filter);
    if (market) target.searchParams.set('market_name', market.value);
    event.currentTarget.elements.return_to.value = target.pathname + target.search + target.hash;
});

// ===== SCROLL TOP =====
// const scrollTop = document.getElementById('scrollTop');
// window.addEventListener('scroll', function() {
//     scrollTop.classList.toggle('visible', window.scrollY > 300);
// });
// scrollTop.addEventListener('click', function() {
//     window.scrollTo({
//         top: 0,
//         behavior: 'smooth'
//     });
// });

const pinnacleCountryLeagues = (picker, country) => {
    const group = country.dataset.pinnacleCountry;
    const countries = group
        ? [...picker.querySelectorAll('[data-pinnacle-country]')].filter(input => input.dataset.pinnacleCountry === group)
        : [country];
    return countries.flatMap(input => [...input.closest('fieldset').querySelectorAll('[data-pinnacle-league]')]);
};

const syncPinnacleCountries = picker => {
    const selectAll = picker.querySelector('[data-pinnacle-select-all]');
    if (selectAll) {
        const leagues = [...picker.querySelectorAll('[data-pinnacle-league]')];
        selectAll.checked = leagues.length > 0 && leagues.every(league => league.checked);
        selectAll.indeterminate = !selectAll.checked && leagues.some(league => league.checked);
    }

    picker.querySelectorAll('[data-pinnacle-country]').forEach(country => {
        const leagues = pinnacleCountryLeagues(picker, country);
        country.checked = leagues.every(league => league.checked);
        country.indeterminate = !country.checked && leagues.some(league => league.checked);
    });
};

document.addEventListener('change', event => {
    const picker = event.target.closest('[data-pinnacle-league-picker]');
    if (!picker) return;
    const country = event.target.closest('[data-pinnacle-country]');
    const leagues = event.target.matches('[data-pinnacle-select-all]')
        ? picker.querySelectorAll('[data-pinnacle-league]')
        : country ? pinnacleCountryLeagues(picker, country) : [];
    leagues.forEach(input => { input.checked = event.target.checked; });
    syncPinnacleCountries(picker);
}, true);

const alertContainer = document.getElementById('alert-popup-container');
const notificationPage = document.getElementById('notification-settings');
const notificationFeedback = document.getElementById('notification-feedback');
const notificationState = document.getElementById('notification-state');
let connectionExpiry;
let connectionPolling = null;
let connectionExpiresAt = 0;
let connectionStatusRequest = null;
let telegramAction = null;
let latestNotificationState;
let notificationViewActive = true;

const notificationRequest = async (url, method, body, signal) => {
    const response = await fetch(url, {
        method, credentials: 'same-origin', signal,
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
        ...(body === undefined ? {} : { body: JSON.stringify(body) }),
    });
    const data = await response.json();
    if (!response.ok) throw Object.assign(new Error(data.message || (globalThis.bfTranslations?.["Notification request failed."] ?? "Notification request failed.")), { status: response.status });
    return data;
};

const updateNotificationStatus = (state, preferences = false) => {
    if (alertContainer) {
        alertContainer.dataset.popupEnabled = state.popup_enabled ? '1' : '0';
        if (!state.popup_enabled) alertContainer.replaceChildren();
    }
    if (!notificationPage) return;
    if (telegramAction === 'connect' && connectionExpiresAt && Date.now() >= connectionExpiresAt && !state.connected) {
        state = { ...state, error: (globalThis.bfTranslations?.["Telegram connection token expired. Please connect again."] ?? "Telegram connection token expired. Please connect again.") };
    }
    latestNotificationState = state;
    if (state.connected || state.error) {
        if (telegramAction === 'connect') {
            notificationFeedback.textContent = state.connected ? (globalThis.bfTranslations?.["Telegram connected successfully."] ?? "Telegram connected successfully.") : state.error;
            telegramAction = null;
        }
        connectionExpiresAt = 0;
    }
    if (telegramAction !== 'connect' || !notificationViewActive || !notificationPage.isConnected) {
        clearTimeout(connectionExpiry);
        clearInterval(connectionPolling);
        connectionPolling = null;
        connectionStatusRequest?.abort();
        connectionStatusRequest = null;
    } else if (connectionExpiresAt && connectionPolling === null) {
        connectionPolling = setInterval(async () => {
            if (!notificationPage.isConnected) {
                updateNotificationStatus(latestNotificationState);
                return;
            }
            if (connectionStatusRequest) return;
            const controller = new AbortController();
            connectionStatusRequest = controller;
            try {
                const status = await notificationRequest(notificationPage.dataset.statusUrl, 'GET', undefined, controller.signal);
                if (!controller.signal.aborted) updateNotificationStatus(status);
            } catch (error) {
                if (error.name === 'AbortError') return;
                notificationFeedback.textContent = error.message;
                if (error.status >= 400 && error.status < 500 && ![408, 429].includes(error.status)) {
                    updateNotificationStatus({ ...latestNotificationState, error: error.message });
                }
            } finally {
                if (connectionStatusRequest === controller) connectionStatusRequest = null;
            }
        }, 3000);
        connectionExpiry = setTimeout(() => {
            updateNotificationStatus({ ...latestNotificationState, error: (globalThis.bfTranslations?.["Telegram connection token expired. Please connect again."] ?? "Telegram connection token expired. Please connect again.") });
        }, Math.max(0, connectionExpiresAt - Date.now()));
    }
    if (!notificationPage.isConnected) return;
    document.getElementById('tgStatusConnected').style.display = state.connected ? 'flex' : 'none';
    document.getElementById('tgStatusDisconnected').style.display = !state.connected && !state.error ? 'flex' : 'none';
    document.getElementById('tgStatusError').style.display = !state.connected && state.error ? 'flex' : 'none';
    document.getElementById('tgUsername').textContent = state.username ? `@${state.username}` : 'Telegram';
    document.getElementById('tgErrorText').textContent = state.error || '';
    document.getElementById('btnTestNotification').disabled = !state.connected;
    const button = document.getElementById('btnConnectTelegram');
    const actions = document.getElementById(state.connected ? 'tgStatusConnected' : state.error ? 'tgStatusError' : 'tgStatusDisconnected').querySelector('.tg-status-actions');
    if (button.parentElement !== actions) actions.append(button);
    button.className = state.connected ? button.dataset.disconnectClass : button.dataset.connectClass;
    button.disabled = telegramAction !== null;
    button.querySelector('i').className = state.connected ? "fas fa-unlink" : "fas fa-link";
    button.querySelector('[data-telegram-action-label]').textContent = telegramAction === 'connect' ? (globalThis.bfTranslations?.["Connecting..."] ?? "Connecting...") : telegramAction === 'disconnect' ? (globalThis.bfTranslations?.["Disconnecting..."] ?? "Disconnecting...") : state.connected ? (globalThis.bfTranslations?.["Disconnect Telegram"] ?? "Disconnect Telegram") : (globalThis.bfTranslations?.["Connect Telegram"] ?? "Connect Telegram");
    if (preferences) {
        notificationPage.querySelectorAll('[data-notification-filter]').forEach(input => { input.checked = Boolean(state.preferences[input.dataset.notificationFilter]); });
        document.getElementById('popup-enabled').checked = state.popup_enabled;
        const filters = state.pinnacle_filters;
        const picker = notificationPage.querySelector('[data-pinnacle-league-picker]');
        notificationPage.querySelector('[data-pinnacle-higher]').checked = filters.higher;
        notificationPage.querySelector('[data-pinnacle-shock]').checked = Boolean(filters.shock);
        picker.querySelectorAll('[data-pinnacle-league]').forEach(input => { input.checked = filters.leagues?.includes(input.value) ?? false; });
        syncPinnacleCountries(picker);
    }
};

if (notificationPage && notificationState) {
    updateNotificationStatus(JSON.parse(notificationState.textContent), true);
    notificationPage.addEventListener('click', async event => {
        const item = event.target.closest('[data-filter]');
        if (item && event.target.tagName !== 'INPUT') {
            const input = item.querySelector('input');
            input.checked = !input.checked;
        }
        const button = event.target.closest('button');
        if (!button || button.disabled) return;
        event.preventDefault();
        button.disabled = true;
        const label = button.innerHTML;
        button.closest('.save-bar, .tg-card')?.append(notificationFeedback);
        notificationFeedback.textContent = '';
        notificationFeedback.setAttribute('role', 'status');
        let telegramWindow;
        try {
            if (button.id === 'btnConnectTelegram' && !latestNotificationState.connected) {
                telegramAction = 'connect';
                updateNotificationStatus({ ...latestNotificationState, error: null });
                telegramWindow = window.open('about:blank', '_blank');
                if (telegramWindow) telegramWindow.opener = null;
                const data = await notificationRequest(notificationPage.dataset.connectUrl, 'POST');
                const destination = data.url || data.web_url;
                if (telegramWindow) telegramWindow.location.replace(destination);
                else window.location.assign(destination);
                notificationFeedback.textContent = (globalThis.bfTranslations?.["Open @BFMarketsAlertsBot and press Start to finish connecting."] ?? "Open @BFMarketsAlertsBot and press Start to finish connecting.");
                if (data.web_url) {
                    const webFallback = document.createElement('a');
                    webFallback.href = data.web_url;
                    webFallback.target = '_blank';
                    webFallback.rel = 'noopener noreferrer';
                    webFallback.className = 'font-semibold underline';
                    webFallback.textContent = (globalThis.bfTranslations?.["Use Telegram Web"] ?? "Use Telegram Web");
                    notificationFeedback.append(' ', webFallback);
                }
                if (!latestNotificationState.connected && telegramAction === 'connect') {
                    connectionExpiresAt = Date.now() + data.expires_in * 1000;
                    updateNotificationStatus(latestNotificationState);
                }
            } else if (button.id === 'btnConnectTelegram') {
                telegramAction = 'disconnect';
                updateNotificationStatus(latestNotificationState);
                updateNotificationStatus(await notificationRequest(notificationPage.dataset.disconnectUrl, 'DELETE'));
                notificationFeedback.textContent = (globalThis.bfTranslations?.["Telegram disconnected. Your preferences are saved."] ?? "Telegram disconnected. Your preferences are saved.");
            } else if (button.id === 'btnSavePreferences') {
                button.textContent = (globalThis.bfTranslations?.["Saving..."] ?? "Saving...");
                const preferences = Object.fromEntries(Array.from(notificationPage.querySelectorAll('[data-notification-filter]'), input => [input.dataset.notificationFilter, input.checked]));
                const picker = notificationPage.querySelector('[data-pinnacle-league-picker]');
                const leagues = Array.from(picker.querySelectorAll('[data-pinnacle-league]:checked'), input => input.value);
                const pinnacle_filters = {
                    higher: notificationPage.querySelector('[data-pinnacle-higher]').checked,
                    shock: notificationPage.querySelector('[data-pinnacle-shock]').checked,
                    leagues: leagues.length ? leagues : null,
                };
                updateNotificationStatus(await notificationRequest(alertContainer.dataset.preferencesUrl, 'PATCH', {
                    preferences, popup_enabled: document.getElementById('popup-enabled').checked, pinnacle_filters,
                }), true);
                notificationFeedback.textContent = (globalThis.bfTranslations?.["Notification preferences saved successfully."] ?? "Notification preferences saved successfully.");
            } else if (button.id === 'btnTestNotification') {
                const data = await notificationRequest(notificationPage.dataset.testUrl, 'POST', { request_id: crypto.randomUUID() });
                notificationFeedback.textContent = data.message;
            }
        } catch (error) {
            if (telegramWindow) telegramWindow.close();
            if (button.id === 'btnConnectTelegram' && telegramAction === 'connect') updateNotificationStatus({ ...latestNotificationState, error: error.message });
            notificationFeedback.textContent = error.message;
            notificationFeedback.setAttribute('role', 'alert');
        } finally {
            button.disabled = false;
            if (button.id === 'btnSavePreferences') button.innerHTML = label;
            if (button.id === 'btnConnectTelegram' && (telegramAction === 'disconnect' || !connectionExpiresAt)) telegramAction = null;
            updateNotificationStatus(latestNotificationState);
        }
    });
}

if (alertContainer) {
    const receivedAlerts = new Set();
    const showPlatformAlert = alert => {
        if (alertContainer.dataset.popupEnabled !== '1' || !['ltd', 'goal'].includes(alert.alert_type) || receivedAlerts.has(alert.alert_id)) return;
        receivedAlerts.add(alert.alert_id);
        if (receivedAlerts.size > 200) receivedAlerts.delete(receivedAlerts.values().next().value);
        const language = document.documentElement.lang.toLowerCase().split('-')[0];
        const t = alert.templates[language] || alert.templates.en;
        const popup = document.createElement('article');
        popup.className = 'pointer-events-auto translate-x-0 rounded-2xl border border-[var(--border-brand-5)] bg-[rgb(var(--surface))] p-5 text-sm text-[rgb(var(--text-main))] shadow-xl transition-transform duration-300 dark:border-[rgb(var(--border))] dark:bg-[rgb(var(--surface-soft))] dark:text-white';
        popup.setAttribute('role', 'status');
        popup.innerHTML = `<header class="flex items-start justify-between gap-3 border-b border-[var(--border-brand-5)] pb-3"><strong data-title></strong><button type="button" data-close class="text-xl" aria-label="${(globalThis.bfTranslations?.["Close"] ?? "Close")}">×</button></header><p data-live class="mt-3 font-bold text-[var(--text-red-600)]"></p><p data-match class="mt-2 font-bold"></p><p data-league class="mt-1 text-[rgb(var(--text-muted))] dark:text-[rgb(var(--text-soft))]"></p><p data-time class="mt-3"></p><p data-odds class="mt-2 font-bold"></p><p data-strategy class="mt-2 font-semibold"></p><footer class="mt-4 flex flex-wrap gap-3 border-t border-[var(--border-brand-5)] pt-3"><a data-view class="rounded-full bg-[var(--surface-primary)] px-4 py-2 font-bold text-white"></a><button type="button" data-mute class="rounded-full border border-[var(--border-brand-5)] px-4 py-2"></button></footer>`;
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
        const target = new URL(alert.url, window.location.origin);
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
        let remaining = 25000;
        let started = performance.now();
        let dismiss = setTimeout(() => popup.remove(), remaining);
        popup.querySelector('[data-close]').addEventListener('click', () => { clearTimeout(dismiss); popup.remove(); });
        popup.addEventListener('mouseenter', () => { clearTimeout(dismiss); remaining = Math.max(0, remaining - (performance.now() - started)); });
        popup.addEventListener('mouseleave', () => { started = performance.now(); dismiss = setTimeout(() => popup.remove(), remaining); });
        if (alertContainer.children.length >= 3) alertContainer.firstElementChild.remove();
        alertContainer.append(popup);
        popup.animate?.([{ transform: 'translateX(110%)', opacity: 0 }, { transform: 'translateX(0)', opacity: 1 }], { duration: 300 });
    };
    window.Echo.private(`customers.${alertContainer.dataset.customerId}.alerts`)
        .listen('.notifications.changed', state => updateNotificationStatus(state))
        .listen('.notification.tested', state => { if (notificationFeedback) notificationFeedback.textContent = state.message; })
        .listen('.alert.received', showPlatformAlert);

    let popupCursor = 0;
    let pollingPopups = false;
    let popupPollingStopped = false;
    const pollPlatformAlerts = async () => {
        if (pollingPopups || popupPollingStopped || !notificationViewActive || document.hidden) return;
        const popupUrl = alertContainer.dataset.popupsUrl;
        const popupSince = alertContainer.dataset.since;
        if (!popupUrl || !/^\d+$/.test(popupSince ?? '')) return;
        pollingPopups = true;
        try {
            const url = new URL(popupUrl, window.location.origin);
            url.searchParams.set('after', popupCursor);
            url.searchParams.set('since', popupSince);
            const data = await notificationRequest(url, 'GET');
            if (!notificationViewActive) return;
            alertContainer.dataset.popupEnabled = data.popup_enabled ? '1' : '0';
            if (!data.popup_enabled) alertContainer.replaceChildren();
            data.alerts.forEach(showPlatformAlert);
            popupCursor = data.cursor;
        } catch (error) {
            if ([401, 403, 419].includes(error.status)) popupPollingStopped = true;
        } finally {
            pollingPopups = false;
        }
    };
    window.setInterval(pollPlatformAlerts, 5000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) pollPlatformAlerts(); });
    window.addEventListener('pageshow', pollPlatformAlerts);
    pollPlatformAlerts();
}
