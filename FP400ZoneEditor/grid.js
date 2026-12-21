/* The first bit is the cell to the sensor's right in the nearest row (+350 to +400 cm). */
const FP400Grid = (() => {
    const columns = 16;
    const rows = 20;

    function encode(cells) {
        const bytes = new Uint8Array(columns * rows / 8);
        for (const cell of cells) {
            const x = cell % columns;
            const y = Math.floor(cell / columns);
            const bit = (rows - 1 - y) * columns + (columns - 1 - x);
            bytes[bit >> 3] |= 0x80 >> (bit % 8);
        }
        return [...bytes].map(value => value.toString(16).padStart(2, '0')).join('');
    }

    function decode(mask) {
        const cells = new Set();
        if (typeof mask !== 'string' || !/^[0-9a-f]{80}$/i.test(mask)) return cells;
        const bytes = mask.match(/../g).map(value => Number.parseInt(value, 16));
        for (let bit = 0; bit < rows * columns; bit++) {
            if (bytes[bit >> 3] & (0x80 >> (bit % 8))) {
                cells.add((rows - 1 - Math.floor(bit / columns)) * columns + (columns - 1 - (bit % columns)));
            }
        }
        return cells;
    }

    function compareMasks(savedMask, currentMask) {
        const saved = decode(savedMask);
        const current = decode(currentMask);
        return Array.from({length: columns * rows}, (_, index) => {
            if (saved.has(index)) return current.has(index) ? 'both' : 'added';
            if (!current.has(index)) return 'empty';
            // A whole zone that exists only on the sensor will never be removed.
            return savedMask == null ? 'kept' : 'removed';
        });
    }

    function cellsBetween(start, end, tool) {
        const cells = [];
        if (tool === 'rectangle') {
            for (let y = Math.min(start.y, end.y); y <= Math.max(start.y, end.y); y++) {
                for (let x = Math.min(start.x, end.x); x <= Math.max(start.x, end.x); x++) {
                    cells.push(y * columns + x);
                }
            }
        } else {
            const steps = Math.max(Math.abs(start.x - end.x), Math.abs(start.y - end.y), 1);
            for (let step = 0; step <= steps; step++) {
                const x = Math.round(start.x + (end.x - start.x) * step / steps);
                const y = Math.round(start.y + (end.y - start.y) * step / steps);
                cells.push(y * columns + x);
            }
        }
        return cells;
    }

    function fitRoom(canvasWidth, canvasHeight, width, height) {
        const fit = Math.min((canvasWidth - 24) / width, (canvasHeight - 24) / height);
        const fittedWidth = width * fit;
        const fittedHeight = height * fit;
        return {left: (canvasWidth - fittedWidth) / 2, top: (canvasHeight - fittedHeight) / 2,
            width: fittedWidth, height: fittedHeight, fit};
    }

    function snapDirection(sensor, target, room, degrees) {
        if (degrees !== 45 && degrees !== 90) return target;
        const dx = (target[0] - sensor[0]) * room.width;
        const dy = (target[1] - sensor[1]) * room.height;
        const angle = Math.atan2(dy, dx);
        const distance = Math.hypot(dx, dy);
        const step = degrees * Math.PI / 180;
        const count = 360 / degrees;
        const rays = Array.from({length: count}, (_, i) => {
            const heading = i * step;
            return {heading, error: Math.abs(Math.atan2(Math.sin(heading - angle), Math.cos(heading - angle)))};
        }).sort((a, b) => a.error - b.error);

        for (const {heading} of rays) {
            // Normalized components retain the angle in the displayed, potentially rectangular plan.
            const vector = [
                (Math.abs(Math.cos(heading)) < 1e-10 ? 0 : Math.cos(heading)) / room.width,
                (Math.abs(Math.sin(heading)) < 1e-10 ? 0 : Math.sin(heading)) / room.height
            ];
            const reach = Math.min(distance, ...vector.map((component, axis) => component === 0
                ? Infinity : ((component > 0 ? 1 : 0) - sensor[axis]) / component));
            if (reach * Math.hypot(...vector) < 0.005) continue;
            return vector.map((component, axis) => Math.max(0, Math.min(1, sensor[axis] + reach * component)));
        }
        return target;
    }

    function roomTransform(placement, room, cellSize) {
        const point = ([x, y]) => [room.left + x * room.width, room.top + y * room.height];
        const [sensor, direction] = placement.points.map(point);
        let pixelsPerMetre = room.fit;
        if (placement.scale) {
            const [a, b] = placement.scale.points.map(point);
            pixelsPerMetre = Math.hypot(b[0] - a[0], b[1] - a[1]) / placement.scale.distance;
        }
        const scale = pixelsPerMetre * 0.5 / cellSize;
        const angle = Math.atan2(direction[1] - sensor[1], direction[0] - sensor[0]) + Math.PI / 2;
        const cos = Math.cos(angle);
        const sin = Math.sin(angle);
        const gridOrigin = [columns * cellSize / 2, rows * cellSize];
        const toGrid = (x, y) => {
            const dx = (x - sensor[0]) / scale;
            const dy = (y - sensor[1]) / scale;
            return [dx * cos + dy * sin + gridOrigin[0], -dx * sin + dy * cos + gridOrigin[1]];
        };
        const toSensor = (x, y) => {
            const [gx, gy] = toGrid(x, y);
            return [(gx - gridOrigin[0]) * 50 / cellSize, (gridOrigin[1] - gy) * 50 / cellSize];
        };
        const fromSensor = (x, y) => {
            const dx = x * cellSize * scale / 50;
            const dy = -y * cellSize * scale / 50;
            return [sensor[0] + dx * cos - dy * sin, sensor[1] + dx * sin + dy * cos];
        };

        const halfWidth = room.width / 2;
        const halfHeight = room.height / 2;
        const roomCentre = [room.left + halfWidth, room.top + halfHeight];
        const [roomX, roomY] = toGrid(...roomCentre);
        const roomHalfGridX = (halfWidth * Math.abs(cos) + halfHeight * Math.abs(sin)) / scale;
        const roomHalfGridY = (halfWidth * Math.abs(sin) + halfHeight * Math.abs(cos)) / scale;
        const halfCell = cellSize / 2;
        const cellHalfScreen = halfCell * scale * (Math.abs(cos) + Math.abs(sin));
        // Check overlap on the room and sensor axes. Touching only at an edge does not make a cell visible.
        const overlaps = (a, b, limit) => Math.abs(a - b) < limit - 1e-8;
        const cellInRoom = ({x, y}) => {
            const gx = (x + 0.5) * cellSize;
            const gy = (y + 0.5) * cellSize;
            const dx = (gx - gridOrigin[0]) * scale;
            const dy = (gy - gridOrigin[1]) * scale;
            const cx = sensor[0] + dx * cos - dy * sin;
            const cy = sensor[1] + dx * sin + dy * cos;
            return overlaps(gx, roomX, roomHalfGridX + halfCell)
                && overlaps(gy, roomY, roomHalfGridY + halfCell)
                && overlaps(cx, roomCentre[0], halfWidth + cellHalfScreen)
                && overlaps(cy, roomCentre[1], halfHeight + cellHalfScreen);
        };
        return {scale, angle, sensor, toGrid, cellInRoom, toSensor, fromSensor};
    }

    // Text stays upright. Project its padded screen bounds onto the sensor axes.
    function overviewLabelPoint(zone, halfWidth, halfHeight, {size, scene, marked, occupied, zones = []}) {
        const {cells, box} = zone;
        const {room, transform} = scene ?? {};
        const scale = size * (transform?.scale ?? 1);
        const cos = Math.abs(Math.cos(transform?.angle ?? 0));
        const sin = Math.abs(Math.sin(transform?.angle ?? 0));
        const dx = (cos * halfWidth + sin * halfHeight) / scale;
        const dy = (sin * halfWidth + cos * halfHeight) / scale;
        const frame = room ?? {left: 0, top: 0, width: columns * size, height: rows * size};
        if (frame.width < halfWidth * 2 || frame.height < halfHeight * 2) return null;
        const clamp = (n, low, high) => Math.max(low, Math.min(n, high));
        let best = null;
        let distance = Infinity;
        let centreX, centreY;

        function consider(gx, gy) {
            const [px, py] = transform ? transform.fromSensor((gx - columns / 2) * 50, (rows - gy) * 50)
                : [gx * size, gy * size];
            const x = clamp(px, frame.left + halfWidth, frame.left + frame.width - halfWidth);
            const y = clamp(py, frame.top + halfHeight, frame.top + frame.height - halfHeight);
            if (x !== px || y !== py) {
                const [sx, sy] = transform ? transform.toGrid(x, y) : [x, y];
                gx = sx / size;
                gy = sy / size;
            }
            let score = (gx - centreX) ** 2 + (gy - centreY) ** 2;
            if (score >= distance) return;
            if (occupied.some(other => Math.abs(x - other.x) < halfWidth + other.halfWidth
                && Math.abs(y - other.y) < halfHeight + other.halfHeight)) return;

            const left = gx - dx, right = gx + dx, top = gy - dy, bottom = gy + dy;
            if (box && (left < box.left || right > box.right || top < box.top || bottom > box.bottom)) return;
            if (cells && (left < 0 || right > columns || top < 0 || bottom > rows)) return;
            // Check every touched cell, including holes in irregular device zones.
            const touched = [];
            for (let row = Math.max(0, Math.floor(top)); row < Math.min(rows, bottom); row++) {
                for (let col = Math.max(0, Math.floor(left)); col < Math.min(columns, right); col++) {
                    const cell = row * columns + col;
                    if (marked.has(cell) || (cells && !cells.has(cell))) return;
                    touched.push(cell);
                }
            }
            // Prefer a nearby unambiguous spot, but allow nested or coincident zones.
            const shared = zones.some(other => {
                if (other === zone) return false;
                if (other.cells) return touched.some(cell => other.cells.has(cell));
                return left < other.box.right && right > other.box.left && top < other.box.bottom && bottom > other.box.top;
            });
            if (shared) score += 4;
            if (score >= distance) return;
            distance = score;
            best = {x, y, halfWidth, halfHeight};
        }

        if (box) {
            centreX = (box.left + box.right) / 2;
            centreY = (box.top + box.bottom) / 2;
            if (box.right - box.left < 2 * dx || box.bottom - box.top < 2 * dy) return null;
            consider(centreX, centreY);
            if (distance === 0) return best;
            // Include partial cells and keep the search bounded even for rectangles outside the grid.
            function candidates(low, high, margin, limit) {
                const values = new Set([(low + high) / 2, low + margin, high - margin]);
                for (let i = Math.max(0, Math.floor(low)); i < Math.min(limit, high); i++) {
                    values.add((Math.max(low, i) + Math.min(high, i + 1)) / 2);
                }
                return values;
            }
            const xs = candidates(box.left, box.right, dx, columns);
            const ys = candidates(box.top, box.bottom, dy, rows);
            for (const x of xs) for (const y of ys) consider(x, y);
        } else if (cells.size) {
            const points = [...cells].map(cell => [cell % columns + 0.5, Math.floor(cell / columns) + 0.5]);
            centreX = points.reduce((sum, [x]) => sum + x, 0) / points.length;
            centreY = points.reduce((sum, [, y]) => sum + y, 0) / points.length;
            consider(centreX, centreY);
            for (const [x, y] of points) consider(x, y);
        }
        return best;
    }

    function rectangleBetween(a, b) {
        const x = [Math.round(a[0]), Math.round(b[0])].sort((first, second) => first - second);
        const y = [Math.round(a[1]), Math.round(b[1])].sort((first, second) => first - second);
        return {x_min: x[0], x_max: x[1], y_min: y[0], y_max: y[1]};
    }

    // The sensor sits at the bottom centre. Keep fractional cells for the room and grid views.
    function softwareGridBox({x_min, x_max, y_min, y_max}) {
        const width = columns * 50;
        const height = rows * 50;
        return {
            left: (width / 2 + x_min) / 50, right: (width / 2 + x_max) / 50,
            top: (height - y_max) / 50, bottom: (height - y_min) / 50
        };
    }

    function maskIntersections(box, mask) {
        const parts = [];
        for (const cell of mask) {
            const x = cell % columns;
            const y = Math.floor(cell / columns);
            const left = Math.max(box.left, x);
            const right = Math.min(box.right, x + 1);
            const top = Math.max(box.top, y);
            const bottom = Math.min(box.bottom, y + 1);
            if (left < right && top < bottom) parts.push({left, right, top, bottom});
        }
        return parts;
    }

    return {columns, rows, encode, decode, compareMasks, cellsBetween, fitRoom, roomTransform, snapDirection,
        rectangleBetween, softwareGridBox, maskIntersections, edgeIntersections: maskIntersections, overviewLabelPoint};
})();

if (typeof module !== 'undefined' && module.exports) {
    module.exports = FP400Grid;
}
