import test from 'node:test';
import assert from 'node:assert/strict';
import { horsePressureStatus, renderHorseMarketPressure } from '../../resources/users/js/horseMarketPressure.js';
const start = '2033-05-18T03:33:20Z';
const end = Date.parse(start);
const summary = {
    status: 'monitoring', observed_at: (end - 100000) / 1000,
    total: { available: true, back_activity: 8000, lay_activity: 3000, back_added: 500, lay_added: 100,
        back_percent: 8000 / 110, lay_percent: 3000 / 110, net: 5000 / 110, direction: 'BACK', mixed: false },
    last_five: { available: true, back_activity: 500, lay_activity: 100, back_percent: 500 / 6, lay_percent: 100 / 6, net: 400 / 6, direction: 'BACK', mixed: false },
};
test('scheduled boundaries activate only within ten minutes and stop exactly at start without an IN_PLAY flag', () => {
    assert.equal(horsePressureStatus(summary, start, end - 600001), 'waiting');
    assert.equal(horsePressureStatus(null, start, end - 600000), 'collecting');
    assert.equal(horsePressureStatus({ ...summary, observed_at: (end - 301000) / 1000 }, start, end - 301000), 'monitoring');
    assert.equal(horsePressureStatus(summary, start, end - 100000), 'final-five');
    assert.equal(horsePressureStatus(summary, start, end), 'stopped');
    assert.equal(horsePressureStatus({ ...summary, status: 'stopped' }, start, end - 10000), 'stopped');
    assert.equal(horsePressureStatus({ ...summary, stops_at: (end - 20000) / 1000 }, start, end - 10000), 'stopped');
});
test('the final-five badge keeps the complete ten-minute accumulation with a short unit tag', () => {
    const html = renderHorseMarketPressure(summary, start, end - 100000);
    for (const text of ['Estimated Market Pressure', 'System unit', 'BACK', 'LAY', '+45.45%', '72.7%', '27.3%', 'Final 5 minutes']) assert.ok(html.includes(text), text);
    assert.equal(html.match(/Final 5 minutes/g).length, 1);
    for (const removed of ['Liquidity added', 'Measured in system', 'not confirmed matched volume', 'BACK Percentage', 'Mixed signal:', '+66.67%']) assert.ok(!html.includes(removed), removed);
});
test('before the final five minutes the same card shows the ten-minute totals', () => {
    const early = { ...summary, observed_at: (end - 400000) / 1000 };
    const html = renderHorseMarketPressure(early, start, end - 400000);
    assert.ok(html.includes('+45.45%'));
    assert.ok(html.includes('72.7%'));
    assert.ok(!html.includes('Since monitoring began'));
    assert.ok(!html.includes('Final 5 minutes'));
});
test('mixed signals retain a colored activity split while the direction remains neutral', () => {
    const mixed = { ...summary, total: { ...summary.total, direction: 'NEUTRAL', mixed: true } };
    const html = renderHorseMarketPressure(mixed, start, end - 100000);
    assert.ok(html.includes('NEUTRAL'));
    assert.ok(html.includes('Mixed'));
    assert.ok(html.includes(Number(8000).toLocaleString()));
    assert.ok(html.includes('72.7%'));
    assert.ok(html.includes('27.3%'));
    assert.ok(!html.includes('+45.45%'));
    assert.ok(html.includes('background:var(--text-success)'));
    assert.ok(html.includes('background:var(--text-danger)'));
});
test('a shorter sub-window does not override the direction of the accumulated ten-minute activity', () => {
    const value = { ...summary, total: { ...summary.total, mixed: true, direction: 'NEUTRAL' } };
    const html = renderHorseMarketPressure(value, start, end - 100000);
    assert.ok(html.includes('NEUTRAL'));
    assert.ok(!html.includes('BACK TREND'));
    assert.ok(!html.includes('+45.45%'));
});
test('the five-minute boundary retains known activity with an honest window label until a new update arrives', () => {
    const value = { ...summary, last_five: { available: false } };
    const html = renderHorseMarketPressure(value, start, end - 33000);
    assert.ok(!html.includes('Since monitoring began'));
    assert.ok(html.includes('+45.45%'));
    assert.ok(html.includes('Final 5 minutes'));
    const fresh = renderHorseMarketPressure(summary, start, end - 33000);
    assert.ok(fresh.includes('Final 5 minutes'));
});
test('stale or missing observations never display old estimates as live', () => {
    for (const value of [null, { ...summary, status: 'stale' }, { ...summary, observed_at: null }]) {
        const html = renderHorseMarketPressure(value, start, end - 100000);
        assert.ok(!html.includes('+45.45%'));
        assert.ok(!html.includes('0.00%'));
        assert.ok(html.includes('NO DATA'));
        assert.ok(html.includes('data-pressure-mode="unavailable"'));
    }
});
test('quiet delta runners retain validated estimates and browser validation still expires', () => {
    const quiet = { ...summary, observed_at: (end - 291000) / 1000, validated_at: (end - 100000) / 1000 };
    assert.equal(horsePressureStatus(quiet, start, end - 100000), 'final-five');
    assert.ok(renderHorseMarketPressure(quiet, start, end - 100000).includes('+45.45%'));
    const stale = renderHorseMarketPressure(quiet, start, end - 24000);
    assert.ok(stale.includes('Updates delayed'));
    assert.ok(stale.includes('NO DATA'));
    assert.ok(!stale.includes('+45.45%'));
});
test('zero activity remains neutral without a fabricated zero-percent ratio', () => {
    const quiet = { ...summary, total: { available: true, back_activity: 0, lay_activity: 0, net: null, back_percent: null, lay_percent: null, direction: 'NEUTRAL' } };
    const html = renderHorseMarketPressure(quiet, start, end - 100000);
    assert.ok(html.includes('NEUTRAL'));
    assert.ok(!html.includes('0.00%'));
});
test('final-five values update before the off and are removed at scheduled start', () => {
    const live = { ...summary, observed_at: (end - 33000) / 1000, total: { available: true, back_activity: 1000, lay_activity: 0, net: 100, direction: 'BACK' } };
    const html = renderHorseMarketPressure(live, start, end - 33000);
    assert.ok(html.includes('+100.00%'));
    assert.ok(html.includes('Final 5 minutes'));
    assert.ok(!html.includes('Stopped'));
    const stopped = renderHorseMarketPressure(live, start, end);
    assert.ok(stopped.includes('Pre-race monitoring ended'));
    assert.ok(!stopped.includes('+100.00%'));
    assert.ok(!stopped.includes('BACK TREND'));
    assert.ok(!stopped.includes('System unit'));
});
test('translated card text is escaped and Georgian unit wording is displayed', () => {
    globalThis.bfTranslations = { 'System unit': 'სისტემის ერთეული', 'Estimated Market Pressure': '<img src=x onerror=alert(1)>' };
    try {
        const html = renderHorseMarketPressure(summary, start, end - 100000);
        assert.ok(html.includes('&lt;img'));
        assert.ok(html.includes('სისტემის ერთეული'));
    } finally { delete globalThis.bfTranslations; }
});

test('real odds movements are visible immediately without inventing activity amounts', () => {
    const noActivity = { ...summary, status: 'collecting', total: { available: false }, last_five: { available: false } };
    const shortening = renderHorseMarketPressure(noActivity, start, end - 299000, { previousBackOdds: 2.84, currentBackOdds: 2.72 });
    assert.ok(shortening.includes('Odds shortening'));
    assert.ok(shortening.includes('↓'));
    assert.ok(!shortening.includes('100.0%'));
    const drifting = renderHorseMarketPressure(noActivity, start, end - 269000, { previousBackOdds: 2.72, currentBackOdds: 2.84 });
    assert.ok(drifting.includes('Odds drifting'));
    assert.ok(drifting.includes('↑'));
    assert.ok(!drifting.includes('LAY TREND'));
});

test('positive balanced activity displays equal green and red segments; missing activity has no fabricated split', () => {
    const balanced = { ...summary, total: { ...summary.total, back_activity: 70, lay_activity: 70, net: 0, direction: 'NEUTRAL' } };
    const html = renderHorseMarketPressure(balanced, start, end - 100000);
    assert.ok(html.includes('width:50%;background:var(--text-success)'));
    assert.ok(html.includes('width:50%;background:var(--text-danger)'));
    assert.ok(html.includes('BACK 50.0%'));
    assert.ok(html.includes('LAY 50.0%'));
    const missing = renderHorseMarketPressure(null, start, end - 100000);
    assert.ok(!missing.includes('50.0%'));
    assert.ok(!missing.includes('width:'));
    assert.ok(missing.includes('data-pressure-mode="unavailable"'));
});
test('new observations can flip the accumulated activity from BACK to LAY within the final five minutes', () => {
    const back = renderHorseMarketPressure(summary, start, end - 100000);
    const next = { ...summary, observed_at: (end - 70000) / 1000, total: { ...summary.total, lay_activity: 16000, net: -100 / 3, direction: 'LAY' } };
    const lay = renderHorseMarketPressure(next, start, end - 70000);
    assert.ok(back.includes('BACK TREND'));
    assert.ok(back.includes('BACK 72.7%'));
    assert.ok(lay.includes('LAY TREND'));
    assert.ok(lay.includes('BACK 33.3%'));
    assert.ok(lay.includes('LAY 66.7%'));
    assert.ok(lay.includes('-33.33%'));
});

test('one-sided mixed activity fills its own colored side without turning the neutral direction into a trading signal', () => {
    for (const [back, lay, color] of [[28.5, 0, '--text-success'], [0, 44.37, '--text-danger']]) {
        const value = { ...summary, total: { ...summary.total, back_activity: back, lay_activity: lay, mixed: true, net: null, direction: 'NEUTRAL' } };
        const html = renderHorseMarketPressure(value, start, end - 100000);
        assert.ok(html.includes(`width:100%;background:var(${color})`));
        assert.ok(html.includes('NEUTRAL'));
        assert.ok(!html.includes('BACK TREND'));
        assert.ok(!html.includes('LAY TREND'));
    }
    const missingSide = { ...summary, total: { ...summary.total, back_activity: null, lay_activity: 70 } };
    assert.ok(!renderHorseMarketPressure(missingSide, start, end - 100000).includes('width:100%'));
});

test('zero classified activity with a mixed liquidity signal still shows the real odds lean without zero amount placeholders', () => {
    const zero = { ...summary, baseline_back_odds: 2, total: { available: true, back_activity: 0, lay_activity: 0, net: null, mixed: true, direction: 'NEUTRAL' } };
    const html = renderHorseMarketPressure(zero, start, end - 100000, { currentBackOdds: 2.2, previousBackOdds: 2.18 });
    assert.ok(html.includes('LAY lean (odds)'));
    assert.ok(!html.includes('>NEUTRAL<'));
    assert.ok(!html.includes('>0</strong>'));
    assert.ok(!html.includes('width:0%'));
    assert.ok(!html.includes('100.0%'));
});

test('price-only lean switches immediately and gives way to actual accumulated activity when it arrives', () => {
    const zero = { ...summary, baseline_back_odds: 2, total: { available: true, back_activity: 0, lay_activity: 0, net: null, mixed: false, direction: 'NEUTRAL' } };
    const back = renderHorseMarketPressure(zero, start, end - 100000, { currentBackOdds: 1.9 });
    const lay = renderHorseMarketPressure(zero, start, end - 90000, { currentBackOdds: 2.1 });
    assert.ok(back.includes('BACK lean (odds)'));
    assert.ok(lay.includes('LAY lean (odds)'));
    assert.ok(!back.includes('>0</strong>'));
    assert.ok(!lay.includes('>0</strong>'));
    assert.ok(back.includes('data-pressure-mode="odds"'));
    const observed = { ...zero, total: { available: true, back_activity: 25, lay_activity: 0, net: 100, mixed: false, direction: 'BACK' } };
    const activity = renderHorseMarketPressure(observed, start, end - 80000, { currentBackOdds: 1.8 });
    assert.ok(activity.includes('BACK TREND'));
    assert.ok(activity.includes('>25</strong>'));
    assert.ok(activity.includes('width:100%;background:var(--text-success)'));
    assert.ok(!activity.includes('BACK lean (odds)'));
    assert.ok(activity.includes('data-pressure-mode="activity"'));
});

test('delayed data cannot use the odds fallback to disguise missing live observations', () => {
    const stale = { ...summary, status: 'stale', baseline_back_odds: 2, total: { available: false } };
    const html = renderHorseMarketPressure(stale, start, end - 100000, { currentBackOdds: 2.2 });
    assert.ok(html.includes('Updates delayed'));
    assert.ok(html.includes('NO DATA'));
    assert.ok(!html.includes('LAY lean (odds)'));
    assert.ok(!html.includes('>0</strong>'));
});

test('two hours before start, existing API odds provide an early lean without activity amounts', () => {
    const early = { status: 'waiting', baseline_back_odds: 5.9, total: { available: false } };
    const now = end - 7200000;
    const back = renderHorseMarketPressure(early, start, now, { initialBackOdds: 6, currentBackOdds: 5.9 });
    assert.ok(back.includes('BACK lean (odds)'));
    assert.ok(back.includes('Odds shortening'));
    assert.ok(!back.includes('NO DATA'));
    assert.ok(!back.includes('System unit'));
    assert.ok(!back.includes('width:'));
    const lay = renderHorseMarketPressure(early, start, now + 1000, { initialBackOdds: 6, currentBackOdds: 6.4 });
    assert.ok(lay.includes('LAY lean (odds)'));
    assert.ok(lay.includes('Odds drifting'));
});

test('early history supports a reading when the API has no opening field; unchanged odds stay neutral', () => {
    const runner = { currentBackOdds: 5.9, backOddsHistory: [{ odds: null }, { odds: 6.2 }, { odds: 5.9 }] };
    const html = renderHorseMarketPressure(null, start, end - 7200000, runner);
    assert.ok(html.includes('BACK lean (odds)'));
    const neutral = renderHorseMarketPressure(null, start, end - 7200000, { initialBackOdds: 6, currentBackOdds: 6 });
    assert.ok(neutral.includes('NEUTRAL'));
    assert.ok(!neutral.includes('NO DATA'));
    const missing = renderHorseMarketPressure(null, start, end - 7200000, { currentBackOdds: 6 });
    assert.ok(missing.includes('NO DATA'));
});

test('the early reading transitions to ten-minute accumulated activity and still stops at scheduled start', () => {
    const runner = { initialBackOdds: 6, currentBackOdds: 5.9 };
    assert.ok(renderHorseMarketPressure(null, start, end - 7200000, runner).includes('BACK lean (odds)'));
    const live = { ...summary, observed_at: (end - 500000) / 1000 };
    const html = renderHorseMarketPressure(live, start, end - 500000, runner);
    assert.ok(html.includes('data-pressure-mode="activity"'));
    assert.ok(html.includes('+45.45%'));
    assert.ok(!html.includes('BACK lean (odds)'));
    assert.ok(renderHorseMarketPressure(live, start, end, runner).includes('Pre-race monitoring ended'));
});

test('explicit delayed status cannot masquerade as an early odds reading', () => {
    const html = renderHorseMarketPressure({ status: 'stale' }, start, end - 7200000, { initialBackOdds: 6, currentBackOdds: 5.9 });
    assert.ok(html.includes('NO DATA'));
    assert.ok(!html.includes('BACK lean (odds)'));
});
