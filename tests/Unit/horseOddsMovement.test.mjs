import test from 'node:test';
import assert from 'node:assert/strict';
import { horseOddsMovement, analyzeHorseChange } from '../../resources/users/js/horseOddsMovement.js';
import { renderHorseMarketPressure } from '../../resources/users/js/horseMarketPressure.js';

const start = '2033-05-18T03:33:20Z';
const now = Date.parse(start) - 240000;
const collecting = { status: 'collecting', total: { available: false } };

test('Drummond Hill arrows and badge agree despite the latest tick rising against an overall drop', () => {
    const runner = { initialBackOdds: 3.75, previousBackOdds: 2.54, currentBackOdds: 2.60 };
    const movement = horseOddsMovement(runner);
    assert.equal(movement.direction, 'down');
    assert.equal(movement.arrow, '↓↓');
    assert.equal(movement.baseline, 3.75);
    const html = renderHorseMarketPressure(collecting, start, now, runner);
    assert.ok(html.includes('↓↓ Odds shortening'));
    assert.ok(html.includes('BACK lean (odds)'));
    assert.ok(!html.includes('Odds drifting'));
    assert.ok(!html.includes('100.0%'));
});

test('the monitoring baseline takes precedence over the all-day opening price for arrows and badge', () => {
    const summary = { ...collecting, baseline_back_odds: 2.5, baseline_lay_odds: 2.54 };
    const runner = { initialBackOdds: 3.75, previousBackOdds: 2.54, currentBackOdds: 2.60, layOdds: 2.62, estimated_pressure: summary };
    const back = horseOddsMovement(runner);
    const lay = horseOddsMovement(runner, 'lay');
    assert.equal(back.baseline, 2.5);
    assert.equal(back.direction, 'up');
    assert.equal(back.pct, 4);
    assert.equal(lay.baseline, 2.54);
    assert.equal(lay.direction, 'up');
    const html = renderHorseMarketPressure(summary, start, now, runner);
    assert.ok(html.includes('↑ Odds drifting'));
    assert.ok(html.includes('LAY lean (odds)'));
    assert.ok(!html.includes('Odds shortening'));
});

test('equal or missing prices do not manufacture a BACK or LAY lean', () => {
    for (const runner of [{ currentBackOdds: 2.6, initialBackOdds: 2.6 }, { currentBackOdds: 0, initialBackOdds: 2.6 }, {}]) {
        assert.equal(horseOddsMovement(runner).arrow, '');
        const html = renderHorseMarketPressure(collecting, start, now, runner);
        assert.ok(!html.includes('BACK lean (odds)'));
        assert.ok(!html.includes('LAY lean (odds)'));
    }
});

test('the same change thresholds determine labels, percentages and single or double arrows', () => {
    assert.equal(analyzeHorseChange(2, 1.9).arrow, '↓↓');
    assert.equal(analyzeHorseChange(2, 2.1).arrow, '↑↑');
    assert.equal(analyzeHorseChange(2, 1.98).arrow, '↓');
    assert.equal(analyzeHorseChange(2, 2.02).arrow, '↑');
    assert.equal(analyzeHorseChange(0, 2).direction, 'flat');
});
