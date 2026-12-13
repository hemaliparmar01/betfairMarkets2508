import { mergeMarketPage, marketPipelineState, waitingMarketFixtures } from './marketActivityRows.js';
window.mergeMarketPage = mergeMarketPage;
window.marketPipelineState = marketPipelineState;
window.waitingMarketFixtures = waitingMarketFixtures;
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
import { getRealtime } from './realtime.js';
window.watchRacingFeed = watchRacingFeed;
getRealtime();

window.addEventListener('pagehide', () => {
    notificationViewActive = false;
    clearTimeout(connectionExpiry);
    clearInterval(connectionPolling);
    connectionPolling = null;
    connectionStatusRequest?.abort();
    connectionStatusRequest = null;
});

window.addEventListener('pageshow', (event) => {
    if (event.persisted) {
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

document.addEventListener('bf:notifications-changed', event => updateNotificationStatus(event.detail));
document.addEventListener('bf:notification-tested', event => { if (notificationFeedback) notificationFeedback.textContent = event.detail.message; });
