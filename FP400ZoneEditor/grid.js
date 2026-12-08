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

    function planTransform(calibration, width, height, cellSize) {
        const [start, end, sensor, direction] = calibration.points.map(([x, y]) => [x * width, y * height]);
        const scale = calibration.distance * (cellSize / 0.5) / Math.hypot(end[0] - start[0], end[1] - start[1]);
        const angle = -Math.PI / 2 - Math.atan2(direction[1] - sensor[1], direction[0] - sensor[0]);
        return {scale, angle, sensor};
    }

    return {columns, rows, encode, decode, cellsBetween, planTransform};
})();

if (typeof module !== 'undefined' && module.exports) {
    module.exports = FP400Grid;
}
