import test from 'node:test';
import assert from 'node:assert/strict';
import { horseFavouriteRanks, orderHorseFavourites } from '../../resources/users/js/horseFavouriteOrder.js';

const runner = (id, odds, priority = id) => ({ runnerId: id, currentBackOdds: odds, initialBackOdds: 5, sortPriority: priority });

test('current favourite badges and pinned row order agree while other runners keep their normal order', () => {
    const runners = [runner(1, 10), runner(2, 3), runner(3, 8), runner(4, 2), runner(5, 4)];
    const ranks = horseFavouriteRanks(runners);
    assert.deepEqual(orderHorseFavourites(runners, ranks).map(r => r.runnerId), [4, 2, 5, 1, 3]);
    assert.deepEqual([ranks['4'], ranks['2'], ranks['5']], [1, 2, 3]);
    assert.deepEqual(runners.map(r => r.runnerId), [1, 2, 3, 4, 5]);
});

test('a new favourite moves up on the next update and a displaced favourite returns to normal order', () => {
    const previous = [runner(4, 2), runner(2, 3), runner(5, 4), runner(1, 10), runner(3, 8)];
    const updated = previous.map(r => r.runnerId === 3 ? { ...r, currentBackOdds: 1.8 } : r);
    const ordered = orderHorseFavourites(updated, horseFavouriteRanks(updated));
    assert.deepEqual(ordered.map(r => r.runnerId), [3, 4, 2, 1, 5]);
    assert.equal(ordered[0], updated[4]);
});

test('equal favourites remain grouped and unpriced runners do not become favourites', () => {
    const runners = [runner(1, 0), runner(4, 2), runner(2, 2), runner(3, 3), runner(5, 4)];
    const ranks = horseFavouriteRanks(runners);
    assert.equal(ranks['1'], 0);
    assert.equal(ranks['2'], ranks['4']);
    assert.deepEqual(orderHorseFavourites(runners, ranks).map(r => r.runnerId), [2, 4, 3, 5, 1]);
});
