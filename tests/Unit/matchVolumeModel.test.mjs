import test from 'node:test';
import assert from 'node:assert/strict';
import { rankMatches, volumeBand, quoteHistory, quoteDirection } from '../../resources/users/js/matchVolumeModel.js';

const match = (id, total, share) => ({ id, matched_total:total, starts_at:100, cells:{ home:{ matched_share:share } } });
test('ranking crosses 90% in both directions and resolves high-volume ties deterministically', () => {
    assert.deepEqual(rankMatches([match('a',5000,89.99),match('b',100,90),match('c',200,95)]).map(m=>m.id),['c','b','a']);
    assert.deepEqual(rankMatches([match('a',5001,91),match('b',101,89)]).map(m=>m.id),['a','b']);
    assert.deepEqual(rankMatches([match('z',null,null),match('b',0,0),match('a',0,0)]).map(m=>m.id),['a','b','z']);
});
test('percentage colors cover every threshold and treat 80–90 as orange', () => {
    for (const [share,band] of [[null,''],[29.9,''],[30,'pct-light-yellow'],[49.99,'pct-light-yellow'],[50,'pct-dark-yellow'],[69.99,'pct-dark-yellow'],[70,'pct-orange'],[80,'pct-orange'],[89.99,'pct-orange'],[90,'pct-red'],[100,'pct-red']]) assert.equal(volumeBand(share),band);
});
test('previous-to-current movement uses the actual previous quote, never the monitor opening baseline', () => {
    const drop = quoteHistory({ current:1.85,previous:1.95,from:1.5 });
    assert.deepEqual(drop,{ current:1.85,previous:1.95 }); assert.equal(quoteDirection(drop),'down');
    const rise = quoteHistory({ current:2.1 },drop);
    assert.deepEqual(rise,{ current:2.1,previous:1.85 }); assert.equal(quoteDirection(rise),'up');
    assert.deepEqual(quoteHistory({ current:2.1 },rise),rise);
    assert.equal(quoteDirection(quoteHistory({ current:1.01 })), '');
    assert.equal(quoteHistory({ current:null }), null);
});
