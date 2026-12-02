import test from 'node:test';
import assert from 'node:assert/strict';
import { horsePressureStatus, renderHorseMarketPressure } from '../../resources/users/js/horseMarketPressure.js';
const start = '2033-05-18T03:33:20Z';
const end = Date.parse(start);
const summary = {
    status: 'monitoring', observed_at: (end - 100000) / 1000,
    total: { available: true, back_activity: 8000, lay_activity: 3000, back_added: 500, lay_added: 100,
        back_percent: 8000 / 110, lay_percent: 3000 / 110, net: 5000 / 110, direction: 'BACK', mixed: false },
    last_five: { available: true, back_activity: 500, lay_activity: 100, net: 400 / 6, direction: 'BACK' },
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
test('estimated quantities, formula percentages, additions and final-five totals are separate', () => {
    const html = renderHorseMarketPressure(summary, start, end - 100000);
    for (const text of ['Estimated Market Pressure', 'Estimated BACK Activity', 'Estimated LAY Activity', 'BACK Percentage', 'LAY Percentage', '+45.45%', '72.7%', '27.3%', 'Market Direction', 'Final 5 minutes', 'Liquidity added for BACK']) assert.ok(html.includes(text), text);
    assert.ok(html.includes('not confirmed matched volume'));
});
test('mixed signals hide directional percentages while retaining the accumulated monetary amounts', () => {
    const mixed = { ...summary, total: { ...summary.total, direction: 'NEUTRAL', mixed: true } };
    const html = renderHorseMarketPressure(mixed, start, end - 100000);
    assert.ok(html.includes('NEUTRAL'));
    assert.ok(!html.includes('+45.45%'));
    assert.ok(!html.includes('72.7%'));
    assert.ok(!html.includes('27.3%'));
    assert.ok(html.includes('width:0%'));
    assert.ok(html.includes(Number(8000).toLocaleString()));
    assert.ok(html.includes('Mixed signal: odds movement opposes estimated activity.'));
});
test('a mixed final-five result also displays NEUTRAL rather than a directional percentage', () => {
    const value = { ...summary, last_five: { ...summary.last_five, mixed: true, direction: 'NEUTRAL' } };
    const html = renderHorseMarketPressure(value, start, end - 100000);
    assert.ok(html.includes('+45.45%'));
    assert.ok(!html.includes('+66.67%'));
    assert.ok(html.includes('NEUTRAL'));
});
test('stale or missing observations never display zero activity or old pressure as live', () => {
    for (const value of [null, { ...summary, status: 'stale' }, { ...summary, observed_at: null }]) {
        const html = renderHorseMarketPressure(value, start, end - 100000);
        assert.ok(!html.includes('+45.45%'));
        assert.ok(!html.includes('0.00%'));
        assert.ok(html.includes('NO DATA'));
        assert.ok(html.includes('—'));
    }
});
test('a quiet delta runner retains server-validated estimates without inventing a new observation', () => {
    const quiet = { ...summary, observed_at: (end - 291000) / 1000, validated_at: (end - 100000) / 1000 };
    assert.equal(horsePressureStatus(quiet, start, end - 100000), 'final-five');
    assert.ok(renderHorseMarketPressure(quiet, start, end - 100000).includes('+45.45%'));
    assert.ok(!renderHorseMarketPressure(quiet, start, end - 100000).includes('Waiting for fresh provider updates.'));
    assert.equal(horsePressureStatus(quiet, start, end - 24000), 'stale');
});
test('zero observed reductions are neutral with unavailable percentages instead of a fabricated ratio', () => {
    const quiet = { ...summary, total: { available: true, back_activity: 0, lay_activity: 0, net: null, back_percent: null, lay_percent: null, direction: 'NEUTRAL' } };
    const html = renderHorseMarketPressure(quiet, start, end - 100000);
    assert.ok(html.includes('No price-supported liquidity reductions yet.'));
    assert.ok(!html.includes('0.00%'));
});
test('translated strings are escaped before insertion into the runner card', () => {
    globalThis.bfTranslations = { 'Estimated Market Pressure': '<img src=x onerror=alert(1)>' };
    try { assert.ok(renderHorseMarketPressure(summary, start, end - 100000).includes('&lt;img')); }
    finally { delete globalThis.bfTranslations; }
});
