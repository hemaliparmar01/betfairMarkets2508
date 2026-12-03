import test from 'node:test';
import assert from 'node:assert/strict';
import { renderOddsHistory, captureOddsHistoryScroll, restoreOddsHistoryScroll } from '../../resources/users/js/oddsHistory.js';

const box = (key, top = 0, height = 500) => ({ dataset: { oddsHistoryScroll: key }, scrollTop: top, scrollHeight: height, clientHeight: 100 });
const root = elements => ({ querySelectorAll: () => elements });

test('new histories open at the latest price and have stable identities across updates', () => {
    const runner = { marketId: '1.123', runnerId: 1, handicap: 0, backOddsHistory: [{ odds: 2 }, { odds: 1.99 }] };
    const first = renderOddsHistory(runner).match(/data-odds-history-scroll="([^"]+)"/)[1];
    const next = renderOddsHistory({ ...runner, backOddsHistory: [...runner.backOddsHistory, { odds: 1.98 }] });
    assert.ok(next.includes(`data-odds-history-scroll="${first}"`));
    assert.ok(!renderOddsHistory({ ...runner, marketId: '1.456' }).includes(`data-odds-history-scroll="${first}"`));
    const element = box(first);
    restoreOddsHistoryScroll(root([element]));
    assert.equal(element.scrollTop, 500);
});

test('live updates follow the bottom while manual reading positions survive row reordering', () => {
    const positions = captureOddsHistoryScroll(root([box('favourite', 400), box('reading', 80)]));
    const reading = box('reading', 0, 600);
    const following = box('favourite', 0, 700);
    const newMarket = box('new-market', 0, 800);
    restoreOddsHistoryScroll(root([reading, following, newMarket]), positions);
    assert.equal(reading.scrollTop, 80);
    assert.equal(following.scrollTop, 700);
    assert.equal(newMarket.scrollTop, 800);
});

test('returning manually to the bottom resumes following new odds', () => {
    const positions = captureOddsHistoryScroll(root([box('runner', 398)]));
    const updated = box('runner', 0, 650);
    restoreOddsHistoryScroll(root([updated]), positions);
    assert.equal(updated.scrollTop, 650);
});
