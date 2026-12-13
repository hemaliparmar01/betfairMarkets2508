import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

function page(locale, fetch) {
    const source = readFileSync(new URL(`../../resources/views/users/scenarios/${locale}.blade.php`, import.meta.url), 'utf8');
    const start = source.lastIndexOf('<script>') + '<script>'.length;
    const script = source.slice(start, source.indexOf('</script>', start));
    let now = 0, timerId = 0, card = { dataset: { scenarioId: 'final-1' }, badge: { hidden: true } };
    const timers = new Map(), handlers = new Map(), storage = new Map([['bf-markets-theme', 'dark']]);
    const root = { dataset: {} }, theme = { addEventListener(_, fn) { handlers.set('theme', fn); } };
    const cards = { dataset: { url: 'https://example.test/en/market-scenarios' }, value: 'initial',
        querySelectorAll() { return [{ dataset: card.dataset, querySelector: () => card.badge }]; },
        set innerHTML(value) { this.value = value; card = { dataset: { scenarioId: 'final-1' }, badge: { hidden: true } }; },
    };
    const context = { document: { documentElement: root, hidden: false, getElementById: id => id === 'themeToggle' ? theme : cards },
        localStorage: { getItem: key => storage.get(key), setItem: (key, value) => storage.set(key, value) },
        window: { addEventListener: (name, fn) => handlers.set(name, fn), location: { reload() {} } },
        setTimeout(fn, delay) { timers.set(++timerId, { fn, at: now + delay }); return timerId; },
        clearTimeout(id) { timers.delete(id); }, AbortController, Date: class extends Date { static now() { return now; } }, fetch,
    };
    vm.runInNewContext(script, context);
    return { context, cards, root, storage, handlers, get badge() { return card.badge; },
        async advance(ms) {
            const end = now + ms;
            for (;;) {
                const next = [...timers].sort((a, b) => a[1].at - b[1].at)[0];
                if (!next || next[1].at > end) break;
                now = next[1].at; timers.delete(next[0]); next[1].fn();
                await new Promise(resolve => setImmediate(resolve));
            }
            now = end;
        },
    };
}

for (const locale of ['en', 'ka']) {
    test(`${locale}: page uses platform theme and final NEW badge survives polling without replaying forever`, async () => {
        const state = page(locale, async () => ({ ok: true, status: 200, json: async () => ({ html: 'updated' }) }));
        assert.equal(state.root.dataset.theme, 'dark');
        state.handlers.get('theme')();
        assert.equal(state.storage.get('bf-markets-theme'), 'light');
        assert.equal(state.root.dataset.theme, 'light');
        assert.equal(state.badge.hidden, false);
        await state.advance(15000);
        assert.equal(state.cards.value, 'updated');
        assert.equal(state.badge.hidden, false);
        await state.advance(15000);
        assert.equal(state.badge.hidden, true);
    });

    test(`${locale}: network failure retains published cards and hidden pages do not send refresh requests`, async () => {
        let requests = 0;
        const state = page(locale, async () => { requests++; throw new TypeError('Network unavailable'); });
        await state.advance(15000);
        assert.equal(requests, 1);
        assert.equal(state.cards.value, 'initial');
        state.context.document.hidden = true;
        await state.advance(15000);
        assert.equal(requests, 1);
        state.handlers.get('pagehide')();
        state.context.document.hidden = false;
        await state.advance(60000);
        assert.equal(requests, 1);
    });
}

test('system information opens for mouse hover, retains touch-native toggling and closes on Escape', () => {
    const source = readFileSync(new URL('../../resources/views/users/scenarios/system-info.blade.php', import.meta.url), 'utf8');
    const script = source.slice(source.indexOf('<script>') + 8, source.indexOf('</script>'));
    const handlers = new Map();
    let focused = false;
    const info = { open: false, contains: () => false, addEventListener: (name, handler) => handlers.set(name, handler), querySelector: () => ({ focus() { focused = true; } }) };
    vm.runInNewContext(script, { document: { getElementById: () => info, activeElement: null } });
    handlers.get('pointerenter')({ pointerType: 'touch' });
    assert.equal(info.open, false);
    handlers.get('pointerenter')({ pointerType: 'mouse' });
    assert.equal(info.open, true);
    handlers.get('pointerleave')({ pointerType: 'mouse' });
    assert.equal(info.open, false);
    handlers.get('pointerenter')({ pointerType: 'mouse' });
    handlers.get('keydown')({ key: 'Escape' });
    assert.equal(info.open, false);
    assert.equal(focused, true);
});

for (const locale of ['en', 'ka']) {
    test(`${locale}: a newly polled final card moves above preliminary cards and archived cards remain last`, async () => {
        const source = readFileSync(new URL(`../../resources/views/users/scenarios/${locale}.blade.php`, import.meta.url), 'utf8');
        const start = source.lastIndexOf('<script>') + 8;
        const script = source.slice(start, source.indexOf('</script>', start));
        let now = 1000000, timerId = 0, rows;
        const timers = new Map();
        const make = (id, stage, kickoff, archived = '0') => ({ dataset: { scenarioId: id, stage, kickoff: String(kickoff), archived, final: stage === 'final' && archived === '0' ? '1' : '0' },
            badge: { hidden: true, classList: { toggle() {} } }, querySelector() { return this.badge; } });
        rows = [make('late-pre', 'preliminary', 1600000), make('early-pre', 'preliminary', 1400000), make('old', 'final', 900000, '1')];
        const cards = { dataset: { url: '/scenarios' },
            querySelectorAll(selector) { return selector.includes('data-final') ? rows.filter(row => row.dataset.final === '1') : rows.slice(); },
            prepend(row) { rows = [row, ...rows.filter(other => other !== row)]; },
            set innerHTML(_) { rows = [make('late-pre', 'preliminary', 1600000), make('final', 'final', 1300000), make('early-pre', 'preliminary', 1400000), make('old', 'final', 900000, '1')]; },
        };
        const root = { dataset: {} }, toggle = { addEventListener() {} };
        vm.runInNewContext(script, { document: { documentElement: root, hidden: false, getElementById: id => id === 'themeToggle' ? toggle : cards },
            localStorage: { getItem: () => 'light' }, window: { addEventListener() {} }, AbortController,
            setTimeout(fn, delay) { timers.set(++timerId, { fn, at: now + delay }); return timerId; }, clearTimeout(id) { timers.delete(id); },
            Date: class extends Date { static now() { return now; } }, fetch: async () => ({ ok: true, status: 200, json: async () => ({ html: 'final-arrived' }) }) });
        assert.deepEqual(rows.map(row => row.dataset.scenarioId), ['early-pre', 'late-pre', 'old']);
        const end = now + 45000;
        while (true) {
            const next = [...timers].sort((a, b) => a[1].at - b[1].at)[0];
            if (!next || next[1].at > end) break;
            now = next[1].at; timers.delete(next[0]); next[1].fn();
            await new Promise(resolve => setImmediate(resolve));
        }
        assert.deepEqual(rows.map(row => row.dataset.scenarioId), ['final', 'early-pre', 'late-pre', 'old']);
        assert.equal(rows[0].badge.hidden, false);
    });
}
