import test from 'node:test';
import assert from 'node:assert/strict';
import { mergeMarketPage, marketPipelineState, waitingMarketFixtures } from '../../resources/users/js/marketActivityRows.js';
test('overlapping live pagination updates existing markets once and appends unseen markets', () => {
    const before = [{id:1,price:2},{id:2,price:3}];
    const merged = mergeMarketPage(before,[{id:'2',price:3.2},{id:3,price:4},{id:3,price:4.2}]);
    assert.deepEqual(merged,[{id:1,price:2},{id:'2',price:3.2},{id:3,price:4.2}]);
    assert.equal(before[1].price,3);
});
test('transport is not reported synchronized while cached processing belongs to an old session', () => {
    assert.equal(marketPipelineState({state:'live',session:200},{received_at:100,completed_at:250,queue_delay_ms:300000},260),'synchronizing');
    assert.equal(marketPipelineState({state:'live',session:200},{},260),'synchronizing');
    assert.equal(marketPipelineState({state:'live',session:200},{received_at:210,completed_at:250,queue_delay_ms:100000},260),'delayed');
    assert.equal(marketPipelineState({state:'live',session:200},{received_at:240,completed_at:250,queue_delay_ms:1000},260),'live');
    assert.equal(marketPipelineState({state:'disconnected',session:200},{received_at:240,completed_at:250},260),'disconnected');
});

test('recovery placeholders show fixture identities only during a real outage and disappear as soon as active quotes recover', () => {
    const fixtures = [
        { id: 'started', timestamp: 1000 }, { id: 'soon', timestamp: 1100 },
        { id: 'later', timestamp: 1800 }, { id: 'tomorrow', timestamp: 90000 }, { id: 'far', timestamp: 200000 },
    ];
    for (const state of ['disconnected', 'synchronizing', 'delayed']) {
        assert.deepEqual(waitingMarketFixtures(fixtures, state, 0, 1000).map(row => row.id), ['soon', 'later', 'tomorrow']);
        assert.deepEqual(waitingMarketFixtures(fixtures, state, 0, 1000, 1200).map(row => row.id), ['later']);
        assert.deepEqual(waitingMarketFixtures(fixtures, state, 1, 1000), []);
    }
    assert.deepEqual(waitingMarketFixtures(fixtures, 'live', 0, 1000), []);
    assert.deepEqual(waitingMarketFixtures(fixtures, null, 0, 1000), []);
    assert.deepEqual(waitingMarketFixtures(fixtures, 'disconnected', 0, 1800, 1200), []);
});

test('the actual recovery table shows safe non-interactive match names, hides the exhausted loader, and removes placeholders after recovery', async () => {
    const { readFileSync } = await import('node:fs');
    const vm = await import('node:vm');
    const source = readFileSync(new URL('../../resources/views/users/sports/Football/marketActivity.blade.php', import.meta.url), 'utf8');
    const rows = [];
    const empty = { hidden: false, firstElementChild: { textContent: '' } };
    const makeNode = () => ({ dataset: {}, children: [], attributes: {}, style: {},
        append(...children) { this.children.push(...children); },
        setAttribute(name, value) { this.attributes[name] = value; },
        remove() { const index = rows.indexOf(this); if (index >= 0) rows.splice(index, 1); },
    });
    const context = {
        events: [], serverNow: () => 1000, selectedMarket: null, marketLoading: false, marketPipeline: 'disconnected',
        waitingFixtures: [{id:'one',name:'<img src=x onerror=alert(1)> — Away',competition:'Cup',timestamp:1100}],
        activeStartSeconds: 0, marketLazyLoader: { hidden: false }, marketHasMore: false,
        window: { waitingMarketFixtures }, matchesStartWindow: () => true,
        document: { documentElement: { lang: 'en' }, createElement: makeNode },
        eventsBody: { querySelectorAll: selector => selector === '[data-market-waiting-row]' ? [...rows] : [], querySelector: () => empty, append: row => rows.push(row) },
    };
    const start = source.indexOf('function applyStartFilter()');
    const end = source.indexOf("document.getElementById('timeToStart')", start);
    vm.createContext(context);
    vm.runInContext(source.slice(start, end).replace('@json(getCurrentUserTimezone())', "'Asia/Tbilisi'").replace(/@json\([^\n]*\)/g, "'translated text'"), context);
    context.applyStartFilter();
    assert.equal(rows.length, 2);
    assert.equal(rows[0].children[0].colSpan, 14);
    const fixtureRow = rows[1];
    assert.equal(fixtureRow.children.length, 1);
    assert.equal(fixtureRow.children[0].colSpan, 14);
    assert.match(fixtureRow.children[0].style.cssText, /white-space:normal/);
    assert.match(fixtureRow.children[0].style.cssText, /overflow-wrap:anywhere/);
    assert.equal(fixtureRow.children[0].children[0].textContent, '<img src=x onerror=alert(1)> — Away');
    assert.match(fixtureRow.children[0].children[1].textContent, /Cup/);
    assert.equal(fixtureRow.attributes['aria-disabled'], 'true');
    assert.equal(fixtureRow.dataset.id, undefined);
    assert.equal(empty.hidden, true);
    assert.equal(context.marketLazyLoader.hidden, true);
    context.marketPipeline = 'live';
    context.events.push({id:1});
    context.applyStartFilter();
    assert.equal(rows.length, 0);
    assert.equal(empty.hidden, true);
    assert.equal(context.marketLazyLoader.hidden, false);
});

test('the actual page append path replaces overlapping DOM rows without duplicate events', async () => {
    const { readFileSync } = await import('node:fs');
    const vm = await import('node:vm');
    const source = readFileSync(new URL('../../resources/views/users/sports/football/marketActivity.blade.php',import.meta.url),'utf8');
    const start = source.indexOf("                        const existingRows = new Map", source.indexOf('function applyMarketRows('));
    const end = source.indexOf('\n                    } else {',start);
    const original = {dataset:{id:'1'}}, oldOverlap = {dataset:{id:'2'},replaceWith(incoming){visible[1]=incoming;incoming.moved=true;}};
    const overlap = {dataset:{id:'2'}}, added = {dataset:{id:'3'}};
    const visible = [original,oldOverlap];
    const incoming = [overlap,added];
    const events = [{id:'1',price:1},{id:'2',price:2}];
    const context = {events,data:[{id:'2',price:2.5},{id:'3',price:3}],window:{mergeMarketPage},
        eventsBody:{querySelectorAll:()=>visible,append(...nodes){visible.push(...nodes);}},
        body:{querySelectorAll:()=>incoming,get children(){return incoming.filter(node=>!node.moved);}}};
    vm.runInNewContext(source.slice(start,end),context);
    assert.deepEqual(visible.map(row=>row.dataset.id),['1','2','3']);
    assert.deepEqual(events,[{id:'1',price:1},{id:'2',price:2.5},{id:'3',price:3}]);
});
