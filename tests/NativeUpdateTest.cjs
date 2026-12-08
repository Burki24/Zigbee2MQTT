'use strict';

const assert = require('node:assert/strict');
const {createHmac} = require('node:crypto');
const test = require('node:test');
const {authenticate, checkTarget, compareVersions} = require('../Bridge/HostMaintenance/native-update.cjs');

test('native update authentication binds the target, bridge, action and expiry', () => {
    const key = 'a'.repeat(64);
    const clock = 1_800_000_000;
    const id = 'b'.repeat(32);
    const expires = clock + 60;
    const target = '2.14.3';
    const payload = {
        id, expires, target,
        signature: createHmac('sha256', key)
            .update('request\nfixture\napply\n' + id + '\n' + expires + '\n' + target)
            .digest('hex')
    };
    assert.equal(authenticate(key, 'fixture', 'apply', payload, clock), true);
    assert.equal(authenticate(key, 'other', 'apply', payload, clock), false);
    assert.equal(authenticate(key, 'fixture', 'check', payload, clock), false);
    assert.equal(authenticate(key, 'fixture', 'apply', payload, expires + 1), false);
    assert.equal(authenticate(key, 'fixture', 'apply', {...payload, target: '2.14.4'}, clock), false);
    assert.equal(authenticate(key, 'fixture', 'apply', {...payload, expires: expires + 1}, clock), false);
    assert.equal(authenticate('c'.repeat(64), 'fixture', 'apply', payload, clock), false);
});

test('stable versions are compared by numeric components', () => {
    assert.ok(compareVersions('2.14.10', '2.14.9') > 0);
    assert.ok(compareVersions('2.9.14', '2.14.3') < 0);
    assert.equal(compareVersions('2.14.3', '2.14.3'), 0);
});

test('Dev checks compare the upstream commit for running installations without requiring a Stable backup', async (t) => {
    const newest = 'b'.repeat(40);
    const fetch = t.mock.method(globalThis, 'fetch', async () => ({
        ok: true,
        json: async () => ({name: 'dev', commit: {sha: newest}})
    }));
    const dev = {installed: '2.14.4-dev', commit: 'a'.repeat(8), stableBackup: '', running: true};

    assert.deepEqual(await checkTarget('check-dev', {...dev, running: false}), ['not-running', '']);
    assert.equal(fetch.mock.callCount(), 0);
    assert.deepEqual(await checkTarget('check-dev', dev), ['available', newest]);
    assert.deepEqual(await checkTarget('check-dev', {...dev, commit: 'b'.repeat(8)}), ['current', newest]);
    assert.deepEqual(await checkTarget('check-dev', {...dev, commit: ''}), ['available', newest]);
    assert.deepEqual(await checkTarget('check-dev', {...dev, installed: '2.14.4'}), ['available', newest]);
    assert.deepEqual(await checkTarget('check', dev), ['wrong-channel', '']);
});

test('native channel requests bind a Dev commit or the exact Stable backup', () => {
    const key = 'a'.repeat(64);
    const now = 1_800_000_000;
    const id = 'b'.repeat(32);
    const request = (action, target) => ({
        id, expires: now + 60, target,
        signature: createHmac('sha256', key).update(['request', 'fixture', action, id, now + 60, target].join('\n')).digest('hex')
    });
    const commit = 'c'.repeat(40);
    const backup = '2.14.3@' + id;
    for (const action of ['check-dev', 'check-restore']) {
        assert.equal(authenticate(key, 'fixture', action, request(action, ''), now), true);
        assert.equal(authenticate(key, 'fixture', action, request(action, commit), now), false);
    }
    assert.equal(authenticate(key, 'fixture', 'apply-dev', request('apply-dev', commit), now), true);
    assert.equal(authenticate(key, 'fixture', 'apply-dev', request('apply-dev', 'dev'), now), false);
    assert.equal(authenticate(key, 'fixture', 'apply-restore', request('apply-restore', backup), now), true);
    assert.equal(authenticate(key, 'fixture', 'apply-restore', request('apply-restore', '2.14.3'), now), false);
    assert.equal(authenticate(key, 'fixture', 'apply-restore', request('apply-dev', commit), now), false);
    assert.equal(authenticate(key, 'fixture', 'check-service', request('check-service', ''), now), true);
    assert.equal(authenticate(key, 'fixture', 'apply-service', request('apply-service', commit), now), true);
    assert.equal(authenticate(key, 'fixture', 'apply-service', request('apply-service', 'https://example.test/worker.py'), now), false);
    assert.equal(authenticate(key, 'fixture', 'apply-service', request('apply-dev', commit), now), false);
});
