const test = require('node:test');
const assert = require('node:assert/strict');
const {encode, decode, cellsBetween, planTransform} = require('../FP400ZoneEditor/grid.js');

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

test('calibration takes the measured distance, image proportions and sensor orientation into account', () => {
    const calibration = {points: [[0.1, 0.1], [0.1, 0.6], [0.25, 0.75], [0.5, 0.75]], distance: 4};
    const {scale, angle, sensor} = planTransform(calibration, 800, 400, 30);
    assert.equal(scale, 1.2);
    assert.equal(angle, -Math.PI / 2);
    assert.deepEqual(sensor, [200, 300]);
});
