(() => {
    'use strict';

    const element = id => document.getElementById(id);
    const text = value => typeof translate === 'function' ? translate(value) : value;
    const plan = element('plan');
    const canvas = plan.querySelector('canvas');
    const ctx = canvas.getContext('2d');
    const {columns, rows, encode, decode, cellsBetween, fitRoom, roomTransform} = FP400Grid;
    const size = canvas.width / columns;
    const initial = JSON.parse(element('initialState').textContent);
    const labels = {
        busy: 'Another zone command is in progress.',
        invalid: 'The zone or command is invalid.',
        invalid_placement: 'Check the room dimensions or scale and choose distinct positioning points.',
        offline: 'The MQTT connection is offline.',
        positioned: 'Sensor position saved.',
        refresh: 'The zones changed. Read the zones again.',
        reported: 'Zone state reported by Zigbee2MQTT.',
        send_failed: 'The MQTT command could not be sent.',
        unavailable: 'The configured FP400 is unavailable.',
        unconfirmed: 'No matching zone state was reported. Read the zones again before editing.',
        unchanged: 'The zone already matches the reported state.'
    };
    const mountingNames = {wall: 'Wall mounting', ceiling: 'Ceiling mounting', left_corner: 'Left corner', right_corner: 'Right corner'};
    let state = initial;
    let floorPlan = null;
    let floorPlanLoading = Boolean(initial.floorPlan);
    let selected = 1;
    let cells = new Set();
    let history = [];
    let draftRevision = null;
    let gesture = null;
    let keyboardCell = null;
    let positioning = null;
    let positionCursor = null;
    let roomView = Boolean(savedPlacement());
    let removal = false;
    let waitingFor = '';
    let responseTimer = 0;
    let contextChanged = false;

    for (const control of document.querySelectorAll('[data-label]')) {
        control.textContent = text(control.dataset.label);
    }
    document.documentElement.lang = initial.language || 'en';

    const zoneByID = id => state.zones?.find(zone => zone.zone_id === id);
    const zoneLabel = id => state.labels[id] || text('Zone') + ' ' + id;

    function savedPlacement() {
        if (state.placement) return state.placement;
        if (!state.calibration) return null;
        return {
            mode: state.mounting?.mode || 'wall',
            points: state.calibration.points.slice(2),
            scale: {points: state.calibration.points.slice(0, 2), distance: state.calibration.distance},
            room: null
        };
    }

    function placementInput() {
        return {
            mode: element('mount').value,
            points: positioning.points,
            scale: floorPlan ? {points: positioning.reference, distance: element('distance').valueAsNumber} : null,
            room: floorPlan ? null : ['roomWidth', 'roomDepth'].map(id => element(id).valueAsNumber)
        };
    }

    function distinct(points) {
        return points.length === 2 && Math.hypot(points[0][0] - points[1][0], points[0][1] - points[1][1]) >= 0.005;
    }

    function validPlacement(value) {
        return distinct(value.points) && (value.scale
            ? distinct(value.scale.points) && value.scale.distance >= 0.1 && value.scale.distance <= 100
            : value.room.every(dimension => dimension >= 0.5 && dimension <= 50));
    }

    function resetDraft() {
        const zone = zoneByID(selected);
        cells = decode(zone?.mask_hex);
        element('label').value = state.labels[selected] || '';
        element('enabled').checked = zone?.enabled ?? true;
        draftRevision = state.revision;
        gesture = null;
        removal = false;
        history = [];
    }

    function dirty() {
        const zone = zoneByID(selected);
        return encode(cells) !== (zone?.mask_hex || '0'.repeat(80))
            || element('enabled').checked !== (zone?.enabled ?? true)
            || element('label').value.trim() !== (state.labels[selected] || '');
    }

    function render() {
        const locked = !state.scope || contextChanged || state.pending || Boolean(waitingFor);
        const editing = !locked && state.revision !== null && positioning === null && !removal;
        const edited = dirty();
        const zone = zoneByID(selected);
        let hint = labels[state.status] || '';
        if (contextChanged) hint = 'The device or floor plan changed. Reopen this view.';
        else if (!state.scope) hint = 'Select an FP400 with native zone support in the instance configuration.';
        else if (locked) hint = 'Waiting for Zigbee2MQTT…';
        else if (!hint && state.revision === null) hint = 'Read the zones to start editing.';
        else if (!hint && state.media && !floorPlan && !floorPlanLoading) hint = 'The selected floor plan could not be loaded.';
        element('status').textContent = text(hint);
        element('device').textContent = state.device || text('FP400 zone editor');
        element('read').disabled = locked || positioning !== null || edited;
        plan.disabled = !editing && (positioning === null || locked);

        element('zone').replaceChildren(...Array.from({length: 8}, (_, index) => {
            const id = index + 1;
            const name = zoneLabel(id);
            return new Option(zoneByID(id) ? name : name + ' · ' + text('Free'), id);
        }));
        element('zone').value = String(selected);
        element('zone').disabled = !editing || edited;
        element('label').disabled = !editing;
        element('enabled').disabled = !editing;
        element('tool').disabled = !editing;
        element('undo').disabled = !editing || !history.length;
        element('discard').disabled = locked || (!edited && !removal);
        element('write').disabled = !editing || !edited || !cells.size || draftRevision !== state.revision;
        element('remove').disabled = locked || positioning !== null || edited || state.revision === null || !zone;
        element('remove').textContent = text(removal ? 'Confirm removal' : 'Remove zone');
        const saved = savedPlacement();
        element('view').hidden = !saved || Boolean(saved.scale && !floorPlan) || positioning !== null;
        element('view').textContent = text(roomView ? 'Sensor grid' : 'Room view');
        element('view').disabled = locked;
        element('position').disabled = locked || edited || removal || positioning !== null || floorPlanLoading;
        element('placementControls').hidden = positioning === null;
        const onRoom = positioning !== null || roomView && saved && (!saved.scale || floorPlan);
        const mode = positioning ? element('mount').value : saved?.mode;
        element('mapCaption').textContent = onRoom
            ? text(mountingNames[mode]) + ' · ' + text('Native zone grid · 50 cm per cell')
            : text('FP400 ↑ · 8 m × 10 m · 50 cm per cell');
        plan.setAttribute('aria-label', text(positioning
            ? 'Position on the room view. Move with the arrow keys and select with Enter.'
            : 'Zone grid. Use the arrow keys to select a cell and Enter to toggle it.'));
        if (positioning !== null) renderPositioning(locked);
        redraw();
    }

    function renderPositioning(locked) {
        const data = placementInput();
        const reported = state.mounting ?? {};
        const details = [];
        if (reported.mode) details.push(text(mountingNames[reported.mode]));
        if (reported.mode === 'wall' && reported.side && reported.side !== 'wall') details.push(text(mountingNames[reported.side]));
        if (reported.height) {
            details.push(new Intl.NumberFormat(document.documentElement.lang, {
                maximumFractionDigits: 3
            }).format(reported.height / 1000) + ' m');
        }
        element('reportedMounting').textContent = details.length ? text('Reported by sensor') + ' · ' + details.join(' · ') : '';
        element('roomDimensions').hidden = Boolean(floorPlan);
        element('referenceScale').hidden = !floorPlan;
        let hint;
        if (positioning.measuring) hint = positioning.reference.length === 0 ? 'Mark point A.' : 'Mark point B.';
        else if (positioning.points.length === 0) hint = data.mode === 'wall'
            ? 'Mark the sensor on the wall.' : 'Mark the point on the floor directly beneath the sensor.';
        else if (positioning.points.length === 1) hint = data.mode === 'wall'
            ? 'Mark a point in the direction the sensor faces.' : 'Mark a point along the forward axis of the sensor on the plan.';
        else hint = 'Save the sensor position or select a new point to reposition it.';
        element('placementHint').textContent = text(hint);
        element('savePlacement').disabled = locked || positioning.measuring || !validPlacement(data);
        for (const id of ['mount', 'measure', 'distance', 'roomWidth', 'roomDepth', 'cancelPlacement']) {
            element(id).disabled = locked;
        }
    }

    function roomScene() {
        const placement = positioning ? placementInput() : roomView ? savedPlacement() : null;
        if (!placement || (placement.scale && !floorPlan)) return null;
        const picture = placement.scale ? floorPlan : null;
        const dimensions = placement.room?.every(dimension => dimension >= 0.5 && dimension <= 50) ? placement.room : [8, 10];
        const [width, height] = picture ? [picture.width, picture.height] : dimensions;
        const room = fitRoom(canvas.width, canvas.height, width, height);
        const transform = validPlacement(placement) ? roomTransform(placement, room, size) : null;
        return {placement, picture, room, transform};
    }

    function drawRoom(scene, ink) {
        const {picture, room} = scene;
        if (picture) {
            ctx.drawImage(picture, room.left, room.top, room.width, room.height);
        } else {
            ctx.fillStyle = ink;
            ctx.globalAlpha = 0.06;
            ctx.fillRect(room.left, room.top, room.width, room.height);
            ctx.globalAlpha = 1;
            ctx.strokeStyle = ink;
            ctx.lineWidth = 2;
            ctx.strokeRect(room.left, room.top, room.width, room.height);
        }
    }

    function redraw() {
        ctx.clearRect(0, 0, canvas.width, canvas.height);
        const ink = getComputedStyle(document.body).color;
        const scene = roomScene();
        if (scene) drawRoom(scene, ink);
        if (!scene || scene.transform) {
            ctx.save();
            if (scene) {
                const {left, top, width, height} = scene.room;
                ctx.beginPath();
                ctx.rect(left, top, width, height);
                ctx.clip();
                const {sensor, angle, scale} = scene.transform;
                ctx.translate(...sensor);
                ctx.rotate(angle);
                ctx.scale(scale, scale);
                ctx.translate(-canvas.width / 2, -canvas.height);
                ctx.fillStyle = '#147fc0';
                ctx.globalAlpha = 0.12;
                ctx.fillRect(0, 0, canvas.width, canvas.height);
            }
            drawGrid(ink, scene?.transform?.angle ?? 0, scene === null);
            ctx.restore();
        }
        if (scene) drawRoomMarkers(scene);
    }

    function drawGrid(ink, angle, drawSensor) {
        ctx.globalAlpha = 0.26;
        ctx.strokeStyle = ink;
        ctx.lineWidth = 1;
        ctx.beginPath();
        for (let x = 1; x < columns; x++) {
            ctx.moveTo(x * size, 0);
            ctx.lineTo(x * size, canvas.height);
        }
        for (let y = 1; y < rows; y++) {
            ctx.moveTo(0, y * size);
            ctx.lineTo(canvas.width, y * size);
        }
        ctx.stroke();
        ctx.globalAlpha = 1;

        for (const zone of state.zones ?? []) {
            if (zone.zone_id !== selected) drawZone(decode(zone.mask_hex), '#8572bd', 0.23, zoneLabel(zone.zone_id), zone.enabled, angle);
        }
        drawZone(gesture?.preview ?? cells, '#147fc0', 0.44, element('label').value.trim() || zoneLabel(selected), element('enabled').checked, angle);
        if (keyboardCell && plan === document.activeElement) {
            ctx.strokeStyle = ink;
            ctx.lineWidth = 3;
            ctx.strokeRect(keyboardCell.x * size + 2, keyboardCell.y * size + 2, size - 4, size - 4);
        }
        if (drawSensor) {
            ctx.fillStyle = '#147fc0';
            ctx.beginPath();
            ctx.arc(canvas.width / 2, canvas.height - 4, 6, 0, 2 * Math.PI);
            ctx.fill();
        }
    }

    function drawRoomMarkers({room, placement}) {
        const point = ([x, y]) => [room.left + x * room.width, room.top + y * room.height];
        const [sensor, direction] = placement.points.map(point);
        if (sensor && direction) {
            ctx.strokeStyle = '#075d94';
            ctx.lineWidth = 2;
            ctx.beginPath();
            ctx.moveTo(...sensor);
            ctx.lineTo(...direction);
            ctx.stroke();
        }
        ctx.fillStyle = '#075d94';
        ctx.strokeStyle = '#ffffff';
        ctx.lineWidth = 2;
        ctx.font = 'bold 18px system-ui';
        function marker([x, y], name, square = false) {
            ctx.beginPath();
            if (square) ctx.rect(x - 5, y - 5, 10, 10);
            else ctx.arc(x, y, 5, 0, 2 * Math.PI);
            ctx.fill();
            ctx.stroke();
            const labelX = x + ctx.measureText(name).width > canvas.width - 14 ? x - ctx.measureText(name).width - 8 : x + 8;
            ctx.strokeText(name, labelX, Math.max(14, y - 7));
            ctx.fillText(name, labelX, Math.max(14, y - 7));
        }
        if (sensor) marker(sensor, 'FP400', placement.mode === 'wall');
        if (direction) marker(direction, text('Direction'));
        if (positioning && placement.scale) {
            placement.scale.points.forEach((value, index) => marker(point(value), index === 0 ? 'A' : 'B'));
        }
        if (positioning && positionCursor && document.activeElement === plan) marker(point(positionCursor), '');
    }

    function drawZone(zone, color, alpha, name, enabled, angle) {
        if (!zone.size) return;
        ctx.fillStyle = color;
        ctx.strokeStyle = color;
        ctx.globalAlpha = enabled ? alpha : alpha / 2;
        for (const cell of zone) {
            ctx.fillRect(cell % columns * size, Math.floor(cell / columns) * size, size, size);
        }
        ctx.globalAlpha = 1;
        ctx.setLineDash(enabled ? [] : [5, 4]);
        ctx.lineWidth = 2;
        ctx.beginPath();
        for (const cell of zone) {
            const column = cell % columns;
            const x = column * size;
            const y = Math.floor(cell / columns) * size;
            if (!zone.has(cell - columns)) { ctx.moveTo(x, y); ctx.lineTo(x + size, y); }
            if (!zone.has(cell + columns)) { ctx.moveTo(x, y + size); ctx.lineTo(x + size, y + size); }
            if (column === 0 || !zone.has(cell - 1)) { ctx.moveTo(x, y); ctx.lineTo(x, y + size); }
            if (column === columns - 1 || !zone.has(cell + 1)) { ctx.moveTo(x + size, y); ctx.lineTo(x + size, y + size); }
        }
        ctx.stroke();
        ctx.setLineDash([]);
        const first = Math.min(...zone);
        const x = first % columns * size + 4;
        const y = Math.floor(first / columns) * size + 19;
        ctx.save();
        ctx.translate(x, y);
        ctx.rotate(-angle);
        ctx.font = '500 16px system-ui';
        ctx.strokeStyle = '#152534';
        ctx.fillStyle = '#ffffff';
        ctx.lineWidth = 3;
        ctx.strokeText(name, 0, 0, canvas.width - x - 5);
        ctx.fillText(name, 0, 0, canvas.width - x - 5);
        ctx.restore();
    }

    function canvasPoint(event) {
        const rect = canvas.getBoundingClientRect();
        return [(event.clientX - rect.left) * canvas.width / rect.width,
            (event.clientY - rect.top) * canvas.height / rect.height];
    }

    function gridPoint(event, clamp = false) {
        let screenPoint = canvasPoint(event);
        const scene = roomScene();
        if (scene) {
            const {left, top, width, height} = scene.room;
            const [px, py] = screenPoint;
            if (!clamp && (px < left || px >= left + width || py < top || py >= top + height)) return null;
            screenPoint = [Math.max(left, Math.min(left + width, px)), Math.max(top, Math.min(top + height, py))];
        }
        const [x, y] = scene?.transform ? scene.transform.toGrid(...screenPoint) : screenPoint;
        if (!clamp && (x < 0 || y < 0 || x >= canvas.width || y >= canvas.height)) return null;
        return {
            x: Math.max(0, Math.min(columns - 1, Math.floor(x / size))),
            y: Math.max(0, Math.min(rows - 1, Math.floor(y / size)))
        };
    }

    function pickPlacementPoint(point) {
        if (positioning.measuring) {
            positioning.reference.push(point);
            if (positioning.reference.length === 2) {
                if (distinct(positioning.reference)) positioning.measuring = false;
                else positioning.reference.pop();
            }
        } else if (positioning.points.length === 2) {
            positioning.points = [point];
        } else {
            positioning.points.push(point);
            if (positioning.points.length === 2 && !distinct(positioning.points)) positioning.points.pop();
        }
        render();
    }

    function editCells(next) {
        if (encode(next) !== encode(cells)) {
            history.push(cells);
            cells = next;
        }
        render();
    }

    function updateGesture(end) {
        const {start, previous, tool, erase, cellInRoom} = gesture;
        const changes = cellsBetween(tool === 'rectangle' ? start : previous, end, tool);
        if (tool === 'rectangle') gesture.preview = new Set(cells);
        for (const index of changes) {
            if (cellInRoom && !cellInRoom({x: index % columns, y: Math.floor(index / columns)})) continue;
            if (erase) gesture.preview.delete(index);
            else gesture.preview.add(index);
        }
        gesture.previous = end;
        redraw();
    }

    plan.addEventListener('pointerdown', event => {
        if (!event.isPrimary || event.button !== 0 || plan.disabled) return;
        if (positioning !== null) {
            const [px, py] = canvasPoint(event);
            const {room: fit} = roomScene();
            const x = (px - fit.left) / fit.width;
            const y = (py - fit.top) / fit.height;
            if (x >= 0 && x <= 1 && y >= 0 && y <= 1) pickPlacementPoint([x, y]);
            return;
        }
        const start = gridPoint(event);
        if (start === null) return;
        const tool = element('tool').value;
        gesture = {start, previous: start, tool, preview: new Set(cells), cellInRoom: roomScene()?.transform?.cellInRoom,
            erase: cells.has(start.y * columns + start.x)};
        keyboardCell = null;
        plan.setPointerCapture(event.pointerId);
        updateGesture(start);
    });
    plan.addEventListener('pointermove', event => {
        if (gesture && event.isPrimary) updateGesture(gridPoint(event, true));
    });
    plan.addEventListener('pointerup', event => {
        if (!gesture || !event.isPrimary) return;
        updateGesture(gridPoint(event, true));
        const next = gesture.preview;
        gesture = null;
        editCells(next);
    });
    for (const event of ['pointercancel', 'lostpointercapture']) {
        plan.addEventListener(event, () => {
            if (!gesture) return;
            gesture = null;
            redraw();
        });
    }

    function firstKeyboardCell(cellInRoom) {
        const anchor = keyboardCell ?? {x: 7, y: rows - 1};
        if (!cellInRoom || cellInRoom(anchor)) return anchor;
        for (let index = columns * rows - 1; index >= 0; index--) {
            const cell = {x: index % columns, y: Math.floor(index / columns)};
            if (cellInRoom(cell)) return cell;
        }
        return null;
    }

    plan.addEventListener('keydown', event => {
        const move = {ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1]}[event.key];
        if (!move) return;
        event.preventDefault();
        if (positioning !== null) {
            const [x, y] = positionCursor ?? [0.5, 0.5];
            positionCursor = [x + move[0] / 100, y + move[1] / 100].map(value => Math.max(0, Math.min(1, value)));
            redraw();
            return;
        }
        const cellInRoom = roomScene()?.transform?.cellInRoom;
        const point = firstKeyboardCell(cellInRoom);
        if (!point) return;
        const next = {x: Math.max(0, Math.min(columns - 1, point.x + move[0])),
            y: Math.max(0, Math.min(rows - 1, point.y + move[1]))};
        keyboardCell = !cellInRoom || cellInRoom(next) ? next : point;
        redraw();
    });
    plan.addEventListener('click', event => {
        if (event.detail !== 0) return;
        if (positioning !== null) {
            pickPlacementPoint(positionCursor ?? [0.5, 0.5]);
            return;
        }
        keyboardCell = firstKeyboardCell(roomScene()?.transform?.cellInRoom);
        if (!keyboardCell) return;
        const index = keyboardCell.y * columns + keyboardCell.x;
        const next = new Set(cells);
        if (next.has(index)) next.delete(index);
        else next.add(index);
        editCells(next);
    });
    plan.addEventListener('blur', redraw);

    function send(action, value) {
        if (typeof requestAction !== 'function') {
            state.status = 'unavailable';
            render();
            return;
        }
        waitingFor = action;
        window.clearTimeout(responseTimer);
        responseTimer = window.setTimeout(() => {
            waitingFor = '';
            state.status = 'unavailable';
            render();
        }, 20000);
        try {
            requestAction(action, JSON.stringify({scope: state.scope, ...value}));
        } catch {
            window.clearTimeout(responseTimer);
            waitingFor = '';
            state.status = 'unavailable';
        }
        render();
    }

    window.handleMessage = data => {
        if (Array.isArray(data) && data.length === 1) data = data[0];
        if (typeof data === 'string') {
            try { data = JSON.parse(data); } catch { return; }
        }
        if (!data || typeof data.scope !== 'string') return;
        if (data.scope !== initial.scope || data.media !== initial.media) {
            contextChanged = true;
            render();
            return;
        }

        const hadDraft = dirty();
        if (data.pending) {
            waitingFor = '';
        } else if (data.status || waitingFor === 'GetZoneEditorState') {
            waitingFor = '';
            window.clearTimeout(responseTimer);
        }
        state = data;
        if (!hadDraft || data.status === 'reported' || data.status === 'unchanged') resetDraft();
        if (data.status === 'positioned') {
            positioning = null;
            roomView = true;
        }
        if (data.status) removal = false;
        render();
    };

    element('zone').addEventListener('change', event => {
        selected = Number(event.target.value);
        resetDraft();
        render();
    });
    element('label').addEventListener('input', render);
    element('enabled').addEventListener('change', render);
    element('undo').addEventListener('click', () => {
        if (history.length) cells = history.pop();
        render();
    });
    element('discard').addEventListener('click', () => {
        resetDraft();
        render();
    });
    element('read').addEventListener('click', () => send('ReadNativeZones', {}));
    element('write').addEventListener('click', () => send('WriteNativeZone', {
        revision: draftRevision, zone_id: selected, mask_hex: encode(cells),
        enabled: element('enabled').checked, label: element('label').value.trim()
    }));
    element('remove').addEventListener('click', () => {
        if (removal) send('RemoveNativeZone', {revision: draftRevision, zone_id: selected});
        else { removal = true; render(); }
    });
    element('view').addEventListener('click', () => {
        roomView = !roomView;
        render();
    });
    element('position').addEventListener('click', () => {
        const previous = savedPlacement();
        const sameSurface = previous && Boolean(floorPlan) === Boolean(previous.scale);
        positioning = {
            points: sameSurface ? previous.points.slice() : [],
            reference: sameSurface ? previous.scale?.points.slice() ?? [] : [],
            measuring: Boolean(floorPlan) && (!sameSurface || !previous.scale)
        };
        positionCursor = null;
        element('mount').value = previous?.mode || state.mounting?.mode || 'wall';
        element('distance').value = previous?.scale?.distance ?? 2;
        element('roomWidth').value = previous?.room?.[0] ?? 8;
        element('roomDepth').value = previous?.room?.[1] ?? 10;
        render();
    });
    element('measure').addEventListener('click', () => {
        positioning.reference = [];
        positioning.measuring = true;
        render();
    });
    for (const id of ['mount', 'distance', 'roomWidth', 'roomDepth']) element(id).addEventListener('input', render);
    element('savePlacement').addEventListener('click', () => send('SaveSensorPlacement', {media: state.media, ...placementInput()}));
    element('cancelPlacement').addEventListener('click', () => {
        positioning = null;
        render();
    });

    if (initial.floorPlan) {
        const image = new Image();
        image.addEventListener('load', () => {
            floorPlan = image;
            floorPlanLoading = false;
            render();
        });
        image.addEventListener('error', () => {
            floorPlanLoading = false;
            render();
        });
        image.src = initial.floorPlan;
    }
    resetDraft();
    render();
    // A tile opened during a write resumes observing the operation without publishing another command.
    if (state.pending) send('GetZoneEditorState', {});
})();
