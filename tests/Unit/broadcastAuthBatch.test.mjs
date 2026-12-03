import test from 'node:test';
import assert from 'node:assert/strict';
import { createBroadcastAuthBatch } from '../../resources/users/js/broadcastAuthBatch.js';

const settle = () => new Promise(resolve => setImmediate(resolve));
function setup(fetchRequest) {
    const timers = [];
    const authorize = createBroadcastAuthBatch({ endpoint: '/broadcasting/auth/batch', csrfToken: () => 'csrf-test', fetchRequest, schedule: callback => { timers.push(callback); return timers.length; } });
    return { authorize, flush: () => timers.shift()?.(), timers };
}
const allowed = body => ({ ok: true, json: async () => ({ authorizations: Object.fromEntries(body.channels.map(channel => [channel, { auth: `${body.socket_id}:${channel}` }])) }) });

test('twenty race channels share one request while retaining separate channel signatures', async () => {
    const requests = [], completed = [];
    const { authorize, flush } = setup(async (url, options) => { requests.push({ url, options }); return allowed(JSON.parse(options.body)); });
    for (let index = 0; index < 20; index++) authorize({ socketId: '123.456', channelName: `private-sports.horseracing.odds.${index}` }, (error, data) => completed.push({ error, data }));
    flush(); await settle();
    assert.equal(requests.length, 1); assert.equal(completed.length, 20);
    assert.equal(JSON.parse(requests[0].options.body).channels.length, 20);
    assert.equal(requests[0].options.credentials, 'same-origin');
    assert.equal(requests[0].options.headers['X-CSRF-TOKEN'], 'csrf-test');
    for (const { error, data } of completed) { assert.equal(error, null); assert.ok(data.auth.startsWith('123.456:')); }
});

test('duplicate authorization while queued or in flight shares the same request', async () => {
    let resolve, calls = 0, completed = 0;
    const { authorize, flush } = setup((url, options) => { calls++; return new Promise(done => { resolve = () => done(allowed(JSON.parse(options.body))); }); });
    const parameters = { socketId: '1.2', channelName: 'private-sports.horseracing.odds.456' };
    authorize(parameters, () => completed++); authorize(parameters, () => completed++);
    flush(); authorize(parameters, () => completed++);
    resolve(); await settle();
    assert.equal(calls, 1); assert.equal(completed, 3);
});

test('reconnecting socket IDs receive new signatures and never reuse previous authorization', async () => {
    const requests = [], completed = [];
    const { authorize, flush } = setup(async (url, options) => { const body = JSON.parse(options.body); requests.push(body); return allowed(body); });
    const channelName = 'private-sports.horseracing.odds.456';
    authorize({ socketId: '1.2', channelName }, (error, data) => completed.push(data.auth));
    authorize({ socketId: '3.4', channelName }, (error, data) => completed.push(data.auth));
    flush(); await settle();
    assert.equal(requests.length, 2); assert.notEqual(completed[0], completed[1]);
    authorize({ socketId: '5.6', channelName }, () => {}); flush(); await settle();
    assert.equal(requests.length, 3);
});

test('a forbidden channel does not poison allowed channels or start an authorization retry loop', async () => {
    let calls = 0; const results = [];
    const { authorize, flush, timers } = setup(async () => { calls++; return { ok: true, json: async () => ({ authorizations: { allowed: { auth: 'signed' } }, errors: { denied: { status: 403 } } }) }; });
    for (const channelName of ['allowed', 'denied']) authorize({ socketId: '1.2', channelName }, (error, data) => results.push({ channelName, error, data }));
    flush(); await settle();
    assert.equal(results.find(result => result.channelName === 'allowed').data.auth, 'signed');
    assert.equal(results.find(result => result.channelName === 'denied').error.status, 403);
    assert.equal(calls, 1); assert.equal(timers.length, 0);
});

test('large lists split into requests of at most fifty channels', async () => {
    const requests = []; let completed = 0;
    const { authorize, flush } = setup(async (url, options) => { const body = JSON.parse(options.body); requests.push(body); return allowed(body); });
    for (let index = 0; index < 101; index++) authorize({ socketId: '1.2', channelName: `race-${index}` }, () => completed++);
    flush(); await settle();
    assert.deepEqual(requests.map(body => body.channels.length), [50, 50, 1]); assert.equal(completed, 101);
});

test('an HTTP failure releases all callbacks without retrying or inventing signatures', async () => {
    const errors = []; let calls = 0;
    const { authorize, flush, timers } = setup(async () => { calls++; return { ok: false, status: 401 }; });
    for (const channelName of ['one', 'two']) authorize({ socketId: '1.2', channelName }, (error, data) => { errors.push(error); assert.equal(data, null); });
    flush(); await settle();
    assert.equal(errors.length, 2); assert.ok(errors.every(error => error.status === 401));
    assert.equal(calls, 1); assert.equal(timers.length, 0);
});
