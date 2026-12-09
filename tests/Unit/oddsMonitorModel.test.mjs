import test from 'node:test';
import assert from 'node:assert/strict';
import {price, sides, movement, history, newDrop, isExpired, leagueBlocks, pinnacleHistory} from '../../resources/users/js/oddsMonitorModel.js';
test('each selected market has the correct outcome columns', () => {
 assert.deepEqual(sides('match'), ['home','draw','away']);
 assert.deepEqual(sides('2.5'), ['over','under']);
 assert.deepEqual(sides('btts'), ['yes','no']);
});
test('odds movement and exact initial-to-latest history agree', () => {
 assert.equal(movement({from:3.6,current:3.1}), 'down');
 assert.equal(history({from:3.6,current:3.1}), '3.60 → 3.10');
 assert.equal(movement({from:2,current:2.2}), 'up');
 assert.equal(price(null), '—');
});
test('repeated drops animate once per revision and ignore duplicates', () => {
 assert.equal(newDrop({revision:'one',at:1},{revision:'two',at:2}), true);
 assert.equal(newDrop({revision:'two',at:2},{revision:'two',at:2}), false);
 assert.equal(newDrop({revision:'two',at:2},{revision:'one',at:1}), false);
});
test('removal uses the precise server cutoff even without another network update', () => {
 assert.equal(isExpired({remove_at:1180},1179.999),false);
 assert.equal(isExpired({remove_at:1180},1180),true);
});
test('chronological order keeps repeated league headers when leagues interleave', () => {
 const result=leagueBlocks([{id:1,league_key:'a'},{id:2,league_key:'b'},{id:3,league_key:'a'}]);
 assert.deepEqual(result.map(row=>row.match.id),[1,2,3]);
 assert.equal(new Set(result.map(row=>row.headerKey)).size,3);
});

test('first half and sport outcome columns remain specific to their sport', () => {
 assert.deepEqual(sides('first-match'), ['home','draw','away']);
 assert.deepEqual(sides('first-0.5'), ['over','under']);
 assert.deepEqual(sides('match','tennis'), ['home','away']);
 assert.deepEqual(sides('match','cricket'), ['home','draw','away']);
});
test('original provider baseline survives a rebound while latest drop stays accurate', () => {
 const text=pinnacleHistory({initial:2.26,from:2.5,last_from:2.5,current:2.44}, {original:'Original',latestDrop:'Latest drop'});
 assert.equal(text,'Original: 2.26 → 2.44\nLatest drop: 2.50 → 2.44');
});
