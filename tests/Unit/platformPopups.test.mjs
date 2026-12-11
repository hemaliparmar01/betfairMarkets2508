import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../resources/users/js/app.js', import.meta.url), 'utf8');
const popupSource = readFileSync(new URL('../../resources/users/js/platformAlerts.js', import.meta.url), 'utf8')
    .replace(/^import .*;\n/gm, '').replace('export function startPlatformAlerts', 'function startPlatformAlerts')
    .replace('startPlatformAlerts();', 'globalThis.runtime = startPlatformAlerts(alertContainer); globalThis.initialPoll = runtime?.initialPoll;');
const templates = {
    en: { title: 'LTD ALERT', score_label: 'Score', minute_label: 'min', odds_label: 'Draw Odds', view_btn: 'View', mute_btn: 'Mute', status_label: 'LIVE', strategy_label: '1st Half LTD' },
    ka: { title: 'LTD შეტყობინება', score_label: 'ანგარიში', minute_label: 'წთ', odds_label: 'ფრის კოეფიციენტი', view_btn: 'ნახვა', mute_btn: 'გამორთვა', status_label: 'LIVE', strategy_label: 'პირველი ტაიმი LTD' },
};
const alert = { alert_id: '1', alert_type: 'ltd', match: 'Home v Away', league: 'League', score: '0-0', minute: 10, draw_lay: 2.1, url: '/football/market-activity?match=1', templates };
function harness(locale = 'en', response = { alerts: [alert], cursor: 1, popup_enabled: true }, dataset = {}, storage = new Map()) {
    const events = {};
    const children = [];
    const container = { dataset: { customerId: '5', popupEnabled: '1', popupsUrl: '/notifications/popups', since: '1000', ...dataset }, children,
        append(node) { children.push(node); }, replaceChildren() { children.splice(0); } };
    const requests = [];
    const windowEvents = {};
    const context = vm.createContext({ URL, Set, Date, Number, JSON, AbortController, console,
        sessionStorage: { getItem: key => storage.get(key) ?? null, setItem: (key, value) => storage.set(key, value) },
        CustomEvent: class { constructor(type, options) { this.type = type; this.detail = options.detail; } },
        getRealtime: () => context.window.Echo,
        fetch: async (url, options) => ({ok:true, json:async()=>context.notificationRequest(url, options)}), performance: { now: () => 0 }, setTimeout() {}, clearTimeout() {},
        alertContainer: container, notificationViewActive: true, notificationFeedback: null,
        document: { documentElement: { lang: locale }, hidden: false, addEventListener(name, fn) { events[name] = fn; },
            querySelector() { return {content:'csrf'}; }, dispatchEvent() {},
            createElement() { const nodes = {}; return { setAttribute() {}, querySelector(selector) { return nodes[selector] ??= { textContent: '', addEventListener() {} }; }, addEventListener() {}, remove() {} }; } },
        window: { location: { origin: 'https://example.test' }, addEventListener(name, fn) { (windowEvents[name] ??= []).push(fn); }, clearInterval() {}, setInterval(fn) { events.poll = fn; },
            Echo: { private() { const channel = { listen(name, fn) { events[name] = fn; return channel; } }; return channel; } } },
        updateNotificationStatus() {},
        async notificationRequest(url) { requests.push(String(url)); return context.response; }, response,
    });
    vm.runInContext(popupSource, context);
    return { context, events, children, requests, container, storage, windowEvents };
}

for (const locale of ['en', 'ka']) {
    test(`polling renders ${locale} popups and deduplicates WebSocket delivery`, async () => {
        const app = harness(locale);
        await app.context.initialPoll;
        assert.equal(app.children.length, 1);
        assert.equal(app.children[0].querySelector('[data-title]').textContent, `🔔 ${templates[locale].title}`);
        assert.match(app.children[0].querySelector('[data-odds]').textContent, /2.10/);
        app.events['.alert.received'](alert);
        assert.equal(app.children.length, 1);
        app.context.response = { alerts: [{ ...alert, alert_id: '2', alert_type: 'goal' }], cursor: 2, popup_enabled: true };
        await app.events.poll();
        assert.equal(app.children.length, 2);
        assert.match(app.children[1].querySelector('[data-title]').textContent, /⚽/);
        assert.match(app.requests[1], /after=1/);
        app.context.response = { alerts: [], cursor: 2, popup_enabled: false };
        await app.events.poll();
        assert.equal(app.children.length, 0);
        app.events['.alert.received']({ ...alert, alert_id: '3' });
        assert.equal(app.children.length, 0);
    });
}

test('failed popup polls retain the cursor and retry; hidden pages do not fetch', async () => {
    const app = harness();
    await app.context.initialPoll;
    app.context.notificationRequest = async () => { throw new Error('network unavailable'); };
    await app.events.poll();
    app.context.notificationRequest = async url => { app.requests.push(String(url)); return { alerts: [], cursor: 1, popup_enabled: true }; };
    await app.events.poll();
    assert.match(app.requests.at(-1), /after=1/);
    const count = app.requests.length;
    app.context.document.hidden = true;
    await app.events.poll();
    assert.equal(app.requests.length, count);
});

for (const locale of ['en', 'ka']) {
    test(`prematch source popups show status and Betfair Back odds without a null minute (${locale})`, async () => {
        const localTemplates = Object.fromEntries(Object.entries(templates).map(([language, values]) => [language,
            { ...values, status_label: language === 'ka' ? 'მატჩამდე' : 'PREMATCH', odds_label: 'Betfair Back Odds' }]));
        const prematch = { ...alert, minute: null, match_status: 'Prematch', betfair_back: 1.49, templates: localTemplates };
        const app = harness(locale, { alerts: [prematch], cursor: 1, popup_enabled: true });
        await app.context.initialPoll;
        const popup = app.children[0];
        assert.equal(popup.querySelector('[data-time]').textContent, localTemplates[locale].status_label);
        assert.match(popup.querySelector('[data-odds]').textContent, /1\.49/);
        assert.doesNotMatch(popup.querySelector('[data-time]').textContent, /null/);
        assert.doesNotMatch(popup.querySelector('[data-odds]').textContent, /2\.10/);
    });
}

test('different source markets on the same match display separately and a lost result is not marked won', async () => {
    const first = { ...alert, match_id: 'same-match' };
    const second = { ...alert, alert_id: '2', match_id: 'same-match' };
    const app = harness('en', { alerts: [first, second], cursor: 2, popup_enabled: true });
    await app.context.initialPoll;
    assert.equal(app.children.length, 2);
    app.events['.alert.received'](second);
    assert.equal(app.children.length, 2);
    app.events['.alert.received']({ ...alert, alert_id: '3', alert_type: 'goal', result_status: 'lost',
        templates: { ...templates, en: { ...templates.en, status_label: 'Lost' } } });
    assert.match(app.children[2].querySelector('[data-strategy]').textContent, /Lost/);
    assert.doesNotMatch(app.children[2].querySelector('[data-strategy]').textContent, /✅/);
});


for (const dataset of [{popupsUrl: undefined}, {since: undefined}, {since: 'undefined'}]) {
    test(`old or invalid popup markup never sends an undefined request (${JSON.stringify(dataset)})`, async () => {
        const app = harness('en', {alerts: [], cursor: 0, popup_enabled: true}, dataset);
        await app.context.initialPoll;
        await app.events.poll();
        assert.equal(app.requests.length, 0);
        app.events['.alert.received'](alert);
        assert.equal(app.children.length, 1);
        app.container.dataset.popupsUrl = '/notifications/popups';
        app.container.dataset.since = '1000';
        await app.events.poll();
        assert.equal(app.requests.length, 1);
        assert.match(app.requests[0], /notifications\/popups\?after=0&since=1000/);
    });
}

for (const popupAllowed of [true, false]) {
    test(`Telegram connect prefers the tokenized app link and offers explicit web fallback (popup ${popupAllowed})`, async () => {
        const start = source.indexOf("if (button.id === 'btnConnectTelegram' && !latestNotificationState.connected) {");
        const end = source.indexOf("} else if (button.id === 'btnConnectTelegram')", start);
        const body = source.slice(source.indexOf('{', start) + 1, end);
        const data = { url: 'https://t.me/BFMarketsAlertsBot?start=fresh-token',
            web_url: 'https://web.telegram.org/k/#?tgaddr=tokenized-web-link', expires_in: 300 };
        const opened = [], requests = [], links = [];
        const telegramWindow = { opener: {}, location: { replace(url) { opened.push(url); } } };
        const context = vm.createContext({
            Date: { now: () => 1000 }, telegramAction: null, connectionExpiresAt: null, telegramWindow: null,
            latestNotificationState: { connected: false }, updateNotificationStatus() {},
            notificationPage: { dataset: { connectUrl: '/notifications/telegram/connect' } },
            notificationFeedback: { textContent: '', append(space, link) { links.push(link); } },
            document: { createElement(name) { assert.equal(name, 'a'); return {}; } },
            window: { open() { return popupAllowed ? telegramWindow : null; }, location: { assign(url) { opened.push(url); } } },
            async notificationRequest(url, method) { requests.push([url, method]); return data; },
        });

        await vm.runInContext(`(async () => { ${body} })()`, context);

        assert.deepEqual(opened, [data.url]);
        assert.deepEqual(requests, [['/notifications/telegram/connect', 'POST']]);
        assert.equal(links[0].href, data.web_url);
        assert.equal(links[0].rel, 'noopener noreferrer');
        assert.equal(links[0].textContent, 'Use Telegram Web');
        assert.equal(context.connectionExpiresAt, 301000);
        if (popupAllowed) assert.equal(telegramWindow.opener, null);
    });
}

test('page navigation keeps the delivered cursor and prevents the same alerts replaying on Fixtures, Market Activity, Pinnacle and Betfair Odds', async () => {
    const storage = new Map();
    let app = harness('en', {alerts:[alert],cursor:1,popup_enabled:true}, {}, storage);
    await app.context.initialPoll;
    assert.equal(app.children.length,1);
    for (const page of ['Fixtures', 'Market Activity', 'Pinnacle Drops', 'Betfair Odds']) {
        app.windowEvents.pagehide.forEach(fn => fn({persisted:false}));
        app = harness('en', {alerts:[alert],cursor:1,popup_enabled:true}, {since:'1010'}, storage);
        await app.context.initialPoll;
        assert.equal(app.children.length,0,`${page} must not replay a displayed alert`);
        assert.match(app.requests[0],/after=1&since=1000/);
        app.events['.alert.received']({...alert,alert_id:String(10 + storage.size + page.length)});
        assert.equal(app.children.length,1,`${page} renders push notifications immediately`);
    }
});

test('cached-page restore resumes polling, rejects late responses after leaving, and respects the age limit', async () => {
    const app = harness('en', {alerts:[],cursor:0,popup_enabled:true});
    await app.context.initialPoll;
    let resolve;
    app.context.notificationRequest = () => new Promise(done=>{resolve=done;});
    const pending=app.events.poll();
    await new Promise(resolve=>setImmediate(resolve));
    app.windowEvents.pagehide.forEach(fn=>fn({persisted:true}));
    resolve({alerts:[alert],cursor:1,popup_enabled:true});
    await pending;
    assert.equal(app.children.length,0);
    app.context.notificationRequest = async()=>({alerts:[{...alert,created_at:Math.floor(Date.now()/1000)-100}],cursor:1,popup_enabled:true});
    app.windowEvents.pageshow.forEach(fn=>fn({persisted:true}));
    await new Promise(resolve=>setImmediate(resolve));
    assert.equal(app.children.length,0,'Expired alerts must not dump after browser Back');
    app.events['.alert.received']({...alert,alert_id:'2',created_at:Math.floor(Date.now()/1000)});
    assert.equal(app.children.length,1);
});

test('WebSocket arrival does not advance the HTTP cursor past other pending alerts', async () => {
    const app = harness('en', {alerts:[],cursor:0,popup_enabled:true});
    await app.context.initialPoll;
    app.events['.alert.received']({...alert,alert_id:'3'});
    app.context.response={alerts:[{...alert,alert_id:'2'},{...alert,alert_id:'3'}],cursor:3,popup_enabled:true};
    await app.events.poll();
    assert.equal(app.children.length,2);
    assert.match(app.requests.at(-1),/after=0/);
});

test('blocked session storage does not stop live notifications or fallback polling', async () => {
    const app=harness('en',{alerts:[alert],cursor:1,popup_enabled:true},{},{get(){throw new Error('disabled');},set(){throw new Error('disabled');}});
    await app.context.initialPoll;
    assert.equal(app.children.length,1);
    app.events['.alert.received']({...alert,alert_id:'2'});
    assert.equal(app.children.length,2);
});
