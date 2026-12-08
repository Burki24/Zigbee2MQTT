const test = require('node:test');
const assert = require('node:assert/strict');
const {encode, decode, cellsBetween, fitRoom, roomTransform} = require('../FP400ZoneEditor/grid.js');

test('mask coordinates follow the sensor frame in both axes', () => {
    const nearestRight = '80' + '00'.repeat(39);
    const nearestLeft = '0001' + '00'.repeat(38);
    const farthestRight = '00'.repeat(38) + '8000';
    const farthestLeft = '00'.repeat(39) + '01';
    for (const [mask, cell] of [[nearestRight, 319], [nearestLeft, 304], [farthestRight, 15], [farthestLeft, 0]]) {
        assert.deepEqual(decode(mask), new Set([cell]));
        assert.equal(encode(new Set([cell])), mask);
    }
    assert.equal(encode(decode('ff'.repeat(40))), 'ff'.repeat(40));
    assert.equal(encode(decode('invalid')), '00'.repeat(40));
});

test('drawing selects the same cells dragging forward and backward', () => {
    assert.deepEqual(cellsBetween({x: 4, y: 7}, {x: 2, y: 6}, 'rectangle'), [98, 99, 100, 114, 115, 116]);
    assert.deepEqual(cellsBetween({x: 2, y: 6}, {x: 5, y: 6}, 'cells'), [98, 99, 100, 101]);
});

test('a rotated and calibrated floor plan maps clicks back to the same native cells', () => {
    const room = fitRoom(824, 624, 800, 400);
    const placement = {mode: 'wall', points: [[0.25, 0.75], [0.5, 0.75]],
        scale: {points: [[0.1, 0.1], [0.1, 0.6]], distance: 4}};
    const {scale, angle, sensor, toGrid} = roomTransform(placement, room, 30);
    assert.equal(scale, 5 / 6);
    assert.equal(angle, Math.PI / 2);
    assert.deepEqual(sensor, [212, 412]);
    assert.deepEqual(toGrid(224.5, 599.5).map(Math.round), [465, 585]);
    const [x, y] = toGrid(224.5, 599.5);
    assert.equal(encode(new Set([Math.floor(y / 30) * 16 + Math.floor(x / 30)])), '80' + '00'.repeat(39));
});

test('a ceiling sensor can be placed inside a scaled room sketch', () => {
    const room = fitRoom(480, 600, 8, 10);
    const placement = {mode: 'ceiling', points: [[0.5, 0.5], [0.5, 0.2]], room: [8, 10]};
    const {scale, angle, sensor, toGrid} = roomTransform(placement, room, 30);
    assert.equal(angle, 0);
    assert.deepEqual(sensor, [240, 300]);
    assert.equal(scale, 0.95);
    assert.deepEqual(toGrid(240, 271.5), [240, 570]);
    assert.ok(toGrid(240, 328.5)[1] > 600);
});

test('resizing the room changes the visible part of the fixed 50 cm grid', () => {
    for (const [width, height, expected] of [[5, 4, 80], [4, 3, 48]]) {
        const room = fitRoom(480, 600, width, height);
        const placement = {mode: 'wall', points: [[0.5, 1], [0.5, 0.1]], room: [width, height]};
        const {cellInRoom, scale} = roomTransform(placement, room, 30);
        const cells = Array.from({length: 320}, (_, i) => ({x: i % 16, y: Math.floor(i / 16)}));
        assert.equal(cells.filter(cellInRoom).length, expected);
        assert.ok(Math.abs(30 * scale - room.fit / 2) < 1e-8);
        assert.equal(cellInRoom({x: 7, y: 19}), true);
        assert.equal(cellInRoom({x: 7, y: 11}), false);
    }
});

test('room clipping keeps a partially visible cell at a rotated edge', () => {
    const room = fitRoom(480, 600, 5, 4);
    const placement = {mode: 'wall', points: [[1, 1], [0, 0]], room: [5, 4]};
    const {cellInRoom} = roomTransform(placement, room, 30);
    assert.equal(cellInRoom({x: 7, y: 19}), true);
    assert.equal(cellInRoom({x: 8, y: 19}), true);
    assert.equal(cellInRoom({x: 8, y: 1}), false);
    assert.equal(cellInRoom({x: 15, y: 19}), false);
});
