(() => {
    'use strict';

    const element = id => document.getElementById(id);
    const text = value => typeof translate === 'function' ? translate(value) : value;
    const plan = element('plan');
    const canvas = plan.querySelector('canvas');
    const ctx = canvas.getContext('2d');
    const {columns, rows, encode, decode, cellsBetween, planTransform} = FP400Grid;
    const size = canvas.width / columns;
    const initial = JSON.parse(element('initialState').textContent);
    const labels = {
        busy: 'Another zone command is in progress.',
        calibrated: 'Floor plan calibration saved.',
        invalid: 'The zone or command is invalid.',
        invalid_calibration: 'Choose distinct reference points and a valid distance.',
        offline: 'The MQTT connection is offline.',
        refresh: 'The zones changed. Read the zones again.',
        reported: 'Zone state reported by Zigbee2MQTT.',
        send_failed: 'The MQTT command could not be sent.',
        unavailable: 'The configured FP400 is unavailable.',
        unconfirmed: 'No matching zone state was reported. Read the zones again before editing.',
        unchanged: 'The zone already matches the reported state.'
    };
    const questions = ['Mark point A.', 'Mark point B.', 'Mark the sensor position.', 'Mark a point straight ahead of the sensor.'];
    let state = initial;
    let floorPlan = null;
    let selected = 1;
    let cells = new Set();
    let history = [];
    let draftRevision = null;
    let gesture = null;
    let keyboardCell = null;
    let calibration = null;
    let removal = false;
    let waitingFor = '';
    let responseTimer = 0;
    let contextChanged = false;

    for (const control of document.querySelectorAll('[data-label]')) {
        control.textContent = text(control.dataset.label);
    }
    plan.setAttribute('aria-label', text('Zone grid. Use the arrow keys to select a cell and Enter to toggle it.'));

    const zoneByID = id => state.zones?.find(zone => zone.zone_id === id);
    const zoneLabel = id => state.labels[id] || text('Zone') + ' ' + id;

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
        const editing = !locked && state.revision !== null && calibration === null && !removal;
        const edited = dirty();
        const zone = zoneByID(selected);
        let hint = labels[state.status] || '';
        if (contextChanged) hint = 'The device or floor plan changed. Reopen this view.';
        else if (!state.scope) hint = 'Select an FP400 with native zone support in the instance configuration.';
        else if (locked) hint = 'Waiting for Zigbee2MQTT…';
        else if (!hint && state.revision === null) hint = 'Read the zones to start editing.';
        else if (!hint && state.media && !initial.floorPlan) hint = 'The selected floor plan could not be loaded.';
        element('status').textContent = text(hint);
        element('device').textContent = state.device || text('FP400 zone editor');
        element('read').disabled = locked || calibration !== null || edited;
        plan.disabled = !editing && (calibration === null || locked);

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
        element('remove').disabled = locked || calibration !== null || edited || state.revision === null || !zone;
        element('remove').textContent = text(removal ? 'Confirm removal' : 'Remove zone');
        element('calibrate').hidden = !floorPlan;
        element('calibrate').disabled = locked || edited || removal || calibration !== null;
        element('calibrationControls').hidden = calibration === null;
        if (calibration !== null) {
            element('calibrationHint').textContent = text(questions[calibration.length] || 'Enter the measured distance and save.');
            element('saveCalibration').disabled = locked || calibration.length !== 4 || !element('distance').checkValidity();
            element('distance').disabled = locked;
            element('cancelCalibration').disabled = locked;
        }
        redraw();
    }

    function fittedPlan() {
        const scale = Math.min(canvas.width / floorPlan.width, canvas.height / floorPlan.height);
        const width = floorPlan.width * scale;
        const height = floorPlan.height * scale;
        const left = (canvas.width - width) / 2;
        const top = (canvas.height - height) / 2;
        return {left, top, width, height};
    }

    function redraw() {
        ctx.clearRect(0, 0, canvas.width, canvas.height);
        const ink = getComputedStyle(document.body).color;
        if (calibration !== null && floorPlan) {
            const fit = fittedPlan();
            ctx.drawImage(floorPlan, fit.left, fit.top, fit.width, fit.height);
            ctx.fillStyle = '#075d94';
            ctx.strokeStyle = '#ffffff';
            ctx.lineWidth = 2;
            ctx.font = 'bold 18px system-ui';
            calibration.forEach(([x, y], i) => {
                const px = fit.left + x * fit.width;
                const py = fit.top + y * fit.height;
                ctx.beginPath();
                ctx.arc(px, py, 5, 0, 2 * Math.PI);
                ctx.fill();
                ctx.stroke();
                const marker = ['A', 'B', 'FP400', '↑'][i];
                ctx.strokeText(marker, px + 8, py - 5);
                ctx.fillText(marker, px + 8, py - 5);
            });
            return;
        }
        if (floorPlan && state.calibration) {
            const {scale, angle, sensor} = planTransform(state.calibration, floorPlan.width, floorPlan.height, size);
            ctx.save();
            ctx.globalAlpha = 0.62;
            ctx.translate(canvas.width / 2, canvas.height);
            ctx.rotate(angle);
            ctx.scale(scale, scale);
            ctx.drawImage(floorPlan, -sensor[0], -sensor[1]);
            ctx.restore();
        }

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
            if (zone.zone_id !== selected) drawZone(decode(zone.mask_hex), '#8572bd', 0.23, zoneLabel(zone.zone_id), zone.enabled);
        }
        drawZone(gesture?.preview ?? cells, '#147fc0', 0.44, element('label').value.trim() || zoneLabel(selected), element('enabled').checked);
        if (keyboardCell && plan === document.activeElement) {
            ctx.strokeStyle = ink;
            ctx.lineWidth = 3;
            ctx.strokeRect(keyboardCell.x * size + 2, keyboardCell.y * size + 2, size - 4, size - 4);
        }
        ctx.fillStyle = '#147fc0';
        ctx.beginPath();
        ctx.arc(canvas.width / 2, canvas.height - 4, 6, 0, 2 * Math.PI);
        ctx.fill();
    }

    function drawZone(zone, color, alpha, name, enabled) {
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
        ctx.font = '500 16px system-ui';
        ctx.strokeStyle = '#152534';
        ctx.fillStyle = '#ffffff';
        ctx.lineWidth = 3;
        ctx.strokeText(name, x, y, canvas.width - x - 5);
        ctx.fillText(name, x, y, canvas.width - x - 5);
    }

    function canvasPoint(event) {
        const rect = canvas.getBoundingClientRect();
        return [(event.clientX - rect.left) * canvas.width / rect.width,
            (event.clientY - rect.top) * canvas.height / rect.height];
    }

    function gridPoint(event) {
        const [x, y] = canvasPoint(event);
        return {
            x: Math.max(0, Math.min(columns - 1, Math.floor(x / size))),
            y: Math.max(0, Math.min(rows - 1, Math.floor(y / size)))
        };
    }

    function editCells(next) {
        if (encode(next) !== encode(cells)) {
            history.push(cells);
            cells = next;
        }
        render();
    }

    function updateGesture(end) {
        const {start, previous, tool, erase} = gesture;
        const changes = cellsBetween(tool === 'rectangle' ? start : previous, end, tool);
        if (tool === 'rectangle') gesture.preview = new Set(cells);
        for (const index of changes) {
            if (erase) gesture.preview.delete(index);
            else gesture.preview.add(index);
        }
        gesture.previous = end;
        redraw();
    }

    plan.addEventListener('pointerdown', event => {
        if (!event.isPrimary || event.button !== 0 || plan.disabled) return;
        if (calibration !== null) {
            if (calibration.length >= 4 || !floorPlan) return;
            const [px, py] = canvasPoint(event);
            const fit = fittedPlan();
            const x = (px - fit.left) / fit.width;
            const y = (py - fit.top) / fit.height;
            if (x >= 0 && x <= 1 && y >= 0 && y <= 1) calibration.push([x, y]);
            render();
            return;
        }
        const start = gridPoint(event);
        const tool = element('tool').value;
        gesture = {start, previous: start, tool, preview: new Set(cells),
            erase: cells.has(start.y * columns + start.x)};
        keyboardCell = null;
        plan.setPointerCapture(event.pointerId);
        updateGesture(start);
    });
    plan.addEventListener('pointermove', event => {
        if (gesture && event.isPrimary) updateGesture(gridPoint(event));
    });
    plan.addEventListener('pointerup', event => {
        if (!gesture || !event.isPrimary) return;
        updateGesture(gridPoint(event));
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
    plan.addEventListener('keydown', event => {
        if (calibration !== null) return;
        const move = {ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1]}[event.key];
        if (!move) return;
        event.preventDefault();
        const point = keyboardCell ?? {x: 7, y: 19};
        keyboardCell = {x: Math.max(0, Math.min(columns - 1, point.x + move[0])),
            y: Math.max(0, Math.min(rows - 1, point.y + move[1]))};
        redraw();
    });
    plan.addEventListener('click', event => {
        if (event.detail !== 0 || calibration !== null) return;
        keyboardCell ??= {x: 7, y: 19};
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
        if (data.status === 'calibrated') calibration = null;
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
    element('calibrate').addEventListener('click', () => {
        calibration = [];
        element('distance').value = state.calibration?.distance ?? 2;
        render();
    });
    element('distance').addEventListener('input', render);
    element('saveCalibration').addEventListener('click', () => send('SaveFloorPlanCalibration', {
        media: state.media, points: calibration, distance: Number(element('distance').value)
    }));
    element('cancelCalibration').addEventListener('click', () => {
        calibration = null;
        render();
    });

    if (initial.floorPlan) {
        const image = new Image();
        image.addEventListener('load', () => { floorPlan = image; render(); });
        image.src = initial.floorPlan;
    }
    resetDraft();
    render();
    // A tile opened during a write resumes observing the operation without publishing another command.
    if (state.pending) send('GetZoneEditorState', {});
})();
