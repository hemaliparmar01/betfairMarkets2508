import assert from 'node:assert/strict';
import test from 'node:test';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import { marketHasActiveLiquidity } from '../../resources/users/js/marketActivityStream.js';
import { waitingMarketFixtures } from '../../resources/users/js/marketActivityRows.js';

const source = readFileSync(new URL('../../resources/views/users/sports/Football/marketActivity.blade.php', import.meta.url), 'utf8');
const requests = source.slice(source.indexOf('async function reloadMarketActivity('), source.indexOf("document.querySelectorAll('.filter-pill')"));

function page(fetch) {
    let timerId = 0;
    const timers = new Map(), received = [], loaders = [], errors = [];
    const label = { textContent: '' };
    const context = {
        marketLoading: false, marketHasMore: true, marketNextPage: 2, marketLoadedPages: 1,
        marketLoadPending: false, marketManualLoadPending: false, refreshPending: false, resetPending: false, marketEmptyPages: 0, marketAutoLoadPaused: false, marketScanStartedAt: null,
        events: [], serverNow: () => 100, hasActiveLiquidity: event => marketHasActiveLiquidity(event, 100), marketObserver: null, marketSportRevision: 0, marketRowVersions: {}, compactMarketActivity: true, marketRequest: null,
        document: { hidden: false, getElementById: () => null },
        window: { setTimeout(fn) { timers.set(++timerId, fn); return timerId; }, clearTimeout(id) { timers.delete(id); }, innerHeight: 800 },
        marketLazyLoader: { querySelector: () => label, getBoundingClientRect: () => ({ top: 2000, bottom: 2100 }) },
        marketActivityUrl: () => new URL('https://example.test/football/market-activity'),
        AbortController, performance: { now: () => 0 }, fetch,
        receiveMarketRows: (...args) => { received.push(args); return 0; }, applyStartFilter() {},
        updateMarketLoader(hasMore, nextPage, failed = false) { loaders.push({ hasMore, nextPage, failed }); context.marketHasMore = Boolean(hasMore); context.marketNextPage = nextPage; label.textContent = failed ? 'retry' : 'idle'; },
        racingFeedMonitor: { failed() {} }, console: { error: (...args) => errors.push(args) },
    };
    vm.createContext(context);
    vm.runInContext(requests, context);
    return { context, timers, received, loaders, errors, label };
}
const pendingUntilAborted = (_url, { signal }) => new Promise((resolve, reject) => {
    signal.addEventListener('abort', () => reject(new DOMException('Aborted', 'AbortError')), { once: true });
});
const response = payload => ({ ok: true, json: async () => payload });

test('stalled pagination times out, unlocks refresh, and offers retry without changing rows or page', async () => {
    const state = page(pendingUntilAborted);
    const request = state.context.loadMoreMarketActivity();
    assert.equal(state.context.marketLoading, 'append');
    assert.equal(state.timers.size, 1);
    [...state.timers.values()][0]();
    await request;
    assert.equal(state.context.marketLoading, false);
    assert.equal(state.context.marketRequest, null);
    assert.equal(state.context.marketNextPage, 2);
    assert.equal(state.context.marketLoadedPages, 1);
    assert.equal(state.received.length, 0);
    assert.equal(state.loaders.at(-1).failed, true);
    assert.equal(state.timers.size, 0);
    state.context.fetch = async () => response({ has_more: false, next_page: null });
    await state.context.loadMoreMarketActivity(true);
    assert.equal(state.received.length, 1);
});

for (const fail of [async () => ({ ok: false, status: 503 }), async () => { throw new TypeError('Network unavailable'); }, async () => ({ ok: true, json: async () => { throw new SyntaxError('Invalid JSON'); } })]) {
   test('pagination failures retain the existing table and leave a retryable page', async () => {
        const state = page(fail);
        await state.context.loadMoreMarketActivity();
        assert.equal(state.context.marketLoading, false);
        assert.equal(state.received.length, 0);
        assert.equal(state.context.marketLoadedPages, 1);
        assert.equal(state.loaders.at(-1).failed, true);
        assert.equal(state.timers.size, 0);
    });
}

test('cancelled pagination clears Loading matches without reporting a timeout', async () => {
    const state = page(pendingUntilAborted);
    const request = state.context.loadMoreMarketActivity();
    state.context.marketRequest.abort();
    await request;
    assert.equal(state.context.marketLoading, false);
    assert.equal(state.label.textContent, 'idle');
    assert.equal(state.errors.length, 0);
    assert.equal(state.timers.size, 0);
});

test('late pagination results cannot clear a newer sport request or update its loader', async () => {
    let resolve;
    const state = page(() => new Promise(done => { resolve = done; }));
    const request = state.context.loadMoreMarketActivity();
    const newer = new AbortController();
    state.context.marketSportRevision++;
    state.context.marketRequest = newer;
    state.context.marketLoading = 'refresh';
    resolve(response({ has_more: true, next_page: 3 }));
    await request;
    assert.equal(state.context.marketRequest, newer);
    assert.equal(state.context.marketLoading, 'refresh');
    assert.equal(state.received.length, 0);
    assert.equal(state.loaders.length, 0);
    assert.equal(state.timers.size, 0);
});

test('successful empty pages advance the raw cursor and finish the loading state', async () => {
    const state = page(async () => response({ data: [], html: '', has_more: true, next_page: 3 }));
    await state.context.loadMoreMarketActivity();
    assert.equal(state.context.marketLoading, false);
    assert.equal(state.context.marketLoadedPages, 2);
    assert.equal(state.loaders.at(-1).nextPage, 3);
    assert.equal(state.timers.size, 0);
});

test('stalled refresh can recover and does not discard existing rows on failure', async () => {
    const state = page(pendingUntilAborted);
    const request = state.context.reloadMarketActivity();
    [...state.timers.values()][0]();
    await request;
    assert.equal(state.context.marketLoading, false);
    assert.equal(state.received.length, 0);
    assert.equal(state.timers.size, 0);
    state.context.fetch = async () => response({ has_more: false });
    await state.context.reloadMarketActivity();
    assert.equal(state.received.length, 1);
});

test('a queued refresh resumes after pagination times out', async () => {
    let calls = 0;
    const state = page((url, options) => ++calls === 1 ? pendingUntilAborted(url, options) : Promise.resolve(response({ has_more: false })));
    const request = state.context.loadMoreMarketActivity();
    state.context.refreshPending = true;
    [...state.timers.values()][0]();
    await request;
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(calls, 2);
    assert.equal(state.context.marketLoading, false);
    assert.equal(state.received.length, 1);
    assert.equal(state.timers.size, 0);
});

for (const nextPage of [2, 1, null, 'invalid']) {
    test(`a non-advancing cursor (${nextPage}) cannot loop over the same empty page`, async () => {
        const state = page(async () => response({ data: [], html: '', has_more: true, next_page: nextPage }));
        await state.context.loadMoreMarketActivity();
        assert.equal(state.context.marketLoading, false);
        assert.equal(state.context.marketLoadedPages, 1);
        assert.equal(state.received.length, 0);
        assert.equal(state.loaders.at(-1).failed, true);
    });
}

test('late refresh completion cannot clear a newer request', async () => {
    let resolve;
    const state = page(() => new Promise(done => { resolve = done; }));
    const request = state.context.reloadMarketActivity();
    const newer = new AbortController();
    state.context.marketSportRevision++;
    state.context.marketRequest = newer;
    state.context.marketLoading = 'append';
    resolve(response({ has_more: false }));
    await request;
    assert.equal(state.context.marketRequest, newer);
    assert.equal(state.context.marketLoading, 'append');
    assert.equal(state.received.length, 0);
    assert.equal(state.timers.size, 0);
});

test('the empty-state renderer does not show No data available while pagination is loading', () => {
    const empty = { hidden: false };
    const context = {
        events: [], serverNow: () => 1000, selectedMarket: null, marketLoading: 'append', marketPipeline: null,
        waitingFixtures: [], activeStartSeconds: 0, window: { waitingMarketFixtures }, marketLazyLoader: null,
        eventsBody: { querySelectorAll: () => [], querySelector: () => empty },
    };
    const start = source.indexOf('function applyStartFilter()');
    const end = source.indexOf("document.getElementById('timeToStart')", start);
    const renderer = source.slice(start, end).replace(/@json\([^\n]*\)/g, "'<td></td>'");
    vm.createContext(context);
    vm.runInContext(renderer, context);
    context.applyStartFilter();
    assert.equal(empty.hidden, true);
    context.marketLoading = false;
    context.applyStartFilter();
    assert.equal(empty.hidden, false);
});

test('three empty pages pause automatic scanning; refresh cannot restart an endless scan', async () => {
    let calls = 0;
    const state = page(async () => { calls++; return response({ data: [], html: '', has_more: true, next_page: calls + 2 }); });
    for (let i = 0; i < 3; i++) await state.context.loadMoreMarketActivity();
    assert.equal(calls, 3);
    assert.equal(state.context.marketAutoLoadPaused, true);
    assert.equal(state.context.marketLoading, false);
    assert.equal(state.context.marketEmptyPages, 3);
    await state.context.loadMoreMarketActivity();
    assert.equal(calls, 3);
    await state.context.reloadMarketActivity();
    assert.equal(calls, 4);
    await state.context.loadMoreMarketActivity();
    assert.equal(calls, 4);
});

test('manual Check more markets resumes scanning without changing filters or skipping the next page', async () => {
    const state = page(async () => response({ data: [], html: '', has_more: true, next_page: 6 }));
    state.context.marketAutoLoadPaused = true;
    state.context.marketEmptyPages = 3;
    state.context.marketNextPage = 5;
    let requestedPage;
    state.context.marketActivityUrl = page => { requestedPage = page; return new URL('https://example.test/market-activity'); };
    await state.context.loadMoreMarketActivity(true);
    assert.equal(requestedPage, 5);
    assert.equal(state.context.marketAutoLoadPaused, false);
    assert.equal(state.context.marketEmptyPages, 1);
    assert.equal(state.context.marketLoading, false);
});

test('a page with visible markets resets the empty-page budget', async () => {
    const state = page(async () => response({ has_more: true, next_page: 3 }));
    state.context.marketEmptyPages = 2;
    state.context.receiveMarketRows = () => 1;
    await state.context.loadMoreMarketActivity();
    assert.equal(state.context.marketEmptyPages, 0);
    assert.equal(state.context.marketAutoLoadPaused, false);
});

test('changing filters resets a paused scan; periodic refresh does not', async () => {
    const state = page(async () => response({ has_more: false }));
    state.context.marketAutoLoadPaused = true;
    state.context.marketEmptyPages = 3;
    await state.context.reloadMarketActivity(true);
    assert.equal(state.context.marketAutoLoadPaused, false);
    assert.equal(state.context.marketEmptyPages, 0);
});

test('refresh preserves pages beyond the server 100-market cap using bounded batches', async () => {
    const ranges = [];
    const state = page(async url => response({ page: Number(url.searchParams.get('page')), has_more: true }));
    state.context.marketLoadedPages = 7;
    state.context.marketActivityUrl = (page, size) => {
        ranges.push([page, size]);
        return new URL(`https://example.test/market-activity?page=${page}&per_page=${size}`);
    };
    await state.context.reloadMarketActivity();
    assert.deepEqual(ranges, [[1, 100], [6, 20], [7, 20]]);
    assert.deepEqual(state.received.map(args => args[1]), [false, true, true]);
    assert.deepEqual(state.received.map(args => args[3]), [false, false, true]);
    assert.equal(state.loaders.at(-1).nextPage, 8);
    assert.equal(state.context.marketLoadedPages, 7);
    assert.equal(state.timers.size, 0);
});

test('a failed later refresh batch preserves all previously displayed rows', async () => {
    let calls = 0;
    const state = page(async () => ++calls === 1 ? response({ has_more: true }) : { ok: false, status: 503 });
    state.context.marketLoadedPages = 6;
    await state.context.reloadMarketActivity();
    assert.equal(calls, 2);
    assert.equal(state.received.length, 0);
    assert.equal(state.context.marketLoadedPages, 6);
    assert.equal(state.context.marketLoading, false);
    assert.equal(state.timers.size, 0);
});

test('all refresh batches share a single deadline rather than a fresh timeout per page', async () => {
    let calls = 0;
    const state = page((url, options) => ++calls === 1 ? Promise.resolve(response({ has_more: true })) : pendingUntilAborted(url, options));
    state.context.marketLoadedPages = 6;
    const request = state.context.reloadMarketActivity();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(calls, 2);
    assert.equal(state.timers.size, 1);
    [...state.timers.values()][0]();
    await request;
    assert.equal(state.received.length, 0);
    assert.equal(state.context.marketLoading, false);
    assert.equal(state.timers.size, 0);
});

for (const pages of [8, 9, 11, 26]) {
    test(`refresh covers exactly ${pages} previously loaded pages without gaps or oversized requests`, async () => {
        const ranges = [];
        const state = page(async () => response({ has_more: true }));
        state.context.marketLoadedPages = pages;
        state.context.marketActivityUrl = (page, size) => {
            ranges.push([page, size]);
            return new URL('https://example.test/market-activity');
        };
        await state.context.reloadMarketActivity();
        let covered = 0;
        for (const [page, size] of ranges) {
            assert.ok(size > 0 && size <= 100);
            assert.equal((page - 1) * size, covered);
            covered += size;
        }
        assert.equal(covered, pages * 20);
        assert.equal(state.loaders.at(-1).nextPage, pages + 1);
    });
}

test('the actual paused loader stops observing and offers Check more markets instead of Loading matches', () => {
    const state = page(async () => response({ has_more: false }));
    let observed = 0;
    state.context.marketAutoLoadPaused = true;
    state.context.marketLazyLoader.classList = { toggle() {}, remove() {} };
    state.context.marketLazyLoader.dataset = {};
    state.context.marketObserver = { unobserve() {}, observe() { observed++; } };
    const start = source.indexOf('function updateMarketLoader(');
    const end = source.indexOf('let racingFeedMonitor', start);
    vm.runInContext(source.slice(start, end), state.context);
    state.context.updateMarketLoader(true, 3);
    assert.equal(state.label.textContent, 'Check more markets');
    assert.equal(observed, 0);
    state.context.marketAutoLoadPaused = false;
    state.context.updateMarketLoader(true, 4);
    assert.equal(observed, 1);
});

test('automatic empty page scanning shares one ten second deadline', async () => {
    let next = 3;
    const state = page(async () => response({ has_more: true, next_page: next++ }));
    let now = 100;
    state.context.performance.now = () => now;
    await state.context.loadMoreMarketActivity();
    now += 10001;
    await state.context.loadMoreMarketActivity();
    assert.equal(state.received.length, 1);
    assert.equal(state.context.marketAutoLoadPaused, true);
    await state.context.loadMoreMarketActivity(true);
    assert.equal(state.received.length, 2);
});

test('a manual check clicked during refresh is retained and bypasses the paused auto scan', async () => {
    let finish;
    let calls = 0;
    const state = page(() => {
        calls++;
        return calls === 1 ? new Promise(resolve => { finish = resolve; }) : Promise.resolve(response({ has_more: false }));
    });
    state.context.marketLazyLoader.classList = { remove() {} };
    state.context.marketLazyLoader.dataset = {};
    vm.runInContext(source.slice(source.indexOf('function updateMarketLoader('), source.indexOf('let racingFeedMonitor')), state.context);
    state.context.marketAutoLoadPaused = true;
    const refreshing = state.context.reloadMarketActivity();
    await state.context.loadMoreMarketActivity(true);
    assert.equal(state.context.marketManualLoadPending, true);
    finish(response({ has_more: true, next_page: 2 }));
    await refreshing;
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(calls, 2);
    assert.equal(state.context.marketLoading, false);
    assert.equal(state.label.disabled, true);
    assert.equal(state.label.textContent, 'No more matches');
    await state.context.loadMoreMarketActivity(true);
    assert.equal(calls, 2);
});

test('an exhausted real loader shows No more matches and cannot be clicked again', () => {
    const state = page(async () => response({ has_more: false }));
    state.context.marketLazyLoader.classList = { remove() {} };
    state.context.marketLazyLoader.dataset = {};
    vm.runInContext(source.slice(source.indexOf('function updateMarketLoader('), source.indexOf('let racingFeedMonitor')), state.context);
    state.context.updateMarketLoader(false, null);
    assert.equal(state.label.textContent, 'No more matches');
    assert.equal(state.label.disabled, true);
    assert.equal(state.context.marketLazyLoader.hidden, false);
    state.context.updateMarketLoader(true, 2);
    assert.equal(state.label.disabled, false);
});

test('successful loading with more pages re-enables the button and clears Loading matches', async () => {
    const state = page(async () => response({ has_more: true, next_page: 3 }));
    state.context.marketLazyLoader.classList = { remove() {} };
    state.context.marketLazyLoader.dataset = {};
    vm.runInContext(source.slice(source.indexOf('function updateMarketLoader('), source.indexOf('let racingFeedMonitor')), state.context);
    await state.context.loadMoreMarketActivity(true);
    assert.equal(state.label.disabled, false);
    assert.equal(state.label.textContent, '↓ Scroll for more matches ↓');
    assert.equal(state.context.marketLoading, false);
});

test('refresh stops requesting later loaded pages when the server reports the end of the results', async () => {
    let calls = 0;
    const state = page(async () => { calls++; return response({ data: [], order: [], has_more: false, next_page: null }); });
    state.context.marketLoadedPages = 13;
    await state.context.reloadMarketActivity();
    assert.equal(calls, 1);
    assert.equal(state.context.marketLoadedPages, 1);
    assert.equal(state.context.marketHasMore, false);
    await state.context.reloadMarketActivity();
    assert.equal(calls, 2);
});

test('expired local rows cannot ask the server to omit their recovery payload as unchanged', async () => {
    let sentVersions;
    const state = page(async url => {
        sentVersions = url.searchParams.get('_market_versions');
        return response({ data: [], has_more: false });
    });
    state.context.events = [{ id: 'expired', stale: true, freshUntil: 90 }, { id: 'healthy', stale: false, freshUntil: 200, runners: [{ back: 2, lay: 2.02, backSize: 25, laySize: 150 }] }];
    state.context.serverNow = () => 100;
    state.context.eventsBody = { querySelectorAll: () => [{ dataset: { id: "healthy" } }] };
    const healthy = state.context.events[1];
    for (const [id, flags] of Object.entries({ removed: { removed: true }, unavailable: { active: false }, invalid: { liquidityValid: false } })) {
        state.context.events.push({ ...healthy, ...flags, id });
    }
    state.context.marketRowVersions = { expired: 'version-1', healthy: 'version-2', missing: 'version-3', removed: 'v4', unavailable: 'v5', invalid: 'v6' };
    await state.context.reloadMarketActivity();
    assert.deepEqual(JSON.parse(sentVersions), { healthy: 'version-2' });
});

test('quote expiry requests fresh rows without waiting for a manual page reload', () => {
    let now = 100, reloads = 0, callback;
    const versions = { row: 'known-version' };
    const event = { id: 'row', stale: false, lastMarketUpdate: 90, freshUntil: 175 };
    const context = {
        events: [event], marketRowVersions: versions, activeStartSeconds: 0,
        serverNow: () => now, currentEventId: null,
        window: { clearTimeout() {}, setTimeout(fn) { callback = fn; return 1; } },
        applyStartFilter() {}, eventsBody: { querySelectorAll: () => [] },
        reloadMarketActivity() { reloads++; },
    };
    vm.createContext(context);
    const start = source.indexOf('let availabilityTimer = null;');
    const end = source.indexOf("document.addEventListener('visibilitychange'", start);
    vm.runInContext(source.slice(start, end), context);
    now = 175.1;
    callback();
    assert.equal(event.stale, true);
    assert.equal(versions.row, undefined);
    assert.equal(reloads, 1);
    callback();
    assert.equal(reloads, 1);
});

test('an open page recovers expired rows repeatedly for more than five minutes without navigation', async () => {
    let now = 100, fetches = 0;
    const state = page(async url => {
        fetches++;
        assert.deepEqual(JSON.parse(url.searchParams.get('_market_versions')), {});
        return response({ data: [{ id: 'row', stale: false, lastMarketUpdate: now, freshUntil: now + 75 }], order: ['row'], has_more: false });
    });
    Object.assign(state.context, {
        events: [{ id: 'row', stale: false, lastMarketUpdate: 90, freshUntil: 175 }],
        marketRowVersions: { row: 'initial' }, serverNow: () => now,
        activeStartSeconds: 0, currentEventId: null, eventsBody: { querySelectorAll: () => [] },
        receiveMarketRows(payload) {
            state.context.events = payload.data;
            state.context.marketRowVersions = { row: `version-${fetches}` };
            state.context.scheduleAvailability();
            return payload.data.length;
        },
    });
    const start = source.indexOf('let availabilityTimer = null;');
    const end = source.indexOf("document.addEventListener('visibilitychange'", start);
    vm.runInContext(source.slice(start, end), state.context);
    for (let cycle = 0; cycle < 6; cycle++) {
        now += 75.1;
        const timer = vm.runInContext('availabilityTimer', state.context);
        const callback = state.timers.get(timer);
        assert.equal(typeof callback, 'function');
        state.timers.delete(timer);
        callback();
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(state.context.events.length, 1);
        assert.equal(state.context.events[0].stale, false);
        assert.ok(state.context.events[0].freshUntil > now);
        assert.equal(state.context.marketLoading, false);
    }
    assert.equal(fetches, 6);
    assert.ok(now - 100 > 300);
});

test('a cached healthy event whose DOM row is missing requests its full recovery payload', async () => {
    let known;
    const state = page(async url => { known = JSON.parse(url.searchParams.get('_market_versions')); return response({ data: [], order: [], has_more: false }); });
    state.context.events = [{ id: 'missing-row', stale: false, freshUntil: 200, runners: [{ back: 2, lay: 2.02, backSize: 25, laySize: 150 }] }];
    state.context.eventsBody = { querySelectorAll: () => [] };
    state.context.marketRowVersions = { 'missing-row': 'known' };
    await state.context.reloadMarketActivity();
    assert.deepEqual(known, {});
});
