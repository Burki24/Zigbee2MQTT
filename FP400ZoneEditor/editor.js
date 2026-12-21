(() => {
    'use strict';

    const element = id => document.getElementById(id);
    const text = value => typeof translate === 'function' ? translate(value) : value;
    const plan = element('plan');
    const surface = element('planSurface');
    const status = element('status');
    const removalDialog = element('softwareRemoval');
    const backupDialog = element('backupDialog');
    const backupMessages = {
        start: 'The editor reads the zones directly from the FP400. Review them before saving.',
        draft: 'Save or discard your draft before creating a backup.',
        reading: 'Reading zones directly from the FP400…',
        backup_ready: 'Check the zones and names before saving.',
        backup_empty: 'The FP400 reported no zones.',
        saving: 'Saving and verifying the backup…',
        backup_saved: 'Backup saved and verified.',
        backup_failed: 'Could not save or verify the backup. Check the storage location and try again.',
        backup_expired: 'The preview is no longer valid. Read the zones again.',
        invalid_comment: 'Enter a single line of up to 200 characters.',
        invalid_zones: 'The FP400 returned an invalid zone list.',
        read_failed: 'Direct read failed. Check the sensor and Symcon Extension 6.14 or later.',
        save_unknown: 'No save confirmation received. Check the backup directory before trying again.'
    };
    let backup = null;
    let backupStatus = '';
    const zoneCaption = element('zoneCaption');
    const canvas = plan.querySelector('canvas');
    const ctx = canvas.getContext('2d');
    const {columns, rows, encode, decode, cellsBetween, fitRoom, roomTransform, snapDirection, rectangleBetween} = FP400Grid;
    const size = canvas.width / columns;
    const initial = JSON.parse(element('initialState').textContent);
    const areaDialog = element('areaDialog');
    const areaLayers = [
        {key: 'entry_exit_mask_hex', color: '#08785a', mark: '↔', hint: 'People are detected and released faster in marked cells.'},
        {key: 'interference_mask_hex', color: '#a65209', mark: '●', hint: 'Movement in marked cells is ignored.'},
        {key: 'edge_mask_hex', color: '#a52953', mark: '×', hint: 'Marked cells are excluded from detection. Mark the outside of the monitored area.'}
    ];
    const overlapStyles = [
        {key: 'edge_mask_hex', legend: 'edgeOverlap', color: '#a52953', descending: false},
        {key: 'interference_mask_hex', legend: 'interferenceOverlap', color: '#d56400', descending: true}
    ];
    let areaIndex = 0;
    let areaSyncRequired = false;
    const statusMessages = {
        overview: 'Device zones and masks from the last combined sensor reading. Read-only view.',
        read_overview: 'Read zones and areas together to see the overview.',
        software_overview: 'Area masks from the last sensor reading. Read-only view.',
        read_software_overview: 'Read the masks to see the software zone overview.',
        read_areas: 'Read the masks before editing.',
        areas_loaded: 'All three masks were read directly from the sensor.',
        area_saved: 'Mask saved and verified.',
        invalid_areas: 'Could not read all masks. Check Symcon Extension 6.19 or later.',
        area_changed: 'Masks changed. Discard any draft and read the masks again.',
        area_unconfirmed: 'No confirmation. Discard any draft and read the masks again.',
        busy: 'Another zone command is in progress.',
        checking_references: 'Checking references in Symcon…',
        context_changed: 'The device or floor plan changed. Reopen this view.',
        floor_plan_unavailable: 'The selected floor plan could not be loaded.',
        invalid: 'The zone or command is invalid.',
        invalid_placement: 'Check the room dimensions or scale and choose distinct positioning points.',
        offline: 'The MQTT connection is offline.',
        positioned: 'Sensor position saved.',
        read_first: 'Read the zones to start editing.',
        reference_check_failed: 'The reference check could not be completed. Try again.',
        refresh: 'The zones changed. Read the zones again.',
        reported: 'Zone state reported by Zigbee2MQTT.',
        select_device: 'Select an FP400 with zone support in the instance configuration.',
        software_bridge_required: 'Connect the device and its Zigbee2MQTT Bridge to the same MQTT gateway and base topic to save software zones.',
        software_position: 'Position the sensor to draw software zones on the room view.',
        send_failed: 'The MQTT command could not be sent.',
        unavailable: 'The configured FP400 is unavailable.',
        unconfirmed: 'No matching zone state was reported. Read the zones again before editing.',
        unchanged: 'The zone already matches the reported state.',
        waiting: 'Waiting for Zigbee2MQTT…'
    };
    const mountingNames = {wall: 'Wall mounting', ceiling: 'Ceiling mounting', left_corner: 'Left corner', right_corner: 'Right corner'};
    let state = initial;
    let zoneMode = !initial.native && initial.software ? 'software' : 'native';
    let viewMode = 'edit';
    const softwareOverview = () => viewMode === 'softwareOverview';
    const overviewMode = () => viewMode === 'overview' || softwareOverview();
    const overviewTitle = () => softwareOverview() ? 'Software zones + areas' : 'Zones + areas';
    const overviewDeviceZones = () => softwareOverview() ? [] : state.zones;
    const softwareMode = () => !overviewMode() && zoneMode === 'software';
    const areaMode = () => !overviewMode() && zoneMode === 'areas';
    const overviewColors = ['#155fab', '#643e9c', '#007184', '#904b26', '#574980', '#24537a', '#8e346c', '#31643d'];
    const softwareColor = '#006561';
    const hiddenLayers = new Set();
    let softwareReadFailed = false;
    const validMasks = masks => masks && Object.keys(masks).length === areaLayers.length
        && areaLayers.every(({key}) => typeof masks[key] === 'string' && /^[a-f0-9]{80}$/.test(masks[key]));
    const validAreaState = data => data.areaSupported && typeof data.areaRevision === 'string' && data.areaRevision.length > 0 && validMasks(data.areas);
    const areaReady = () => !areaSyncRequired && validAreaState(state);
    const zoneState = () => softwareMode() ? state.software ?? {} : areaMode()
        ? {revision: areaReady() ? state.areaRevision : null} : state;
    const overviewReady = () => !contextChanged && areaReady() && (softwareOverview() ? Boolean(state.software)
        : !nativeSyncRequired && state.overviewReady && Array.isArray(state.zones) && Boolean(state.revision));
    const activeMask = () => state.areas?.[areaLayers[areaIndex].key];
    const coordinateFields = ['x_min', 'x_max', 'y_min', 'y_max'];
    const validRectangle = rectangle => rectangle && coordinateFields.every(key => Number.isFinite(rectangle[key]))
        && rectangle.x_min < rectangle.x_max && rectangle.y_min < rectangle.y_max;
    let rectangle = null;
    let floorPlan = null;
    let floorPlanLoading = Boolean(initial.floorPlan);
    let selected = 1;
    let cells = new Set();
    let history = [];
    let draftRevision = null;
    let gesture = null;
    let keyboardCell = null;
    let positioning = null;
    let positionDrag = null;
    let positionCursor = null;
    let roomView = Boolean(savedPlacement());
    let removal = false;
    let softwareRemoval = null;
    let waitingFor = '';
    let responseTimer = 0;
    let nativeSyncRequired = false;
    let contextChanged = false;

    for (const control of document.querySelectorAll('[data-label]')) {
        control.textContent = text(control.dataset.label);
    }
    document.documentElement.lang = initial.language || 'en';
    // Overlap the possible messages in one grid cell to reserve the tallest localized layout at any width.
    for (const message of Object.values(statusMessages)) {
        const probe = document.createElement('span');
        probe.setAttribute('aria-hidden', 'true');
        probe.textContent = text(message);
        status.parentElement.append(probe);
    }

    const zoneByID = id => zoneState().zones?.find(zone => zone.zone_id === id);
    const defaultZoneLabel = id => text('Zone') + ' ' + id;
    const zoneLabel = id => (!softwareMode() && state.labels[id]) || defaultZoneLabel(id);
    const zoneRows = [];
    function makeZoneRow(id) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'zone-row';
        const name = document.createElement('span');
        name.className = 'zone-name';
        const status = document.createElement('span');
        status.className = 'zone-state';
        button.append(name, status);
        button.addEventListener('click', () => {
            if (id === selected) return;
            selected = id;
            resetDraft();
            render();
        });
        return {id, button, name, status};
    }

    function setZoneRows(count) {
        while (zoneRows.length > count) zoneRows.pop().button.remove();
        while (zoneRows.length < count) {
            const row = makeZoneRow(zoneRows.length + 1);
            zoneRows.push(row);
            element('zones').append(row.button);
        }
    }

    function setRectangle(value) {
        rectangle = value;
        for (const field of coordinateFields) {
            element(field).value = Number.isFinite(value?.[field]) ? value[field] : '';
        }
    }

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
        cells = decode(areaMode() ? activeMask() : zone?.mask_hex);
        setRectangle(zone?.rectangle ?? null);
        element('label').value = state.labels[selected] || '';
        element('label').placeholder = defaultZoneLabel(selected);
        element('enabled').checked = zone?.enabled ?? true;
        draftRevision = zoneState().revision ?? null;
        gesture = null;
        removal = false;
        history = [];
    }

    function dirty() {
        if (overviewMode()) return false;
        const zone = zoneByID(selected);
        if (areaMode()) return encode(cells) !== encode(decode(activeMask()));
        if (softwareMode()) return JSON.stringify(rectangle) !== JSON.stringify(zone?.rectangle ?? null);
        return encode(cells) !== (zone?.mask_hex || '0'.repeat(80))
            || element('enabled').checked !== (zone?.enabled ?? true)
            || element('label').value.trim() !== (state.labels[selected] || '');
    }

    function renderZones(disabled) {
        const known = Boolean(zoneState().revision) && (softwareMode() || !nativeSyncRequired);
        const softwareCount = zoneState().zones?.length ?? 0;
        setZoneRows(softwareMode() ? softwareCount + 1 : 8);
        const states = {active: 'Active', inactive: 'Inactive', free: 'Free', unknown: 'Unknown'};
        let occupied = 0;
        for (const {id, button, name, status} of zoneRows) {
            const zone = zoneByID(id);
            if (zone) occupied++;
            const availability = zone ? (zone.enabled ? 'active' : 'inactive') : (known ? 'free' : 'unknown');
            const caption = zoneLabel(id);
            name.textContent = caption;
            name.title = caption;
            status.textContent = text(softwareMode() && zone
                ? (zone.occupancy === true ? 'Occupied' : zone.occupancy === false ? 'Clear' : 'Unknown')
                : states[availability]);
            button.dataset.state = availability;
            button.disabled = disabled;
            button.setAttribute('aria-pressed', String(id === selected));
        }
        const count = element('zoneCount');
        count.hidden = !known;
        count.textContent = softwareMode() ? text('{count} configured').replace('{count}', occupied)
            : text('{count} of {total} occupied').replace('{count}', occupied).replace('{total}', zoneRows.length);
        const title = !known || zoneByID(selected) ? text('Edit zone') : text('Set up {zone}')
            .replace('{zone}', defaultZoneLabel(selected));
        element('zoneHeading').textContent = title;
    }

    function renderAreas(editing, edited) {
        const layer = areaLayers[areaIndex];
        element('areaHint').textContent = text(layer.hint);
        element('zoneHeading').textContent = text(fp400AreaLabel(layer.key));
        element('clearArea').disabled = !editing || !cells.size;
        element('areaOverlay').disabled = !areaReady();
        areaLayers.forEach(({key, color, mark}, i) => {
            const row = element('area' + i);
            const count = i === areaIndex ? cells.size : decode(state.areas?.[key]).size;
            row.textContent = text(fp400AreaLabel(key)) + (areaReady() ? ' · ' + text('{count} cells').replace('{count}', count) : '');
            row.style.setProperty('--area-color', color);
            row.dataset.mark = mark;
            row.setAttribute('aria-pressed', String(i === areaIndex));
            row.disabled = !editing || edited;
        });
        if (areaDialog.open && element('write').disabled) areaDialog.close();
    }

    function overviewSoftwareZones() {
        const data = state.software;
        if (softwareReadFailed || typeof data?.revision !== 'string' || !data.revision || !Array.isArray(data.zones)) return null;
        return data.zones.every((zone, i) => zone?.zone_id === i + 1 && validRectangle(zone.rectangle)) ? data.zones : null;
    }

    function renderOverview(locked) {
        const ready = overviewReady();
        element('overviewHeading').textContent = text(overviewTitle());
        element('overviewHint').textContent = text(softwareOverview() ? 'Crosses mark excluded cells.'
            : 'Dashed lines indicate inactive zones. Crosses mark excluded cells.');
        const software = overviewSoftwareZones();
        element('overviewSoftware').hidden = !ready || !state.software;
        element('readSoftware').disabled = locked || !ready || !state.software;
        const invalid = softwareReadFailed || (!software && (state.software?.zones != null || state.software?.revision != null));
        element('overviewSoftwareStatus').textContent = text(invalid ? 'Reading software zones failed. Try again.'
            : !software ? 'Read software zones separately from Zigbee2MQTT.'
            : software.length ? 'Software zones from the last Zigbee2MQTT reading.' : 'No software zones configured in Zigbee2MQTT.');
        for (const {legend} of overlapStyles) element(legend).hidden = true;
        const layers = [];
        function add(id, mark, color, label, count) {
            const row = document.createElement('button');
            row.type = 'button';
            row.className = 'area-row';
            row.dataset.mark = mark;
            row.style.setProperty('--area-color', color);
            row.textContent = count === undefined ? label
                : label + ' · ' + (count === 1 ? text('1 cell') : text('{count} cells').replace('{count}', count));
            row.setAttribute('aria-pressed', String(!hiddenLayers.has(id)));
            row.addEventListener('click', () => {
                if (hiddenLayers.has(id)) hiddenLayers.delete(id);
                else hiddenLayers.add(id);
                row.setAttribute('aria-pressed', String(!hiddenLayers.has(id)));
                redraw();
            });
            layers.push(row);
        }
        if (ready) {
            for (const {zone_id: id, mask_hex, enabled} of overviewDeviceZones()) {
                const name = zoneLabel(id) + (enabled ? '' : ' · ' + text('Inactive'));
                add(id, String(id), overviewColors[id - 1], name, decode(mask_hex).size);
            }
            for (const {zone_id: id} of software ?? []) {
                add('S' + id, 'S' + id, softwareColor, text('Software zone {id}').replace('{id}', id));
            }
            for (const {key, color, mark} of areaLayers) {
                add(key, mark, color, text(fp400AreaLabel(key)), decode(state.areas[key]).size);
            }
        }
        element('overviewLayers').replaceChildren(...layers);
        element('overviewHint').hidden = !ready;
    }

    function render() {
        const locked = !state.scope || contextChanged || state.pending || Boolean(waitingFor);
        const software = softwareMode();
        const area = areaMode();
        const overview = overviewMode();
        const needsNativeRead = !software && !area && !overview && nativeSyncRequired;
        const revision = needsNativeRead ? null : zoneState().revision ?? null;
        const staleArea = area && draftRevision !== revision;
        const editing = !overview && !locked && revision !== null && !staleArea && positioning === null && !removal;
        const zone = zoneByID(selected);
        const hasCells = cells.size > 0;
        const enabled = element('enabled');
        if (!software && !zone && !hasCells) enabled.checked = true;
        const edited = dirty();
        const saved = savedPlacement();
        const hasRoom = saved && (!saved.scale || floorPlan);
        let message = !state.statusMode || state.statusMode === zoneMode ? statusMessages[state.status] : null;
        if (contextChanged) message = statusMessages.context_changed;
        else if (!state.scope) message = statusMessages.select_device;
        else if (locked) message = waitingFor === 'PreviewSoftwareZoneRemoval' ? statusMessages.checking_references : statusMessages.waiting;
        else if (overview) {
            const failure = state.statusMode === 'areas' && !['areas_loaded', 'area_saved', 'unchanged'].includes(state.status);
            if (failure && statusMessages[state.status]) message = statusMessages[state.status];
            else if (softwareOverview()) message = overviewReady() ? statusMessages.software_overview : statusMessages.read_software_overview;
            else message = overviewReady() ? statusMessages.overview : statusMessages.read_overview;
        } else if (area && staleArea && edited && !areaSyncRequired) message = statusMessages.area_changed;
        else if (area && revision === null && (!message || state.status === 'areas_loaded')) message = statusMessages.read_areas;
        else if (!message && revision === null) message = statusMessages.read_first;
        else if (!message && state.media && !floorPlan && !floorPlanLoading) message = statusMessages.floor_plan_unavailable;
        else if (!message && software && !hasRoom && positioning === null) message = statusMessages.software_position;
        const notice = message ? text(message) : '';
        if (status.textContent !== notice) status.textContent = notice;
        element('device').textContent = state.device || text('FP400 zone editor');
        element('devicePath').textContent = state.devicePath || '';
        element('devicePath').hidden = !state.devicePath;
        element('deviceIdentity').textContent = state.deviceID > 0
            ? text('Instance ID {id}').replace('{id}', state.deviceID) : '';
        element('deviceContext').hidden = !state.devicePath && !(state.deviceID > 0);
        element('read').dataset.overview = String(overview);
        element('read').textContent = text(area || softwareOverview() ? 'Read masks' : overview ? 'Read zones and areas' : 'Read zones');
        element('read').disabled = locked || positioning !== null || (edited && !needsNativeRead);
        element('backups').hidden = overview || software || !state.native;
        element('backups').disabled = overview || locked || positioning !== null || removal;
        if (backupDialog.open) renderBackup(locked);
        plan.disabled = positioning !== null ? locked : !editing || (software && !hasRoom);

        plan.dataset.overview = String(overview);
        const modeLocked = locked || edited || removal || positioning !== null;
        element('viewModeField').hidden = !state.areaSupported && !overview;
        const softwareOption = element('softwareOverviewOption');
        softwareOption.hidden = softwareOption.disabled = !state.areaSupported || !state.software;
        element('viewMode').value = viewMode;
        element('viewMode').disabled = modeLocked;
        element('overviewPanel').hidden = !overview;
        if (overview) renderOverview(locked);
        element('zonePanel').hidden = area || overview;
        element('areaPanel').hidden = !area;
        element('areaHint').hidden = !area;
        if (!area && !overview) renderZones(!editing || edited);
        element('areaOption').disabled = element('areaOption').hidden = !state.areaSupported;
        element('softwareOption').disabled = element('softwareOption').hidden = !state.software;
        element('zoneModeField').hidden = overview || !state.native || (!state.software && !state.areaSupported && !area);
        element('zoneMode').value = zoneMode;
        element('zoneMode').disabled = modeLocked || overview;
        element('zoneNameField').hidden = software || area;
        element('tool').closest('label').hidden = software;
        element('zoneEnabledField').hidden = software || area || !hasCells;
        element('softwareRectangle').hidden = !software;
        for (const field of coordinateFields) element(field).disabled = !editing;
        const present = zone?.occupancy;
        const count = zone?.count;
        const targets = Number.isInteger(count) ? text('Targets: {count}').replace('{count}', count) : '';
        element('softwareZoneStatus').textContent = zone ? [
            text(present === true ? 'Occupied' : present === false ? 'Clear' : 'Unknown'), targets
        ].filter(Boolean).join(' · ') : '';
        element('label').disabled = !editing;
        enabled.disabled = !editing || !hasCells;
        element('tool').disabled = !editing;
        element('undo').disabled = !editing || !history.length;
        element('discard').disabled = locked || (!edited && !removal);
        element('write').disabled = !editing || !edited || (software ? !validRectangle(rectangle) : !area && !hasCells) || draftRevision !== revision;
        element('clearArea').hidden = !area;
        element('remove').hidden = area;
        if (area) renderAreas(editing, edited);
        element('write').textContent = text(software ? 'Save in Zigbee2MQTT' : 'Send to sensor');
        element('remove').disabled = overview || locked || positioning !== null || edited || revision === null || !zone;
        element('remove').textContent = text(removal ? 'Confirm removal' : 'Remove zone');
        element('view').hidden = software || !hasRoom || positioning !== null;
        element('view').textContent = text(roomView ? 'Sensor grid' : 'Room view');
        element('view').disabled = locked;
        element('position').hidden = overview;
        element('position').disabled = overview || locked || edited || removal || positioning !== null || floorPlanLoading;
        element('placementControls').hidden = positioning === null;
        element('zoneDetails').hidden = overview || positioning !== null;
        element('zoneActions').hidden = overview || positioning !== null;
        const onRoom = positioning !== null || (software || roomView) && hasRoom;
        const mode = positioning ? element('mount').value : saved?.mode;
        element('mapCaption').textContent = software ? text('Software zones · centimetres from the sensor') : onRoom
            ? text(mountingNames[mode]) + ' · ' + text('Native zone grid · 50 cm per cell')
            : text('FP400 ↑ · 8 m × 10 m · 50 cm per cell');
        plan.setAttribute('aria-label', text(overview ? overviewTitle() : positioning
            ? 'Position on the room view. Move with the arrow keys and select with Enter.'
            : software ? 'Draw a software zone or enter its coordinates.' : 'Zone grid. Use the arrow keys to select a cell and Enter to toggle it.'));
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
        else hint = 'Drag either marker or select a point and click its new position.';
        element('placementHint').textContent = text(hint);
        element('savePlacement').disabled = locked || positioning.measuring || !validPlacement(data);
        element('placementPoint').disabled = locked || positioning.measuring || positioning.points.length < 2;
        element('angleSnap').disabled = locked || positioning.measuring;
        for (const id of ['mount', 'measure', 'distance', 'roomWidth', 'roomDepth', 'cancelPlacement']) {
            element(id).disabled = locked;
        }
    }

    function roomScene() {
        const placement = positioning ? placementInput() : (softwareMode() || roomView ? savedPlacement() : null);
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
        const activeCells = gesture?.preview ?? cells;
        // Crop only the empty vertical space around the room. Keep the canvas coordinates used for editing.
        const height = scene ? Math.min(canvas.height, Math.max(canvas.width * 2 / 3, scene.room.height + 32)) : canvas.height;
        surface.style.setProperty('--plan-aspect', canvas.width / height);
        let captionPoint = null;
        if (scene) drawRoom(scene, ink);
        if (softwareMode()) {
            if (scene?.transform && positioning === null) captionPoint = drawSoftwareZones(scene);
        } else if (!scene || scene.transform) {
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
                ctx.globalAlpha = 0.08;
                ctx.fillRect(0, 0, canvas.width, canvas.height);
            }
            drawGrid(ink, scene, activeCells);
            if (positioning === null && activeCells.size && !areaMode() && !overviewMode()) captionPoint = zoneCaptionPoint(activeCells, scene?.room);
            ctx.restore();
        }
        if (scene) drawRoomMarkers(scene);
        positionZoneCaption(captionPoint);
    }

    function drawSoftwareZones({room, transform}) {
        const {left, top, width, height} = room;
        ctx.save();
        ctx.beginPath();
        ctx.rect(left, top, width, height);
        ctx.clip();
        const draw = (zone, active, present) => {
            if (!validRectangle(zone)) return null;
            const {x_min, x_max, y_min, y_max} = zone;
            const corners = [[x_min, y_min], [x_max, y_min], [x_max, y_max], [x_min, y_max]];
            ctx.beginPath();
            ctx.moveTo(...transform.fromSensor(...corners[0]));
            for (const point of corners.slice(1)) ctx.lineTo(...transform.fromSensor(...point));
            ctx.closePath();
            ctx.strokeStyle = ctx.fillStyle = active ? '#147fc0' : '#8572bd';
            ctx.globalAlpha = present === true ? 0.4 : 0.2;
            ctx.fill();
            ctx.globalAlpha = 1;
            ctx.lineWidth = active ? 2 : 1;
            ctx.stroke();
            const [x, y] = transform.fromSensor((x_min + x_max) / 2, (y_min + y_max) / 2);
            return x >= left && x <= left + width && y >= top && y <= top + height ? {x, y} : null;
        };
        for (const zone of zoneState().zones ?? []) {
            if (zone.zone_id !== selected) draw(zone.rectangle, false, zone.occupancy);
        }
        const point = draw(gesture?.preview ?? rectangle, true, zoneByID(selected)?.occupancy);
        ctx.restore();
        return point;
    }

    function drawGrid(ink, scene, activeCells) {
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

        if (overviewMode()) {
            if (overviewReady()) drawOverview(scene);
        } else if (areaMode()) {
            drawAreaLayers(activeCells);
        } else {
            for (const zone of state.zones ?? []) {
                if (zone.zone_id !== selected) drawZone(decode(zone.mask_hex), '#8572bd', zone.enabled, false);
            }
            drawZone(activeCells, '#147fc0', element('enabled').checked, true);
        }
        if (keyboardCell && plan === document.activeElement) {
            ctx.strokeStyle = ink;
            ctx.lineWidth = 3;
            ctx.strokeRect(keyboardCell.x * size + 2, keyboardCell.y * size + 2, size - 4, size - 4);
        }
        if (!scene) {
            ctx.fillStyle = '#147fc0';
            ctx.beginPath();
            ctx.arc(canvas.width / 2, canvas.height - 4, 6, 0, 2 * Math.PI);
            ctx.fill();
        }
    }

    function drawOverlapHatching({legend, color, descending, parts}) {
        element(legend).hidden = !parts.length;
        if (!parts.length) return;
        // Clip once to the union so overlapping zones do not darken the same area twice.
        ctx.save();
        ctx.beginPath();
        for (const {left, top, right, bottom} of parts) {
            ctx.rect(left * size, top * size, (right - left) * size, (bottom - top) * size);
        }
        ctx.clip();
        // Keep narrow intersections visible even if they fall between two stripes.
        ctx.fillStyle = color + '40';
        ctx.fillRect(0, 0, canvas.width, canvas.height);
        ctx.beginPath();
        for (let x = -canvas.height; x < canvas.width; x += size / 4) {
            ctx.moveTo(x, descending ? 0 : canvas.height);
            ctx.lineTo(x + canvas.height, descending ? canvas.height : 0);
        }
        ctx.strokeStyle = '#fff';
        ctx.lineWidth = 3;
        ctx.stroke();
        ctx.strokeStyle = color;
        ctx.lineWidth = 1.5;
        ctx.stroke();
        ctx.restore();
    }

    function drawSoftwareBox(box) {
        const {left, right, top, bottom} = box;
        const bounds = [left * size, top * size, (right - left) * size, (bottom - top) * size];
        ctx.save();
        ctx.fillStyle = softwareColor;
        ctx.globalAlpha = 0.18;
        ctx.fillRect(...bounds);
        ctx.globalAlpha = 1;
        ctx.strokeStyle = '#fff';
        ctx.lineWidth = 4;
        ctx.strokeRect(...bounds);
        ctx.strokeStyle = softwareColor;
        ctx.lineWidth = 2;
        ctx.strokeRect(...bounds);
        ctx.restore();
    }

    function drawOverview(scene) {
        const masks = areaLayers.map(({key}) => hiddenLayers.has(key) ? new Set() : decode(state.areas[key]));
        const marked = new Set(masks.flatMap(mask => [...mask]));
        const overlaps = overlapStyles.map(style => ({
            ...style, mask: masks[areaLayers.findIndex(layer => layer.key === style.key)], parts: []
        }));
        const numbers = [];
        for (const {zone_id: id, mask_hex, enabled} of overviewDeviceZones()) {
            if (hiddenLayers.has(id)) continue;
            const zone = decode(mask_hex);
            const color = overviewColors[id - 1];
            drawZone(zone, color, enabled, true);
            for (const cell of zone) {
                const left = cell % columns;
                const top = Math.floor(cell / columns);
                for (const {mask, parts} of overlaps) {
                    if (mask.has(cell)) parts.push({left, top, right: left + 1, bottom: top + 1});
                }
            }
            numbers.push({id, color, cells: zone, area: zone.size});
        }
        for (const zone of overviewSoftwareZones() ?? []) {
            const id = 'S' + zone.zone_id;
            if (hiddenLayers.has(id)) continue;
            const box = FP400Grid.softwareGridBox(zone.rectangle);
            drawSoftwareBox(box);
            for (const {mask, parts} of overlaps) parts.push(...FP400Grid.maskIntersections(box, mask));
            numbers.push({id, color: softwareColor, box, area: (box.right - box.left) * (box.bottom - box.top)});
        }
        // Opposite diagonals keep both meanings visible where masks overlap.
        overlaps.forEach(drawOverlapHatching);
        drawAreaLayers(null, masks);
        drawOverviewNumbers(numbers, scene, marked);
    }

    function drawOverviewNumbers(numbers, scene, marked) {
        ctx.save();
        ctx.resetTransform();
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.lineWidth = 3;
        ctx.strokeStyle = '#fff';
        const occupied = [];
        if (scene) {
            const [x, y] = scene.transform.sensor;
            ctx.font = '600 14px system-ui';
            const label = markerLabel(x, y, 'FP400', scene.room);
            occupied.push({x, y, halfWidth: 7, halfHeight: 7},
                {x: label.x + label.width / 2, y: label.y - 5, halfWidth: label.width / 2 + 2, halfHeight: 10});
        } else {
            occupied.push({x: canvas.width / 2, y: canvas.height - 4, halfWidth: 7, halfHeight: 7});
        }
        const layout = {size, scene, marked, occupied, zones: numbers};
        const normal = Math.min(20, size * (scene?.transform?.scale ?? 1) * 0.62);
        const minimum = Math.min(9, normal);
        // Smaller zones have fewer alternatives. Keep the legend when even the smallest label cannot fit.
        for (const zone of numbers.sort((a, b) => a.area - b.area)) {
            const label = String(zone.id);
            for (const px of new Set([normal, Math.max(minimum, normal * 0.8), minimum])) {
                ctx.font = 'bold ' + px + 'px sans-serif';
                const metrics = ctx.measureText(label);
                const padding = ctx.lineWidth / 2 + 1;
                const halfWidth = Math.max(metrics.width / 2, metrics.actualBoundingBoxLeft || 0,
                    metrics.actualBoundingBoxRight || 0) + padding;
                const halfHeight = Math.max(px * 0.4, metrics.actualBoundingBoxAscent || 0,
                    metrics.actualBoundingBoxDescent || 0) + padding;
                const point = FP400Grid.overviewLabelPoint(zone, halfWidth, halfHeight, layout);
                if (!point) continue;
                occupied.push(point);
                ctx.fillStyle = zone.color;
                ctx.strokeText(label, point.x, point.y);
                ctx.fillText(label, point.x, point.y);
                break;
            }
        }
        ctx.restore();
    }

    function drawAreaLayers(activeCells, overviewMasks = null) {
        // Keep each symbol in its own part of a cell so overlapping masks remain distinguishable.
        const overlay = overviewMasks !== null || element('areaOverlay').checked && areaReady();
        const masks = overviewMasks ?? areaLayers.map(({key}, i) => i === areaIndex ? activeCells : overlay ? decode(state.areas[key]) : new Set());
        areaLayers.forEach(({color}, i) => {
            if (overviewMasks || i !== areaIndex) drawZone(masks[i], color, true, false);
        });
        if (!overviewMasks) drawZone(activeCells, areaLayers[areaIndex].color, true, true);
        ctx.save();
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.font = 'bold ' + (overlay ? 0.46 : 0.63) * size + 'px sans-serif';
        ctx.lineWidth = 2;
        ctx.strokeStyle = '#fff';
        areaLayers.forEach(({color, mark}, i) => {
            ctx.fillStyle = color;
            for (const cell of masks[i]) {
                const x = (cell % columns + (overlay ? [0.3, 0.72, 0.5][i] : 0.5)) * size;
                const y = (Math.floor(cell / columns) + (overlay ? [0.3, 0.3, 0.73][i] : 0.5)) * size;
                ctx.strokeText(mark, x, y);
                ctx.fillText(mark, x, y);
            }
        });
        ctx.restore();
    }

    function markerLabel(x, y, name, room) {
        const width = ctx.measureText(name).width;
        return {width, x: x + width > canvas.width - 14 ? x - width - 8 : x + 8, y: Math.max(14, room.top - 2, y - 7)};
    }

    function drawRoomMarkers({room, placement}) {
        const point = ([x, y]) => [room.left + x * room.width, room.top + y * room.height];
        const [sensor, direction] = placement.points.map(point);
        if (positioning && sensor && direction) {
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
        ctx.font = '600 14px system-ui';
        function marker([x, y], name, square = false, active = false) {
            const radius = active ? 7 : 5;
            ctx.beginPath();
            if (square) ctx.rect(x - radius, y - radius, radius * 2, radius * 2);
            else ctx.arc(x, y, radius, 0, 2 * Math.PI);
            ctx.fill();
            ctx.stroke();
            const label = markerLabel(x, y, name, room);
            ctx.strokeText(name, label.x, label.y);
            ctx.fillText(name, label.x, label.y);
        }
        const active = positioning && !positioning.measuring ? Number(element('placementPoint').value) : -1;
        if (sensor) marker(sensor, 'FP400', placement.mode === 'wall', active === 0);
        if (positioning && direction) marker(direction, text('Direction'), false, active === 1);
        if (positioning && placement.scale) {
            placement.scale.points.forEach((value, index) => marker(point(value), index === 0 ? 'A' : 'B'));
        }
        if (positioning && positionCursor && document.activeElement === plan) marker(point(positionCursor), '');
    }

    function drawZone(zone, color, enabled, active) {
        if (!zone.size) return;
        ctx.fillStyle = color;
        ctx.strokeStyle = color;
        ctx.globalAlpha = (active ? 0.32 : 0.10) * (enabled ? 1 : 0.5);
        for (const cell of zone) {
            ctx.fillRect(cell % columns * size, Math.floor(cell / columns) * size, size, size);
        }
        ctx.globalAlpha = active ? 1 : 0.65;
        ctx.setLineDash(enabled ? [] : [5, 4]);
        ctx.lineWidth = active ? 2 : 1.25;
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
        ctx.globalAlpha = 1;
    }

    function zoneCaptionPoint(zone, room) {
        const transform = ctx.getTransform();
        const points = [...zone].map(cell => {
            const {x, y} = transform.transformPoint({
                x: (cell % columns + 0.5) * size,
                y: (Math.floor(cell / columns) + 0.5) * size
            });
            return {cell, x, y};
        }).filter(({x, y}) => !room || (x >= room.left && x <= room.left + room.width
            && y >= room.top && y <= room.top + room.height));
        if (!points.length) return null;
        const centreX = points.reduce((sum, point) => sum + point.x, 0) / points.length;
        const centreY = points.reduce((sum, point) => sum + point.y, 0) / points.length;
        const distance = ({x, y}) => Math.hypot(x - centreX, y - centreY);
        return points.reduce((best, point) => distance(point) < distance(best) ? point : best);
    }

    function positionZoneCaption(point) {
        const width = surface.clientWidth;
        zoneCaption.hidden = !point || !width;
        if (zoneCaption.hidden) return;
        zoneCaption.textContent = (!softwareMode() && element('label').value.trim()) || zoneLabel(selected);
        const height = surface.clientHeight;
        const scale = width / canvas.width;
        const left = point.x * scale - zoneCaption.offsetWidth / 2;
        const top = point.y * scale + (height - canvas.height * scale) / 2 - zoneCaption.offsetHeight / 2;
        zoneCaption.style.left = `${Math.max(8, Math.min(width - zoneCaption.offsetWidth - 8, left))}px`;
        zoneCaption.style.top = `${Math.max(8, Math.min(height - zoneCaption.offsetHeight - 8, top))}px`;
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

    function planPoint(event, room) {
        const [px, py] = canvasPoint(event);
        return [(px - room.left) / room.width, (py - room.top) / room.height];
    }

    function movePlacementPoint(index, point, room) {
        const points = positioning.points.slice();
        points[index] = point;
        if (points.length === 2) {
            const [sensor, direction] = points;
            if (!distinct(points)) return;
            points[1] = snapDirection(sensor, direction, room, Number(element('angleSnap').value));
        }
        positioning.points = points;
    }

    function pickPlacementPoint(point, room) {
        if (positioning.measuring) {
            positioning.reference.push(point);
            if (positioning.reference.length === 2) {
                if (distinct(positioning.reference)) positioning.measuring = false;
                else positioning.reference.pop();
            }
        } else {
            const index = Number(element('placementPoint').value);
            movePlacementPoint(index, point, room);
            if (positioning.points.length === 1) element('placementPoint').value = '1';
        }
        positionCursor = null;
        render();
    }

    function startPositionPointer(event) {
        const {room} = roomScene();
        const point = planPoint(event, room);
        if (!positioning.measuring && positioning.points.length === 2) {
            // Keep the grab radius usable in both the compact tile and fullscreen view.
            const radius = Math.min(32, 16 * canvas.width / canvas.getBoundingClientRect().width);
            const distances = positioning.points.map(([x, y]) =>
                Math.hypot((x - point[0]) * room.width, (y - point[1]) * room.height));
            const closest = Math.min(...distances);
            if (closest <= radius) {
                const index = distances.indexOf(closest);
                const origin = positioning.points[index];
                element('placementPoint').value = String(index);
                positionCursor = null;
                positionDrag = {pointer: event.pointerId, index, room, start: point, origin, before: positioning.points, moved: false};
                plan.setPointerCapture(event.pointerId);
                render();
                return;
            }
        }
        if (point.every(value => value >= 0 && value <= 1)) pickPlacementPoint(point, room);
    }

    function updatePositionDrag(event) {
        const {index, room, start, origin, before} = positionDrag;
        const point = planPoint(event, room);
        positionDrag.moved ||= point.some((value, axis) => value !== start[axis]);
        if (!positionDrag.moved) return;
        const moved = point.map((value, axis) => Math.max(0, Math.min(1, origin[axis] + value - start[axis])));
        // Derive every drag update from the starting geometry so snapping stays reversible.
        positioning.points = before;
        movePlacementPoint(index, moved, room);
        redraw();
    }

    function placementKeyboardAnchor() {
        return (positioning.measuring ? null : positioning.points[Number(element('placementPoint').value)]) ?? [0.5, 0.5];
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

    function softwarePoint(event, clamp = false) {
        const scene = roomScene();
        if (!scene?.transform) return null;
        const {left, top, width, height} = scene.room;
        const [x, y] = canvasPoint(event);
        if (!clamp && (x < left || x > left + width || y < top || y > top + height)) return null;
        return scene.transform.toSensor(Math.max(left, Math.min(left + width, x)), Math.max(top, Math.min(top + height, y)));
    }

    plan.addEventListener('pointerdown', event => {
        if (!event.isPrimary || event.button !== 0 || plan.disabled) return;
        const {left, top, right, bottom} = surface.getBoundingClientRect();
        if (event.clientX < left || event.clientX > right || event.clientY < top || event.clientY > bottom) return;
        if (positioning !== null) {
            startPositionPointer(event);
            return;
        }
        if (softwareMode()) {
            const start = softwarePoint(event);
            if (start === null) return;
            gesture = {start, preview: rectangle};
            plan.setPointerCapture(event.pointerId);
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
        if (positionDrag && positionDrag.pointer === event.pointerId) updatePositionDrag(event);
        else if (gesture && event.isPrimary) {
            if (softwareMode()) {
                const end = softwarePoint(event, true);
                if (end) gesture.preview = rectangleBetween(gesture.start, end);
                redraw();
            } else updateGesture(gridPoint(event, true));
        }
    });
    plan.addEventListener('pointerup', event => {
        if (positionDrag && positionDrag.pointer === event.pointerId) {
            updatePositionDrag(event);
            positionDrag = null;
            render();
            return;
        }
        if (!gesture || !event.isPrimary) return;
        if (softwareMode()) {
            const end = softwarePoint(event, true);
            const next = end ? rectangleBetween(gesture.start, end) : null;
            gesture = null;
            if (validRectangle(next) && JSON.stringify(next) !== JSON.stringify(rectangle)) {
                history.push(rectangle);
                setRectangle(next);
            }
            render();
            return;
        }
        updateGesture(gridPoint(event, true));
        const next = gesture.preview;
        gesture = null;
        editCells(next);
    });
    for (const event of ['pointercancel', 'lostpointercapture']) {
        plan.addEventListener(event, pointer => {
            if (positionDrag && positionDrag.pointer === pointer.pointerId) {
                positioning.points = positionDrag.before;
                positionDrag = null;
                render();
                return;
            }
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
        if (overviewMode()) return;
        const move = {ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1]}[event.key];
        if (!move) return;
        event.preventDefault();
        if (positioning !== null) {
            const [x, y] = positionCursor ?? placementKeyboardAnchor();
            positionCursor = [x + move[0] / 100, y + move[1] / 100].map(value => Math.max(0, Math.min(1, value)));
            redraw();
            return;
        }
        if (softwareMode()) return;
        const cellInRoom = roomScene()?.transform?.cellInRoom;
        const point = firstKeyboardCell(cellInRoom);
        if (!point) return;
        const next = {x: Math.max(0, Math.min(columns - 1, point.x + move[0])),
            y: Math.max(0, Math.min(rows - 1, point.y + move[1]))};
        keyboardCell = !cellInRoom || cellInRoom(next) ? next : point;
        redraw();
    });
    plan.addEventListener('click', event => {
        if (overviewMode() || event.detail !== 0) return;
        if (positioning !== null) {
            pickPlacementPoint(positionCursor ?? placementKeyboardAnchor(), roomScene().room);
            return;
        }
        if (softwareMode()) {
            element('x_min').focus();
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

    const backupFiles = createBackupManager(element, text, initial.scope, render, zoneSummary);

    function zoneSummary(zone) {
        const row = document.createElement('li');
        row.textContent = [defaultZoneLabel(zone.zone_id), zone.label, text(zone.enabled ? 'Active' : 'Inactive'),
            text('{count} cells').replace('{count}', decode(zone.mask_hex).size)].filter(Boolean).join(' · ');
        return row;
    }

    function renderBackup(locked) {
        const creating = Boolean(backup) || waitingFor === 'PreviewNativeZoneBackup';
        const managing = backupFiles.render(locked, creating, dirty());
        element('backupStatus').hidden = managing && !creating;
        const empty = backup?.zones.length === 0;
        const message = dirty() && !backup ? 'draft' : backupStatus;
        const extendedReadFailure = message === 'read_failed' && element('backupAreas').checked;
        element('backupStatus').textContent = text(extendedReadFailure ? statusMessages.invalid_areas
            : backupMessages[message] || statusMessages[message] || backupMessages.read_failed);
        element('backupPreview').hidden = !backup;
        element('confirmEmptyField').hidden = !empty;
        element('confirmEmpty').disabled = locked;
        element('backupComment').disabled = locked;
        element('backupAreasField').hidden = !state.areaSupported || creating || managing;
        element('backupAreas').disabled = locked || dirty() || backupFiles.busy();
        element('startBackup').hidden = creating || managing;
        element('startBackup').disabled = locked || dirty() || creating || managing || backupFiles.busy();
        element('saveBackup').hidden = !backup;
        element('saveBackup').disabled = locked || !backup || (empty && !element('confirmEmpty').checked);
    }

    function receiveBackup(data, action) {
        if (!backupDialog.open) return;
        backupStatus = data.status;
        if (action === 'PreviewNativeZoneBackup' && data.status === 'backup_ready' && data.backup) {
            if (element('backupAreas').checked && (data.backup.version !== 2 || !validMasks(data.backup.areas))) {
                backupStatus = 'invalid_areas';
                return;
            }
            backup = data.backup;
            if (!backup.zones.length) backupStatus = 'backup_empty';
            element('backupZones').replaceChildren(...backupFiles.summaryItems(backup));
        } else if (!['invalid_comment', 'backup_empty', 'backup_failed'].includes(data.status)) {
            backup = null;
            if (data.status === 'backup_saved') backupFiles.refresh();
            if (data.status === 'unconfirmed') backupStatus = 'read_failed';
        }
    }

    element('backups').addEventListener('click', () => {
        backup = null;
        backupStatus = 'start';
        element('backupAreas').checked = false;
        element('backupDevice').textContent = [state.device, 'Aqara FP400'].filter(Boolean).join(' · ');
        backupDialog.showModal();
        backupFiles.open();
    });
    element('closeBackup').addEventListener('click', () => backupDialog.close());
    element('startBackup').addEventListener('click', () => {
        backupFiles.clearNotice();
        element('confirmEmpty').checked = false;
        element('backupComment').value = '';
        backupStatus = 'reading';
        send('PreviewNativeZoneBackup', state.areaSupported && element('backupAreas').checked ? {areas: true} : {});
    });
    element('confirmEmpty').addEventListener('change', render);
    element('saveBackup').addEventListener('click', () => {
        backupStatus = 'saving';
        send('SaveNativeZoneBackup', {
            token: backup.token, comment: element('backupComment').value, confirmEmpty: element('confirmEmpty').checked
        });
    });

    function handleResponseTimeout(action) {
        waitingFor = '';
        if (action === 'PreviewNativeZoneBackup') backupStatus = 'read_failed';
        if (action === 'SaveNativeZoneBackup') {
            backup = null;
            backupStatus = 'save_unknown';
        }
        if (action === 'ReadAreas' || action === 'WriteArea') {
            areaSyncRequired = true;
            state.pending = false;
            state.status = 'area_unconfirmed';
            state.statusMode = 'areas';
        } else if (['ReadNativeZones', 'WriteNativeZone', 'RemoveNativeZone', 'GetZoneEditorState', 'PreviewNativeZoneBackup'].includes(action)) {
            nativeSyncRequired = true;
            state.pending = false;
            state.status = 'unconfirmed';
            state.statusMode = 'native';
        } else if (action === 'ReadSoftwareZones' && overviewMode()) {
            softwareReadFailed = true;
            state.pending = false;
        } else if (action === 'PreviewSoftwareZoneRemoval') {
            state.status = 'reference_check_failed';
            state.statusMode = 'software';
        } else {
            state.status = 'unavailable';
            state.statusMode = '';
        }
        removal = false;
        render();
    }

    function waitForResponse(action) {
        waitingFor = action;
        window.clearTimeout(responseTimer);
        responseTimer = window.setTimeout(() => handleResponseTimeout(action), action === 'WriteArea' ? 40000 : 20000);
    }

    function send(action, value) {
        if (typeof requestAction !== 'function') {
            if (overviewMode() && action === 'ReadSoftwareZones') softwareReadFailed = true;
            backupStatus = 'unavailable';
            state.status = 'unavailable';
            render();
            return;
        }
        waitForResponse(action);
        try {
            requestAction(action, JSON.stringify({scope: state.scope, ...value}));
        } catch {
            window.clearTimeout(responseTimer);
            handleResponseTimeout(action);
            return;
        }
        render();
    }

    function showSoftwareRemoval(report, revision) {
        softwareRemoval = {zone_id: report.zone, revision};
        element('removalTitle').textContent = text('Remove software zone {zone}?').replace('{zone}', report.zone);
        let move = '';
        if (report.last === report.zone + 1) {
            move = text('Zone {from} becomes zone {to}.').replace('{from}', report.last).replace('{to}', report.zone);
        } else if (report.last > report.zone) {
            move = text('Zones {first}–{last} each move up one number.').replace('{first}', report.zone + 1).replace('{last}', report.last);
        }
        element('removalMove').textContent = move;
        element('removalMove').hidden = !move;

        const summary = report.references.length === 0 ? 'No direct references found.'
            : report.references.length === 1 ? 'One reference found.' : '{count} references found.';
        element('removalSummary').textContent = text(summary).replace('{count}', report.references.length);
        const types = {event: 'Event', flow: 'Flow script', php: 'PHP script'};
        const uses = {trigger: 'Trigger', condition: 'Condition', action: 'Action', php: 'Line {line}'};
        const fields = {occupancy: 'Occupancy', count: 'Target count'};
        const items = report.references.map(reference => {
            const item = document.createElement('li');
            const name = document.createElement('strong');
            name.textContent = reference.path;
            const detail = document.createElement('span');
            detail.textContent = [text(types[reference.type]), '#' + reference.id,
                text(uses[reference.use]).replace('{line}', reference.line),
                defaultZoneLabel(reference.zone) + ' · ' + text(fields[reference.field])].join(' · ');
            item.append(name, detail);
            return item;
        });
        element('removalReferences').replaceChildren(...items);
        removalDialog.showModal();
    }

    window.handleMessage = data => {
        if (Array.isArray(data) && data.length === 1) data = data[0];
        if (typeof data === 'string') {
            try { data = JSON.parse(data); } catch { return; }
        }
        if (!data || typeof data.scope !== 'string') return;
        if (data.scope !== initial.scope || data.media !== initial.media) {
            contextChanged = true;
            if (backupDialog.open) backupDialog.close();
            if (removalDialog.open) removalDialog.close();
            if (areaDialog.open) areaDialog.close();
            render();
            return;
        }
        if (data.statusMode === 'backups') {
            backupFiles.receive(data);
            return;
        }
        if (data.statusMode === 'software_removal_preview') {
            if (!softwareMode() || waitingFor !== 'PreviewSoftwareZoneRemoval' || data.softwareRemoval?.zone !== selected) return;
            waitingFor = '';
            window.clearTimeout(responseTimer);
            state.software = data.software;
            state.status = '';
            render();
            showSoftwareRemoval(data.softwareRemoval, data.software.revision);
            return;
        }
        if (data.statusMode === 'software_poll') {
            if (softwareMode() && !waitingFor && !positioning && !gesture && !removalDialog.open
                && data.software && JSON.stringify(state.software) !== JSON.stringify(data.software)) {
                state.software = data.software;
                render();
            }
            return;
        }
        if (((areaMode() || overviewMode()) ? areaSyncRequired : nativeSyncRequired) && data.pending && !waitingFor) return;
        // A regular zone update cannot complete an area command or a separate software read.
        const overviewSoftwareRequest = overviewMode() && waitingFor === 'ReadSoftwareZones';
        if (overviewSoftwareRequest && data.statusMode !== 'software' && !['busy', 'invalid', 'unavailable'].includes(data.status)) return;
        const areaRequest = waitingFor === 'WriteArea' || waitingFor === 'ReadAreas';
        if (areaRequest && data.statusMode !== 'areas' && !['busy', 'invalid', 'unavailable'].includes(data.status)) return;
        const areaSuccess = waitingFor === 'ReadAreas' ? data.status === 'areas_loaded' : ['area_saved', 'unchanged'].includes(data.status);
        if (areaRequest && !areaSuccess && ['areas_loaded', 'area_saved', 'unchanged'].includes(data.status)) return;

        const hadDraft = dirty();
        const response = waitingFor;
        if (!data.pending && data.status && !data.statusMode && ['PreviewNativeZoneBackup', 'SaveNativeZoneBackup'].includes(response)) {
            receiveBackup(data, response);
        }
        const relevant = !data.statusMode || data.statusMode === (overviewMode() ? 'areas' : zoneMode)
            || (overviewSoftwareRequest && data.statusMode === 'software');
        if (relevant && !data.pending && data.status && response === 'ReadSoftwareZones') {
            softwareReadFailed = data.status !== 'reported';
        } else if (data.statusMode === 'software' && ['reported', 'unchanged'].includes(data.status) && response) {
            softwareReadFailed = false;
        }
        // Software zone numbers follow list positions, which can change after a removal.
        if (overviewMode() && data.software?.revision !== state.software?.revision) {
            for (const id of hiddenLayers) if (String(id).startsWith('S')) hiddenLayers.delete(id);
        }
        const reportedNativeState = !data.pending && !data.statusMode && data.status === 'reported' && Boolean(data.revision);
        const recoveredByRead = reportedNativeState && nativeSyncRequired && response === 'ReadNativeZones';
        if (!data.status && !waitingFor && softwareMode()) {
            data.status = state.status;
            data.statusMode = state.statusMode;
        }
        if (data.pending && !waitingFor) {
            waitForResponse('GetZoneEditorState');
        } else if (!data.pending && ((relevant && data.status) || waitingFor === 'GetZoneEditorState')) {
            waitingFor = '';
            window.clearTimeout(responseTimer);
        }
        if (areaRequest && !data.pending && data.status) {
            if (areaSuccess && !validAreaState(data)) data.status = 'invalid_areas';
            else if (areaSuccess && response === 'WriteArea' && data.areas[areaLayers[areaIndex].key] !== encode(cells)) data.status = 'area_changed';
            areaSyncRequired = !areaSuccess || ['invalid_areas', 'area_changed'].includes(data.status);
            if (!areaSyncRequired && data.overviewReady) nativeSyncRequired = false;
            if (data.status === 'unconfirmed') data.status = 'area_unconfirmed';
            if (data.status === 'read_failed') data.status = 'invalid_areas';
        }
        if (!data.pending && !data.statusMode) {
            if (data.status === 'unconfirmed' || data.status === 'refresh') nativeSyncRequired = true;
            else if (reportedNativeState) nativeSyncRequired = false;
        }
        state = data;
        if (softwareMode()) selected = Math.min(selected, (zoneState().zones?.length ?? 0) + 1);
        if (areaMode()) {
            if ((!hadDraft && !gesture) || (areaRequest && !data.pending && !areaSyncRequired && !dirty())) resetDraft();
        } else if (recoveredByRead && hadDraft && dirty()) {
            draftRevision = data.revision;
        } else if ((!hadDraft && !gesture) || (relevant && (!softwareMode() || response)
            && (data.status === 'reported' || data.status === 'unchanged'))) resetDraft();
        if (data.status === 'positioned') {
            positionDrag = null;
            positioning = null;
            roomView = true;
        }
        if (data.status && relevant && (!softwareMode() || response)) removal = false;
        render();
    };

    areaLayers.forEach((layer, i) => {
        element('area' + i).addEventListener('click', () => {
            if (i === areaIndex || dirty()) return;
            areaIndex = i;
            resetDraft();
            render();
        });
    });
    element('areaOverlay').addEventListener('change', redraw);
    element('clearArea').addEventListener('click', () => editCells(new Set()));
    element('cancelArea').addEventListener('click', () => areaDialog.close());
    element('confirmClear').addEventListener('change', () => {
        element('confirmArea').disabled = !cells.size && !element('confirmClear').checked;
    });
    element('confirmArea').addEventListener('click', () => {
        if (!areaDialog.open || !areaMode() || element('write').disabled || (!cells.size && !element('confirmClear').checked)) return;
        areaDialog.close();
        send('WriteArea', {area: areaLayers[areaIndex].key, mask_hex: encode(cells),
            areaRevision: draftRevision, confirmed: true, confirmEmpty: !cells.size});
    });

    function reviewArea() {
        const layer = areaLayers[areaIndex];
        element('areaTitle').textContent = text(fp400AreaLabel(layer.key));
        element('areaEffect').textContent = text(layer.key === 'edge_mask_hex' && cells.size === columns * rows
            ? 'The entire grid will be excluded from detection.' : layer.hint);
        const before = decode(activeMask());
        const retained = [...before].filter(cell => cells.has(cell)).length;
        element('areaDetails').textContent = text('Replace this mask on the sensor? Marked cells: {before} → {after}')
            .replace('{before}', before.size).replace('{after}', cells.size)
            + ' (+' + (cells.size - retained) + ' / −' + (before.size - retained) + ')';
        element('confirmClearField').hidden = Boolean(cells.size);
        element('confirmClear').checked = false;
        element('confirmArea').disabled = !cells.size;
        areaDialog.showModal();
    }

    element('label').addEventListener('input', render);
    element('viewMode').addEventListener('change', () => {
        viewMode = element('viewMode').value;
        hiddenLayers.clear();
        state.status = '';
        if (softwareMode()) selected = Math.min(selected, (zoneState().zones?.length ?? 0) + 1);
        resetDraft();
        render();
    });
    element('zoneMode').addEventListener('change', () => {
        zoneMode = element('zoneMode').value;
        hiddenLayers.clear();
        state.status = '';
        selected = 1;
        resetDraft();
        render();
    });
    for (const field of coordinateFields) {
        element(field).addEventListener('input', () => {
            const next = Object.fromEntries(coordinateFields.map(key => [key, element(key).valueAsNumber]));
            history.push(rectangle);
            rectangle = coordinateFields.every(key => Number.isNaN(next[key])) ? null : next;
            render();
        });
    }
    element('enabled').addEventListener('change', render);
    element('undo').addEventListener('click', () => {
        if (history.length) {
            if (softwareMode()) setRectangle(history.pop());
            else cells = history.pop();
        }
        render();
    });
    element('discard').addEventListener('click', () => {
        resetDraft();
        render();
    });
    element('read').addEventListener('click', () => send(areaMode() || overviewMode() ? 'ReadAreas' : softwareMode() ? 'ReadSoftwareZones' : 'ReadNativeZones', {}));
    element('readSoftware').addEventListener('click', () => {
        if (overviewMode() && overviewReady() && state.software && !waitingFor) send('ReadSoftwareZones', {});
    });
    element('write').addEventListener('click', () => {
        if (areaMode()) return reviewArea();
        const target = {revision: draftRevision, zone_id: selected};
        if (softwareMode()) send('WriteSoftwareZone', {...target, rectangle});
        else send('WriteNativeZone', {
            ...target, mask_hex: encode(cells), enabled: element('enabled').checked, label: element('label').value.trim()
        });
    });
    element('remove').addEventListener('click', () => {
        const target = {revision: draftRevision, zone_id: selected};
        if (softwareMode()) send('PreviewSoftwareZoneRemoval', target);
        else if (removal) send('RemoveNativeZone', target);
        else { removal = true; render(); }
    });
    element('cancelSoftwareRemoval').addEventListener('click', () => removalDialog.close());
    removalDialog.addEventListener('close', () => { softwareRemoval = null; });
    element('confirmSoftwareRemoval').addEventListener('click', () => {
        const target = softwareRemoval;
        removalDialog.close();
        if (target && !contextChanged && zoneState().revision === target.revision) {
            send('RemoveSoftwareZone', {...target, confirm_shift: true});
        }
    });
    window.setInterval(() => {
        if (!softwareMode() || !state.scope || waitingFor || state.pending || contextChanged || positioning || removal || removalDialog.open || gesture || document.hidden
            || typeof requestAction !== 'function') return;
        if (coordinateFields.some(field => document.activeElement === element(field))) return;
        try {
            requestAction('GetSoftwareZoneStatus', JSON.stringify({scope: state.scope}));
        } catch {
            // A disconnected tile can request status again after reconnecting.
        }
    }, 3500);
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
        element('placementPoint').value = positioning.points.length === 1 ? '1' : '0';
        positionCursor = null;
        element('mount').value = previous?.mode || state.mounting?.mode || 'wall';
        element('distance').value = previous?.scale?.distance ?? 2;
        element('roomWidth').value = previous?.room?.[0] ?? 8;
        element('roomDepth').value = previous?.room?.[1] ?? 10;
        render();
        plan.focus({preventScroll: true});
    });
    element('measure').addEventListener('click', () => {
        positioning.reference = [];
        positioning.measuring = true;
        positionCursor = null;
        render();
    });
    element('placementPoint').addEventListener('change', () => {
        positionCursor = null;
        render();
    });
    for (const id of ['angleSnap', 'roomWidth', 'roomDepth']) {
        element(id).addEventListener('input', () => {
            if (positioning && !positioning.measuring && positioning.points.length === 2) {
                const roomSize = placementInput().room;
                if (!roomSize || roomSize.every(value => value >= 0.5 && value <= 50)) {
                    movePlacementPoint(1, positioning.points[1], roomScene().room);
                }
            }
            positionCursor = null;
            render();
        });
    }
    for (const id of ['mount', 'distance']) element(id).addEventListener('input', render);
    element('savePlacement').addEventListener('click', () => send('SaveSensorPlacement', {media: state.media, ...placementInput()}));
    element('cancelPlacement').addEventListener('click', () => {
        positionDrag = null;
        positioning = null;
        render();
        element('position').focus({preventScroll: true});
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
    if (typeof ResizeObserver === 'function') new ResizeObserver(redraw).observe(surface);
    // A tile opened during a write resumes observing the operation without publishing another command.
    if (state.pending) send('GetZoneEditorState', {});
})();
