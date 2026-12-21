const test = require('node:test');
const assert = require('node:assert/strict');
const {encode, decode, compareMasks, cellsBetween, fitRoom, roomTransform, snapDirection, rectangleBetween,
    softwareGridBox, edgeIntersections, overviewLabelPoint} = require('../FP400ZoneEditor/grid.js');

test('comparison maps the sensor corners and colors changes in the direction of a restore', () => {
    const saved = '8001' + '00'.repeat(38);
    const current = '80' + '00'.repeat(38) + '01';
    const cells = compareMasks(saved, current);
    assert.equal(cells.length, 320);
    assert.equal(cells[319], 'both');
    assert.equal(cells[304], 'added');
    assert.equal(cells[0], 'removed');
    assert.equal(cells.filter(cell => cell === 'empty').length, 317);
    assert.ok(compareMasks('FF'.repeat(40), null).every(cell => cell === 'added'));
    assert.ok(compareMasks(null, 'ff'.repeat(40)).every(cell => cell === 'kept'));
    assert.ok(compareMasks('FF'.repeat(40), 'ff'.repeat(40)).every(cell => cell === 'both'));
});

test('software overlaps retain partial cells, ignore touching edges and use sensor coordinates', () => {
    const box = softwareGridBox({x_min: -25, x_max: 50, y_min: 25, y_max: 75});
    assert.deepEqual(box, {left: 7.5, right: 9, top: 18.5, bottom: 19.5});
    // Two partial intersections. The adjacent cell on the right only shares a line.
    assert.deepEqual(edgeIntersections(box, new Set([295, 312, 313])), [
        {left: 7.5, right: 8, top: 18.5, bottom: 19},
        {left: 8, right: 9, top: 19, bottom: 19.5}
    ]);
    const nearRight = decode('80' + '00'.repeat(39));
    const corner = softwareGridBox({x_min: 399, x_max: 410, y_min: -1, y_max: 1});
    assert.deepEqual(edgeIntersections(corner, nearRight), [{left: 15.98, right: 16, top: 19.98, bottom: 20}]);
    assert.deepEqual(edgeIntersections(softwareGridBox({x_min: -450, x_max: -400, y_min: 1000, y_max: 1100}), new Set([0])), []);
});

test('software rectangles use centimetres on the rotated sensor axes', () => {
    const room = fitRoom(824, 624, 800, 400);
    const placement = {mode: 'wall', points: [[0.25, 0.75], [0.5, 0.75]],
        scale: {points: [[0.1, 0.1], [0.1, 0.6]], distance: 4}};
    const {toSensor, fromSensor, toGrid} = roomTransform(placement, room, 30);
    const nearLeft = toSensor(262, 362);
    const farRight = toSensor(312, 437);
    assert.deepEqual(nearLeft.map(Math.round), [-100, 100]);
    assert.deepEqual(farRight.map(Math.round), [50, 200]);
    assert.deepEqual(fromSensor(50, 200).map(Math.round), [312, 437]);
    const rectangle = rectangleBetween(farRight, nearLeft);
    assert.deepEqual(rectangle, {x_min: -100, x_max: 50, y_min: 100, y_max: 200});
    const box = softwareGridBox(rectangle);
    assert.deepEqual(toGrid(262, 362).map(Math.round), [box.left * 30, box.bottom * 30]);
    assert.deepEqual(toGrid(312, 437).map(Math.round), [box.right * 30, box.top * 30]);
});

test('upright labels fit inside the rotated software rectangle and the visible room', () => {
    const room = fitRoom(480, 600, 6, 5);
    const placement = {mode: 'ceiling', points: [[0.35, 0.6], [0.8, 0.2]]};
    const transform = roomTransform(placement, room, 30);
    const layout = {size: 30, scene: {room, transform}, marked: new Set(), occupied: []};
    const box = softwareGridBox({x_min: -75, x_max: 75, y_min: 130, y_max: 610});
    const point = overviewLabelPoint({box}, 15, 11, layout);
    assert.ok(point);
    for (const x of [point.x - 15, point.x + 15]) {
        for (const y of [point.y - 11, point.y + 11]) {
            assert.ok(x >= room.left && x <= room.left + room.width);
            assert.ok(y >= room.top && y <= room.top + room.height);
            const [gx, gy] = transform.toGrid(x, y);
            assert.ok(gx / 30 >= box.left && gx / 30 <= box.right);
            assert.ok(gy / 30 >= box.top && gy / 30 <= box.bottom);
        }
    }
    const narrow = softwareGridBox({x_min: -20, x_max: 20, y_min: 130, y_max: 220});
    assert.equal(overviewLabelPoint({box: narrow}, 15, 11, layout), null);
});

test('native numbers stay out of holes, masks and protected screen areas', () => {
    const cells = new Set([0, 1, 2, 16, 18, 32, 33, 34]);
    const layout = {size: 30, marked: new Set([1, 16, 18]), occupied: [{x: 45, y: 75, halfWidth: 9, halfHeight: 12}]};
    const point = overviewLabelPoint({cells}, 9, 12, layout);
    assert.ok([15, 75].includes(point.x) && [15, 75].includes(point.y));
    assert.equal(overviewLabelPoint({cells}, 16, 16, layout), null);
    assert.equal(overviewLabelPoint({cells: new Set([1])}, 5, 5, layout), null);
});

test('nearby clear label positions are preferred to another zone outline', () => {
    const device = {cells: new Set([0, 1, 2])};
    const software = {box: {left: 1.5, right: 3.5, top: 0, bottom: 1}};
    const layout = {size: 30, marked: new Set(), occupied: [], zones: [device, software]};
    assert.equal(overviewLabelPoint(device, 8, 10, layout).x, 15);
    assert.ok(overviewLabelPoint(software, 6, 10, layout).x >= 96);
    layout.marked.add(0);
    assert.equal(overviewLabelPoint(device, 8, 10, layout).x, 45);
});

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

test('angle snapping uses the displayed aspect ratio', () => {
    const room = fitRoom(824, 624, 800, 400);
    const sensor = [0.25, 0.25];
    const target = [0.45, 0.65];
    const diagonal = snapDirection(sensor, target, room, 45);
    assert.ok(Math.abs((diagonal[0] - sensor[0]) * room.width - (diagonal[1] - sensor[1]) * room.height) < 1e-8);
    const vertical = snapDirection(sensor, [0.26, 0.9], room, 90);
    assert.equal(vertical[0], sensor[0]);
    assert.ok(Math.abs((vertical[1] - sensor[1]) * room.height - Math.hypot(8, 260)) < 1e-8);
    assert.deepEqual(snapDirection(sensor, target, room, 0), target);
});

test('angle snapping keeps the direction marker inside the plan at walls and corners', () => {
    const room = fitRoom(824, 624, 800, 400);
    const clipped = snapDirection([0.75, 0.95], [1, 0.99], room, 90);
    assert.deepEqual(clipped, [1, 0.95]);
    const fromWall = snapDirection([0.5, 0], [0.52, -0.5], room, 90);
    assert.equal(fromWall[1], 0);
    assert.ok(fromWall[0] > 0.5 && fromWall[0] <= 1);
    const diagonal = snapDirection([0, 0], [0.16, 0.2], room, 45);
    assert.ok(Math.abs(diagonal[0] * room.width - diagonal[1] * room.height) < 1e-8);
});
