'use strict';

const assert = require('node:assert/strict');
const {createHmac} = require('node:crypto');
const test = require('node:test');
const {authenticate, compareVersions} = require('../Discovery/native-update.cjs');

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
