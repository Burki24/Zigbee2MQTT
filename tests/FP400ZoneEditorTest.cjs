const test = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const {runInNewContext} = require('node:vm');

const source = ['grid.js', 'zoneComparison.js', 'zoneRestore.js', 'backupManager.js', 'editor.js'].map(file =>
    readFileSync(join(__dirname, '../FP400ZoneEditor', file), 'utf8')).join('\n');

function openEditor(software = null, extraState = {}) {
    const zone = {zone_id: 1, mask_hex: '80' + '00'.repeat(39), enabled: true};
    const state = {
        scope: 'device', media: 0, native: software === null, software, revision: 'r1',
        pending: false, labels: {}, mounting: {}, zones: [zone], ...extraState
    };
    const elements = new Map();
    const commands = [];
    let responseTimeout;
    const symbols = [];
    const fonts = new Map();
    const clips = [];
    const stripes = [];
    let startY, direction;
    const canvasContext = new Proxy({
        clearRect() { symbols.length = clips.length = stripes.length = 0; },
        beginPath() { direction = null; },
        moveTo(x, y) { startY = y; },
        lineTo(x, y) { direction = Math.sign(y - startY); },
        stroke() {
            if (this.lineWidth === 1.5 && direction) stripes.push([this.strokeStyle, direction]);
        },
        rect(...args) { clips.push(args); },
        fillText(mark, x, y) {
            symbols.push([mark, x, y]);
            fonts.set(mark, this.font);
        },
        getTransform: () => ({transformPoint: point => point}),
        measureText(text) {
            const px = parseFloat(this.font?.split(' ')[1]) || 14;
            return {width: text.length * px * 0.55, actualBoundingBoxAscent: px * 0.4, actualBoundingBoxDescent: px * 0.4};
        }
    }, {get: (target, key) => target[key] ?? (() => {})});
    const makeElement = () => ({
        handlers: {}, dataset: {}, style: {setProperty() {}}, value: '', textContent: '',
        disabled: false, checked: false, width: 480, height: 600, clientWidth: 480, clientHeight: 600,
        append(...children) {
            for (const child of children) child.parentElement = this;
            this.children = (this.children ?? []).concat(children);
        },
        remove() {
            this.parentElement.children = this.parentElement.children.filter(child => child !== this);
            this.parentElement = null;
        },
        replaceChildren(...children) { this.children = children; },
        setAttribute() {}, focus() {}, closest() { return this; },
        showModal() { this.open = true; },
        close() { this.open = false; this.handlers.close?.(); },
        querySelector() { return element('canvas'); },
        getContext() { return canvasContext; },
        addEventListener(name, callback) { this.handlers[name] = callback; },
        click() { if (!this.disabled) this.handlers.click?.(); }
    });
    function element(id) {
        if (!elements.has(id)) elements.set(id, makeElement());
        return elements.get(id);
    }
    element('status').parentElement = makeElement();
    element('initialState').textContent = JSON.stringify(state);
    const sandbox = {
        document: {body: makeElement(), documentElement: {}, getElementById: element,
            querySelectorAll: () => [], createElement: makeElement},
        getComputedStyle: () => ({color: '#fff'}),
        requestAction: (action, data) => commands.push([action, JSON.parse(data)]),
        setTimeout: callback => { responseTimeout = callback; return 1; },
        clearTimeout: () => { responseTimeout = undefined; },
        setInterval() {}, TextDecoder
    };
    sandbox.window = sandbox;
    runInNewContext(source, sandbox);

    function openBackups(items = []) {
        element('backups').click();
        const [action, request] = commands.pop();
        assert.equal(action, 'ListNativeZoneBackups');
        sandbox.handleMessage({...state, statusMode: 'backups', status: 'backup_list',
            requestId: request.requestId, page: 1, pages: 1, items});
    }

    return {
        element, commands, zone, openBackups, symbols, fonts, clips, stripes,
        reply: fields => sandbox.handleMessage({...state, ...fields}),
        expire: () => responseTimeout()
    };
}

const areaState = {
    areaSupported: true, areaRevision: 'a1',
    areas: {entry_exit_mask_hex: '0'.repeat(80), interference_mask_hex: '4' + '0'.repeat(79), edge_mask_hex: '8' + '0'.repeat(79)}
};

function openAreas(state = areaState) {
    const editor = openEditor(null, state);
    const mode = editor.element('zoneMode');
    assert.equal(editor.element('zoneModeField').hidden, false);
    mode.value = 'areas';
    mode.handlers.change();
    return editor;
}

function openOverview(data, view = 'overview') {
    const editor = openEditor(null, {...areaState, overviewReady: true, ...data});
    const mode = editor.element('viewMode');
    assert.equal(editor.element('viewModeField').hidden, false);
    mode.value = view;
    mode.handlers.change();
    return editor;
}

test('views separate the overview from editing and preserve the previous zone type', () => {
    const html = readFileSync(join(__dirname, '../FP400ZoneEditor/module.html'), 'utf8');
    const choices = id => html.split('<select id="' + id + '">')[1].split('</select>')[0];
    assert.doesNotMatch(choices('zoneMode'), /overview/);
    assert.match(choices('viewMode'), /value="edit" data-label="Configuration view".*value="overview".*value="softwareOverview"/s);
    const {element, commands} = openAreas({...areaState, overviewReady: true});
    const view = element('viewMode');
    assert.equal(view.value, 'edit');
    element('area2').click();
    view.value = 'overview';
    view.handlers.change();
    assert.equal(element('zoneModeField').hidden, true);
    assert.equal(element('zoneMode').disabled, true);
    assert.equal(element('areaPanel').hidden, true);
    view.value = 'edit';
    view.handlers.change();
    assert.equal(element('zoneMode').value, 'areas');
    assert.equal(element('zoneModeField').hidden, false);
    assert.equal(element('areaPanel').hidden, false);
    assert.equal(commands.length, 0);
    element('plan').handlers.click({detail: 0});
    assert.equal(view.disabled, true);
    element('discard').click();
    assert.equal(view.disabled, false);
    element('read').click();
    assert.equal(view.disabled, true);
    assert.equal(openEditor({zones: [], revision: 's1'}).element('viewModeField').hidden, true);
});

test('overview opened from software zones still reads the sensor and returns to the editor', () => {
    const software = {zones: [], revision: 's1'};
    const {element, commands, reply} = openEditor(null, {...areaState, software, overviewReady: true});
    const choose = (id, value) => {
        element(id).value = value;
        element(id).handlers.change();
    };
    choose('zoneMode', 'software');
    choose('viewMode', 'overview');
    assert.equal(element('softwareRectangle').hidden, true);
    assert.equal(element('zoneActions').hidden, true);
    assert.equal(commands.length, 0);
    element('read').click();
    assert.deepEqual(commands.pop(), ['ReadAreas', {scope: 'device'}]);
    assert.equal(element('viewMode').disabled, true);
    reply({statusMode: 'areas', status: 'areas_loaded'});
    assert.equal(element('viewMode').disabled, false);
    choose('viewMode', 'edit');
    assert.equal(element('zoneMode').value, 'software');
    assert.equal(element('softwareRectangle').hidden, false);
    assert.equal(commands.length, 0);
    element('read').click();
    assert.deepEqual(commands.pop(), ['ReadSoftwareZones', {scope: 'device'}]);
});

test('software overview excludes native layers, captions and hatching while keeping all masks', () => {
    const software = {revision: 's1', zones: [
        {zone_id: 1, rectangle: {x_min: 375, x_max: 400, y_min: 0, y_max: 75}}
    ]};
    const {element, symbols, clips, commands} = openOverview({software, zones: [
        {zone_id: 1, enabled: true, mask_hex: 'f'.repeat(80)}
    ]}, 'softwareOverview');
    assert.equal(element('softwareOverviewOption').hidden, false);
    assert.equal(element('overviewHeading').textContent, 'Software zones + areas');
    assert.equal(element('plan').disabled, true);
    for (const id of ['zoneModeField', 'zoneActions', 'zoneDetails', 'backups', 'position']) {
        assert.equal(element(id).hidden, true, id);
    }
    const layers = element('overviewLayers').children;
    assert.equal(layers.length, 4);
    assert.match(layers[0].textContent, /Software zone 1/);
    assert.deepEqual(symbols.map(([id]) => id).sort(), ['S1', '×', '●'].sort());
    assert.deepEqual(clips, [[465, 570, 15, 30]]);
    layers[0].click();
    assert.equal(element('edgeOverlap').hidden, true);
    assert.equal(clips.length, 0);
    const mode = element('viewMode');
    mode.value = 'overview';
    mode.handlers.change();
    assert.equal(element('overviewLayers').children.length, 5);
    assert.ok(symbols.some(([id]) => id === '1'));
    assert.equal(element('overviewHeading').textContent, 'Zones + areas');
    assert.equal(commands.length, 0);
});

test('software overview needs confirmed masks but no matching native list and reads software separately', () => {
    assert.equal(openOverview().element('softwareOverviewOption').hidden, true);
    const software = {zones: null, revision: null};
    const {element, commands, reply, expire} = openOverview({
        software, overviewReady: false, zones: null, revision: null, areaRevision: null
    }, 'softwareOverview');
    const layers = () => element('overviewLayers').children;
    assert.equal(layers().length, 0);
    assert.equal(element('read').textContent, 'Read masks');
    assert.equal(element('readSoftware').disabled, true);
    element('read').click();
    assert.deepEqual(commands.pop(), ['ReadAreas', {scope: 'device'}]);
    reply({areaRevision: 'a2', status: 'areas_loaded', statusMode: 'areas'});
    assert.equal(layers().length, 3);
    element('readSoftware').click();
    assert.deepEqual(commands.pop(), ['ReadSoftwareZones', {scope: 'device'}]);
    expire();
    assert.equal(layers().length, 3);
    assert.match(element('overviewSoftwareStatus').textContent, /failed/i);
    element('viewMode').value = 'overview';
    element('viewMode').handlers.change();
    assert.equal(layers().length, 0);
});

test('overview combines numbered zones and area symbols with local layer switches only', () => {
    const mask = 'f'.repeat(80);
    const {element, symbols, commands} = openOverview({
        labels: {2: 'Desk'}, zones: [
            {zone_id: 2, mask_hex: mask, enabled: true},
            {zone_id: 5, mask_hex: '01' + '0'.repeat(78), enabled: false}
        ],
        areas: {...areaState.areas, entry_exit_mask_hex: areaState.areas.edge_mask_hex}
    });
    assert.equal(element('overviewPanel').hidden, false);
    assert.equal(element('plan').disabled, true);
    for (const id of ['zoneActions', 'zoneDetails', 'areaPanel', 'zonePanel', 'position', 'backups']) {
        assert.equal(element(id).hidden, true, id);
    }
    const items = element('overviewLayers').children;
    assert.equal(items.length, 5);
    assert.match(items[0].textContent, /Desk/);
    assert.match(items[1].textContent, /Inactive/);
    assert.deepEqual(symbols.map(item => item[0]).sort(), ['2', '5', '×', '↔', '●'].sort());
    items[0].click();
    items[4].click();
    assert.deepEqual(symbols.map(item => item[0]).sort(), ['5', '↔', '●'].sort());
    element('plan').handlers.click({detail: 0});
    assert.equal(element('viewMode').disabled, false);
    assert.equal(commands.length, 0);
    element('viewMode').value = 'edit';
    element('viewMode').handlers.change();
    assert.equal(element('plan').disabled, false);
    assert.equal(element('zoneActions').hidden, false);
    assert.equal(element('overviewPanel').hidden, true);
});

for (const view of ['overview', 'softwareOverview']) {
    test(view + ' keeps the entire software label inside the rectangle when hiding interference', () => {
        const software = {revision: 's1', zones: [
            {zone_id: 1, rectangle: {x_min: 275, x_max: 365, y_min: 0, y_max: 85}}
        ]};
        const areas = {...areaState.areas, edge_mask_hex: '0'.repeat(80)};
        const {element, symbols, commands, fonts} = openOverview({software, zones: [], areas}, view);
        const interference = element('overviewLayers').children[2];
        const position = () => {
            const [, x, y] = symbols.find(([id]) => id === 'S1');
            const px = parseFloat(fonts.get('S1').split(' ')[1]);
            assert.ok(x - px * 0.55 - 1.5 >= 405 && x + px * 0.55 + 1.5 <= 459);
            assert.ok(y - px * 0.4 - 1.5 >= 549 && y + px * 0.4 + 1.5 <= 600);
            return [x, y];
        };
        const before = position();
        interference.click();
        assert.deepEqual(position(), [432, 574.5]);
        interference.click();
        assert.deepEqual(position(), before);
        assert.equal(commands.length, 0);
    });
}

test('overlapping labels avoid each other and tiny rectangles remain in the legend', () => {
    const rectangle = {x_min: -100, x_max: 100, y_min: 200, y_max: 300};
    const software = {revision: 's1', zones: [
        {zone_id: 1, rectangle}, {zone_id: 2, rectangle},
        {zone_id: 3, rectangle: {...rectangle, x_max: -99}}
    ]};
    const {element, symbols} = openOverview({software}, 'softwareOverview');
    const labels = symbols.filter(([id]) => id.startsWith('S'));
    assert.equal(element('overviewLayers').children.length, 6);
    assert.deepEqual(labels.map(([id]) => id).sort(), ['S1', 'S2']);
    const [[, x, y], [, otherX, otherY]] = labels;
    assert.ok(Math.abs(x - otherX) >= 24 || Math.abs(y - otherY) >= 18);
});

test('overview clips hatching to the visible software rectangle and the excluded part of a cell', () => {
    const software = {revision: 's1', zones: [
        {zone_id: 1, rectangle: {x_min: 375, x_max: 400, y_min: 0, y_max: 75}}
    ]};
    const {element, symbols, commands, clips} = openOverview({software});
    const layers = element('overviewLayers').children;
    assert.equal(layers.length, 5);
    assert.match(layers[1].textContent, /Software zone 1/);
    assert.ok(symbols.some(([id]) => id === 'S1'));
    layers[0].click();
    assert.deepEqual(clips, [[465, 570, 15, 30]]);
    assert.equal(element('edgeOverlap').hidden, false);
    layers[4].click();
    assert.equal(clips.length, 0);
    assert.equal(element('edgeOverlap').hidden, true);
    assert.ok(symbols.some(([id]) => id === 'S1'));
    layers[4].click();
    layers[1].click();
    assert.equal(clips.length, 0);
    assert.ok(!symbols.some(([id]) => id === 'S1'));
    layers[0].click();
    assert.deepEqual(clips, [[450, 570, 30, 30]]);
    assert.equal(commands.length, 0);
});

test('overlapping interference and boundary cells use independent colours and opposite stripes', () => {
    const mask = areaState.areas.edge_mask_hex;
    const areas = {entry_exit_mask_hex: mask, interference_mask_hex: mask, edge_mask_hex: mask};
    const {element, stripes, clips, symbols, commands} = openOverview({areas});
    const [zone, entry, interference, edge] = element('overviewLayers').children;
    assert.equal(element('edgeOverlap').hidden, false);
    assert.equal(element('interferenceOverlap').hidden, false);
    assert.deepEqual(symbols.map(([id]) => id), ['↔', '●', '×']);
    assert.deepEqual(clips, [[450, 570, 30, 30], [450, 570, 30, 30]]);
    const [red, orange] = [...stripes].sort((a, b) => a[1] - b[1]);
    assert.deepEqual(red, ['#a52953', -1]);
    assert.deepEqual(orange, ['#d56400', 1]);
    edge.click();
    assert.deepEqual(stripes, [orange]);
    assert.equal(element('edgeOverlap').hidden, true);
    interference.click();
    assert.equal(stripes.length, 0);
    assert.equal(element('interferenceOverlap').hidden, true);
    assert.deepEqual(symbols.map(([id]) => id), ['↔']);
    entry.click();
    edge.click();
    assert.deepEqual(stripes, [red]);
    interference.click();
    zone.click();
    assert.equal(clips.length, 0);
    assert.equal(element('interferenceOverlap').hidden, true);
    assert.equal(element('edgeOverlap').hidden, true);
    assert.equal(commands.length, 0);
});

for (const view of ['overview', 'softwareOverview']) {
    test(view + ' clips interference to partial software cells and clears stale highlights', () => {
        const software = {revision: 's1', zones: [
            {zone_id: 1, rectangle: {x_min: 325, x_max: 350, y_min: 25, y_max: 75}}
        ]};
        const {element, clips, commands, reply} = openOverview({software, zones: []}, view);
        const [zone, , interference] = element('overviewLayers').children;
        // The rectangle touches the excluded cell at x = 350 cm but only covers the interference cell.
        assert.deepEqual(clips, [[435, 570, 15, 15]]);
        assert.equal(element('edgeOverlap').hidden, true);
        assert.equal(element('interferenceOverlap').hidden, false);
        interference.click();
        assert.equal(clips.length, 0);
        interference.click();
        zone.click();
        assert.equal(element('interferenceOverlap').hidden, true);
        zone.click();
        assert.equal(element('interferenceOverlap').hidden, false);
        reply({areaRevision: null});
        assert.equal(element('interferenceOverlap').hidden, true);
        assert.equal(clips.length, 0);
        assert.equal(commands.length, 0);
    });
}

test('software refresh is explicit and failed reads hide old rectangles without blocking native layers', () => {
    assert.equal(openOverview().element('overviewSoftware').hidden, true);
    const {element, commands, reply, expire} = openOverview({software: {revision: null, zones: null}});
    const software = {revision: 's1', zones: [{zone_id: 1, rectangle: {x_min: -20, x_max: 25, y_min: 0, y_max: 50}}]};
    const rows = () => element('overviewLayers').children;
    assert.equal(commands.length, 0);
    assert.equal(rows().length, 4);
    element('readSoftware').click();
    assert.deepEqual(commands.pop(), ['ReadSoftwareZones', {scope: 'device'}]);
    reply({statusMode: 'software', status: 'reported', software});
    assert.equal(rows().length, 5);
    element('readSoftware').click();
    reply({statusMode: 'software', status: 'unconfirmed', software});
    assert.equal(rows().length, 4);
    assert.match(element('overviewSoftwareStatus').textContent, /failed/i);
    assert.equal(element('read').disabled, false);
    element('readSoftware').click();
    expire();
    assert.equal(rows().length, 4);
    assert.equal(element('readSoftware').disabled, false);
    element('readSoftware').click();
    reply({statusMode: 'software', status: 'reported', software: {revision: 's2', zones: []}});
    assert.equal(rows().length, 4);
    assert.match(element('overviewSoftwareStatus').textContent, /No software zones/);
    reply({software: {revision: 's3', zones: [...software.zones, {zone_id: 2, rectangle: {}}]}});
    assert.match(element('overviewSoftwareStatus').textContent, /failed/i);
    assert.equal(rows().length, 4);
});

test('software refresh ignores unrelated updates and resets only reordered software layers', () => {
    const software = {revision: 's1', zones: [
        {zone_id: 1, rectangle: {x_min: 0, x_max: 50, y_min: 0, y_max: 50}},
        {zone_id: 2, rectangle: {x_min: 50, x_max: 100, y_min: 0, y_max: 50}}
    ]};
    const {element, symbols, reply, commands} = openOverview({software});
    const rows = element('overviewLayers').children;
    rows[0].click();
    rows[1].click();
    assert.equal(element('edgeOverlap').hidden, true);
    element('readSoftware').click();
    reply({status: 'reported'});
    reply({statusMode: 'software_poll', software});
    assert.equal(element('readSoftware').disabled, true);
    assert.ok(!symbols.some(([id]) => id === 'S1'));
    reply({statusMode: 'software', status: 'reported', software: {
        revision: 's2', zones: [{...software.zones[1], zone_id: 1}]
    }});
    assert.equal(element('readSoftware').disabled, false);
    assert.deepEqual(symbols.filter(([id]) => id.startsWith('S')), [['S1', 285, 585]]);
    assert.equal(element('edgeOverlap').hidden, true);
    reply({overviewReady: false});
    assert.equal(element('overviewSoftware').hidden, true);
    assert.equal(symbols.length, 0);
    assert.equal(commands.length, 1);
});

test('overview requires one matching direct snapshot and recovers after a timed-out read', () => {
    assert.equal(openEditor().element('viewModeField').hidden, true);
    const {element, commands, reply, expire, symbols} = openOverview({overviewReady: false});
    assert.equal(symbols.length, 0);
    assert.equal(commands.length, 0);
    element('read').click();
    assert.deepEqual(commands.pop(), ['ReadAreas', {scope: 'device'}]);
    expire();
    assert.equal(element('read').disabled, false);
    assert.equal(symbols.length, 0);
    element('read').click();
    reply({...areaState, overviewReady: true, statusMode: 'areas', status: 'areas_loaded', zones: []});
    assert.equal(element('read').disabled, false);
    assert.equal(element('overviewLayers').children.length, 3);
    assert.equal(symbols.length, 2);
    reply({...areaState, revision: 'r2', overviewReady: false});
    assert.equal(symbols.length, 0);
    assert.equal(element('overviewLayers').children.length, 0);
    assert.equal(commands.length, 1);
});

test('masks require support and a complete direct read before editing', () => {
    assert.equal(openEditor().element('zoneModeField').hidden, true);
    const {element, commands, reply} = openAreas({areaSupported: true});
    assert.equal(element('plan').disabled, true);
    assert.equal(element('remove').hidden, true);
    element('read').click();
    assert.deepEqual(commands.pop(), ['ReadAreas', {scope: 'device'}]);
    reply({...areaState, statusMode: 'areas', status: 'areas_loaded', areas: {...areaState.areas, edge_mask_hex: 'abc'}});
    assert.equal(element('plan').disabled, true);
    element('read').click();
    assert.equal(commands.pop()[0], 'ReadAreas');
    reply({...areaState, statusMode: 'areas', status: 'areas_loaded'});
    assert.equal(element('plan').disabled, false);
    assert.equal(element('zoneNameField').hidden, true);
    assert.equal(element('zoneEnabledField').hidden, true);
    element('plan').handlers.click({detail: 0});
    assert.equal(element('zoneMode').disabled, true);
    assert.equal(element('read').disabled, true);
    assert.equal(element('area2').disabled, true);
    element('write').click();
    assert.equal(commands.length, 0);
    element('cancelArea').click();
    assert.equal(element('write').disabled, false);
    element('write').click();
    element('confirmArea').click();
    assert.deepEqual(commands.pop(), ['WriteArea', {scope: 'device', area: 'entry_exit_mask_hex', areaRevision: 'a1',
        mask_hex: '008' + '0'.repeat(77), confirmed: true, confirmEmpty: false}]);
});

test('excluded cells require explicit approval to clear and a timeout cannot repeat a write', () => {
    const {element, commands, expire, reply} = openAreas();
    element('area2').click();
    assert.match(element('areaHint').textContent, /excluded/);
    element('clearArea').click();
    element('write').click();
    assert.equal(element('confirmArea').disabled, true);
    element('confirmClear').checked = true;
    element('confirmClear').handlers.change();
    element('confirmArea').click();
    assert.equal(commands.length, 1);
    assert.equal(commands[0][1].area, 'edge_mask_hex');
    assert.equal(commands[0][1].confirmEmpty, true);
    assert.equal(commands[0][1].mask_hex, '0'.repeat(80));
    reply({...areaState, status: 'reported'});
    assert.equal(element('write').disabled, true);
    expire();
    assert.equal(element('write').disabled, true);
    element('discard').click();
    assert.equal(element('read').disabled, false);
    assert.equal(element('plan').disabled, true);
    assert.equal(commands.length, 1);
});

test('changing a mask while its confirmation is open invalidates the draft', () => {
    const {element, commands, reply} = openAreas();
    element('plan').handlers.click({detail: 0});
    element('write').click();
    reply({...areaState, areaRevision: 'new', statusMode: 'areas', status: 'areas_loaded'});
    assert.equal(element('areaDialog').open, false);
    assert.equal(element('write').disabled, true);
    assert.equal(commands.length, 0);
});

test('overlapping masks show distinct symbols without altering the selected mask', () => {
    const mask = '8' + '0'.repeat(79);
    const areas = {entry_exit_mask_hex: mask, interference_mask_hex: mask, edge_mask_hex: mask};
    const {element, symbols, commands, clips} = openAreas({...areaState, areas});
    assert.deepEqual(symbols.map(item => item[0]), ['↔']);
    element('areaOverlay').checked = true;
    element('areaOverlay').handlers.change();
    assert.deepEqual(symbols.map(item => item[0]), ['↔', '●', '×']);
    assert.equal(new Set(symbols.map(item => item.slice(1).join(','))).size, 3);
    assert.equal(clips.length, 0);
    element('area1').click();
    element('clearArea').click();
    assert.deepEqual(symbols.map(item => item[0]), ['↔', '×']);
    element('undo').click();
    assert.equal(element('write').disabled, true);
    assert.deepEqual(symbols.map(item => item[0]), ['↔', '●', '×']);
    assert.equal(commands.length, 0);
});

test('area write waits for its own result, checks the mask and keeps the existing native zone', () => {
    const {element, reply, commands} = openAreas();
    element('area1').click();
    element('plan').handlers.click({detail: 0});
    element('write').click();
    element('confirmArea').click();
    const [action, edit] = commands.pop();
    assert.equal(action, 'WriteArea');
    assert.equal(edit.area, 'interference_mask_hex');
    assert.equal(edit.mask_hex, '408' + '0'.repeat(77));
    reply({...areaState, statusMode: 'areas', status: 'areas_loaded'});
    assert.equal(element('discard').disabled, true);
    reply({...areaState, statusMode: 'areas', status: 'area_saved', areaRevision: 'a2',
        areas: {...areaState.areas, interference_mask_hex: edit.mask_hex}});
    assert.equal(element('zoneMode').disabled, false);
    assert.match(element('status').textContent, /verified/);
    element('zoneMode').value = 'native';
    element('zoneMode').handlers.change();
    assert.equal(element('enabled').checked, true);
    assert.equal(element('write').disabled, true);
    assert.equal(element('remove').disabled, false);
    assert.equal(commands.length, 0);
});

function reviewRestore(nameOnly = false) {
    const editor = openEditor();
    const {openBackups, element, commands, reply, zone} = editor;
    openBackups([{valid: true, id: 'one', digest: 'exact', created: '2026-01-01T10:00:00Z', count: 2}]);
    const radio = element('backupList').children[0].children[0];
    radio.checked = true;
    radio.handlers.change();
    element('compareBackup').click();
    const saved = {...zone, label: 'Desk'};
    const rows = [{zone_id: 1, saved, current: zone, changes: ['label']}];
    if (!nameOnly) rows.push({zone_id: 2, saved: {...saved, zone_id: 2, label: ''}, localLabel: 'Keep', current: null, changes: ['missing']});
    reply({requestId: commands.pop()[1].requestId, statusMode: 'backups', status: 'comparison_ready', comparison: {
        token: 'selection', rows, mountingChanges: nameOnly ? [] : ['direction'], mountingUnknown: [], foreign: !nameOnly,
        sourceIEEE: 'abc', targetIEEE: 'def', created: '2026-01-01T10:00:00Z', checked: '2026-01-02T10:00:00Z'
    }});
    assert.equal(element('reviewRestore').disabled, true);
    element('selectChanged').click();
    element('reviewRestore').click();
    assert.equal(element('restoreReview').hidden, false);
    return editor;
}

test('restore requires separate confirmations, supports cancellation and excludes deselected labels', () => {
    const {element, commands, reply} = reviewRestore();
    assert.match(element('restoreWarning').textContent, /abc → def/);
    assert.match(element('restoreSummary').textContent, /Zones 1, 2/);
    assert.match(element('restoreSummary').textContent, /Names to change · 2/);
    assert.match(element('restoreSummary').textContent, /Zone 2 · Keep → —/);
    element('cancelRestore').click();
    assert.equal(element('comparison').hidden, false);
    assert.equal(commands.length, 0);
    element('reviewRestore').click();
    const confirm = element('confirmRestore');
    assert.equal(confirm.disabled, true);
    element('restoreForeign').checked = true;
    element('restoreForeign').handlers.change();
    assert.equal(confirm.disabled, true);
    element('restoreMounting').checked = true;
    element('restoreMounting').handlers.change();
    assert.equal(confirm.disabled, false);
    element('restoreLabels').checked = false;
    element('restoreLabels').handlers.change();
    assert.match(element('restoreSummary').textContent, /^Zones 2\n/);
    assert.doesNotMatch(element('restoreSummary').textContent, /Keep/);
    confirm.click();
    confirm.click();
    assert.equal(commands.length, 1);
    const [action, fields] = commands.pop();
    assert.equal(action, 'RestoreNativeZones');
    assert.deepEqual(fields, {scope: 'device', requestId: fields.requestId, token: 'selection', zones: [2],
        labels: false, confirmed: true, confirmForeign: true, confirmMounting: true});
    const packet = {statusMode: 'backups', requestId: fields.requestId, status: 'restore_progress'};
    reply({...packet, requestId: 'old', phase: 'preflight', zones: {2: 'waiting'}});
    assert.equal(element('restoreReport').hidden, true);
    reply({...packet, phase: 'preflight', zones: {2: 'waiting'}});
    assert.equal(element('restoreReport').hidden, false);
    assert.equal(element('closeBackup').disabled, true);
    reply({...packet, phase: 'checking', zones: {2: 'checking'}});
    assert.equal(element('restoreProgress').value, 0);
    assert.match(element('restoreResult').textContent, /Checking the full zone list/);
    reply({...packet, status: 'restore_finished', phase: 'done', zones: {2: 'restored'}});
    assert.equal(element('closeBackup').disabled, false);
    assert.equal(element('restoreProgress').value, 1);
    element('compareAfterRestore').click();
    assert.equal(commands[0][0], 'CompareNativeZoneBackup');
});

test('restore reports partial success and never retries after a missing confirmation', () => {
    const {element, commands, reply} = reviewRestore();
    for (const id of ['restoreForeign', 'restoreMounting']) {
        element(id).checked = true;
        element(id).handlers.change();
    }
    element('confirmRestore').click();
    const requestId = commands.pop()[1].requestId;
    reply({requestId, statusMode: 'backups', status: 'restore_finished', phase: 'stopped',
        error: 'unconfirmed', zones: {1: 'restored', 2: 'unverified'}});
    assert.equal(element('restoreProgress').value, 1);
    assert.equal(element('restoreProgress').max, 2);
    assert.match(element('restoreResult').textContent, /15 seconds/);
    assert.match(element('restoreSteps').children[1].textContent, /Not confirmed/);
    assert.equal(commands.length, 0);
});

test('restore blocks empty name-only selections and handles lost progress updates', () => {
    const {element, commands, expire} = reviewRestore(true);
    element('restoreLabels').checked = false;
    element('restoreLabels').handlers.change();
    assert.equal(element('confirmRestore').disabled, true);
    element('restoreLabels').checked = true;
    element('restoreLabels').handlers.change();
    element('confirmRestore').click();
    assert.equal(commands.length, 1);
    expire();
    assert.deepEqual(commands[1], ['GetNativeRestoreStatus', {scope: 'device', requestId: commands[0][1].requestId}]);
    expire();
    assert.match(element('backupFileStatus').textContent, /may still be running/);
    assert.equal(element('closeBackup').disabled, false);
    assert.equal(element('restoreReview').hidden, true);
});


test('restore recovers the last report without repeating a write after losing progress updates', () => {
    const {element, commands, reply, expire} = reviewRestore(true);
    element('confirmRestore').click();
    const requestId = commands[0][1].requestId;
    const packet = {requestId, statusMode: 'backups'};
    reply({...packet, status: 'restore_progress', phase: 'preflight', zones: {1: 'waiting'}});
    expire();
    assert.deepEqual(commands.map(([action]) => action), ['RestoreNativeZones', 'GetNativeRestoreStatus']);
    reply({...packet, status: 'restore_finished', phase: 'stopped', error: 'label_failed', zones: {1: 'label_failed'}});
    assert.match(element('restoreSteps').children[0].textContent, /Name not verified/);
    assert.match(element('restoreResult').textContent, /local name/);
    assert.equal(element('restoreProgress').value, 0);
    assert.equal(element('closeBackup').disabled, false);
    reply({...packet, status: 'restore_progress', phase: 'preflight', zones: {1: 'waiting'}});
    assert.equal(element('closeBackup').disabled, false);
});

test('comparison shows only the requested mask and never selects sensor-only or identical rows', () => {
    const {openBackups, element, commands, reply, zone} = openEditor();
    const saved = {...zone, label: '<b>Desk</b>'};
    openBackups([{valid: true, id: 'one', digest: 'exact', created: '2026-01-01T10:00:00Z', count: 3}]);
    assert.equal(element('compareBackup').disabled, true);
    const radio = element('backupList').children[0].children[0];
    radio.checked = true;
    radio.handlers.change();
    element('compareBackup').click();
    const [action, fields] = commands[0];
    assert.equal(action, 'CompareNativeZoneBackup');
    assert.deepEqual(fields, {scope: 'device', id: 'one', digest: 'exact', requestId: fields.requestId});
    const data = {requestId: fields.requestId, statusMode: 'backups'};
    reply({...data, status: 'comparison_pending'});
    assert.equal(element('compareBackup').disabled, true);
    const ready = {...data, status: 'comparison_ready', comparison: {
        rows: [
            {zone_id: 1, saved, current: {...zone, mask_hex: '40' + '00'.repeat(39)}, changes: ['mask', 'label']},
            {zone_id: 2, saved, current: null, changes: ['missing']},
            {zone_id: 3, saved: null, current: zone, changes: ['sensor_only']},
            {zone_id: 4, saved, current: saved, changes: []}
        ],
        mountingChanges: ['direction'], mountingUnknown: ['height'], foreign: true,
        created: '2026-01-01T10:00:00Z', checked: '2026-01-02T10:00:00Z'
    }};
    reply({...ready, requestId: 'other'});
    assert.equal(element('comparison').hidden, true);
    reply(ready);
    assert.equal(element('comparison').hidden, false);
    assert.match(element('comparisonWarning').textContent, /another FP400[\s\S]*Direction/);
    assert.match(element('comparisonZone').textContent, /<b>Desk<\/b>/);
    const rows = element('comparisonRows').children;
    const flags = () => Array.from(rows, tr => tr.children[0].children[0].children[0].checked);
    const cells = () => element('comparisonGrid').children;
    assert.equal(cells().length, 320);
    assert.equal(cells()[319].dataset.cell, 'added');
    assert.equal(cells()[318].dataset.cell, 'removed');
    assert.deepEqual(flags(), [false, false, false, false]);
    element('selectMissing').click();
    assert.deepEqual(flags(), [false, true, false, false]);
    element('selectChanged').click();
    assert.deepEqual(flags(), [true, true, false, false]);
    rows[2].children[3].children[0].click();
    assert.equal(cells()[319].dataset.cell, 'kept');
    element('clearComparison').click();
    assert.deepEqual(flags(), [false, false, false, false]);
    assert.equal(commands.length, 1);
    element('selectChanged').click();
    element('repeatComparison').click();
    assert.equal(element('comparison').hidden, true);
    reply(ready);
    assert.equal(element('comparison').hidden, true);
    reply({...ready, requestId: commands[1][1].requestId});
    assert.match(element('comparisonCount').textContent, /0$/);
    element('backToBackups').click();
    assert.equal(element('backupLibrary').hidden, false);
    assert.equal(commands.length, 2);
});

test('comparison timeout, changed file and empty comparisons never show old rows', () => {
    const {openBackups, element, commands, reply, expire} = openEditor();
    openBackups([{valid: true, id: 'one', digest: 'a', created: '2026-01-01T10:00:00Z', count: 0}]);
    const radio = element('backupList').children[0].children[0];
    radio.checked = true;
    radio.handlers.change();
    element('compareBackup').click();
    expire();
    assert.match(element('backupFileStatus').textContent, /No direct response/);
    element('compareBackup').click();
    reply({statusMode: 'backups', status: 'comparison_ready', requestId: commands.at(-1)[1].requestId,
        comparison: {rows: [], mountingChanges: [], mountingUnknown: []}});
    assert.equal(element('comparisonLayout').hidden, true);
    assert.match(element('comparisonSummary').textContent, /empty/);
    element('repeatComparison').click();
    reply({statusMode: 'backups', status: 'backup_changed', requestId: commands.at(-1)[1].requestId});
    assert.equal(element('comparison').hidden, true);
    assert.equal(commands.at(-1)[0], 'ListNativeZoneBackups');
});

test('backup selection, cancellation and deletion bind confirmation to one unchanged file', () => {
    const {openBackups, element, commands, reply} = openEditor();
    const row = {valid: true, id: 'one', digest: 'exact', created: '2026-01-01T10:00:00Z', comment: '<b>Item</b>', count: 2};
    openBackups([row]);
    assert.equal(element('deleteBackup').disabled, true);
    const radio = element('backupList').children[0].children[0];
    radio.checked = true;
    radio.handlers.change();
    element('deleteBackup').click();
    assert.match(element('deleteSummary').textContent, /<b>Item<\/b>/);
    element('cancelBackupReview').click();
    assert.equal(commands.length, 0);
    element('deleteBackup').click();
    element('confirmDeleteBackup').click();
    element('confirmDeleteBackup').click();
    assert.equal(commands.length, 1);
    const [action, fields] = commands[0];
    assert.equal(action, 'DeleteNativeZoneBackup');
    assert.deepEqual(fields, {scope: 'device', id: 'one', digest: 'exact', requestId: fields.requestId, confirmed: true});
    reply({statusMode: 'backups', status: 'backup_deleted', requestId: 'another-tile'});
    assert.equal(commands.length, 1);
    reply({statusMode: 'backups', status: 'backup_deleted', requestId: fields.requestId});
    assert.equal(commands[1][0], 'ListNativeZoneBackups');
});

test('backup import previews a bounded file and needs separate approvals for a different device and an empty list', async () => {
    const {openBackups, element, commands, reply} = openEditor();
    openBackups();
    const file = element('backupFile');
    file.files = [{size: 32769}];
    await file.handlers.change();
    assert.equal(commands.length, 0);
    assert.match(element('backupFileStatus').textContent, /32 KiB/);
    file.files = [{size: 2, arrayBuffer: async () => Buffer.from('{}')}];
    await file.handlers.change();
    assert.equal(commands[0][0], 'PreviewNativeZoneImport');
    assert.equal(commands[0][1].content, '{}');
    reply({statusMode: 'backups', status: 'import_ready', requestId: commands[0][1].requestId,
        preview: {token: 't', device: {name: 'Old', ieee: 'other'}, zones: [], foreign: true, created: '2026-01-01T10:00:00Z'}});
    assert.equal(element('confirmImportBackup').disabled, true);
    element('confirmForeign').checked = true;
    element('confirmForeign').handlers.change();
    assert.equal(element('confirmImportBackup').disabled, true);
    element('confirmEmptyImport').checked = true;
    element('confirmEmptyImport').handlers.change();
    element('confirmImportBackup').click();
    assert.equal(commands[1][0], 'ImportNativeZoneBackup');
    assert.deepEqual(commands[1][1], {scope: 'device', requestId: commands[1][1].requestId,
        token: 't', confirmForeign: true, confirmEmpty: true});
});

test('backup export ignores responses for another request and releases the dialog on timeout', () => {
    const {openBackups, element, commands, reply, expire} = openEditor();
    openBackups([{id: 'one', valid: true, digest: 'abc', count: 0, created: '2026-01-01T10:00:00Z'}]);
    const radio = element('backupList').children[0].children[0];
    radio.checked = true;
    radio.handlers.change();
    element('exportBackup').click();
    assert.equal(commands[0][0], 'ExportNativeZoneBackup');
    reply({statusMode: 'backups', requestId: 'foreign', status: 'export_ready', content: '{}'});
    assert.equal(element('exportBackup').disabled, true);
    expire();
    assert.equal(element('exportBackup').disabled, false);
    assert.match(element('backupFileStatus').textContent, /Refresh the list/);
});

test('native backups require a direct preview and send only the confirmation and comment', () => {
    const {element, commands, reply, zone, openBackups} = openEditor();
    openBackups();
    assert.equal(element('backupDialog').open, true);
    assert.equal(commands.length, 0);
    element('startBackup').click();
    assert.equal(commands[0][0], 'PreviewNativeZoneBackup');
    reply({pending: true});
    assert.equal(element('saveBackup').disabled, true);
    reply({status: 'backup_ready', zones: [], backup: {token: 'a', zones: [{...zone, label: '<b>Desk</b>'}]}});
    assert.match(element('backupZones').children[0].textContent, /<b>Desk<\/b>.*Active/);
    element('backupComment').value = 'Before update';
    element('saveBackup').click();
    element('saveBackup').click();
    assert.deepEqual(commands.slice(1), [['SaveNativeZoneBackup', {scope: 'device', token: 'a', comment: 'Before update', confirmEmpty: false}]]);
    reply({status: 'backup_saved'});
    assert.match(element('backupStatus').textContent, /saved/);
    assert.equal(element('saveBackup').disabled, true);
    assert.equal(openEditor({zones: []}).element('backups').hidden, true);
});

test('backup dialog protects drafts, handles timeouts and requires explicit approval for no zones', () => {
    const {element, commands, reply, expire, openBackups} = openEditor();
    element('label').value = 'Draft';
    element('label').handlers.input();
    openBackups();
    assert.equal(element('startBackup').disabled, true);
    assert.match(element('backupStatus').textContent, /draft/);
    element('closeBackup').click();
    assert.equal(element('label').value, 'Draft');
    element('discard').click();
    openBackups();
    element('startBackup').click();
    reply({pending: true});
    expire();
    assert.match(element('backupStatus').textContent, /Extension/);
    element('startBackup').click();
    reply({status: 'backup_ready', backup: {token: 'b', zones: []}});
    assert.equal(element('confirmEmptyField').hidden, false);
    assert.equal(element('saveBackup').disabled, true);
    element('confirmEmpty').checked = true;
    element('confirmEmpty').handlers.change();
    element('saveBackup').click();
    assert.equal(commands.at(-1)[1].confirmEmpty, true);
    reply({status: 'backup_failed'});
    assert.equal(element('saveBackup').disabled, false);
    element('closeBackup').click();
    openBackups();
    assert.equal(element('saveBackup').disabled, true);
});

for (const missingReply of [true, false]) {
    test(missingReply ? 'a missing final reply releases the native editor at its timeout'
        : 'a server timeout allows reading despite the unsaved native draft', () => {
        const editor = openEditor();
        const {element, commands, zone} = editor;
        element('enabled').checked = false;
        element('enabled').handlers.change();
        element('write').click();
        assert.deepEqual(commands.map(([action]) => action), ['WriteNativeZone']);
        assert.equal(commands[0][1].enabled, false);

        editor.reply({pending: true});
        assert.equal(element('read').disabled, true, 'Protect the write while confirmation is pending');
        if (missingReply) {
            editor.expire();
            editor.reply({pending: true});
        } else {
            editor.reply({status: 'unconfirmed', revision: null});
        }
        assert.match(element('status').textContent, /Read the zones again/);
        assert.equal(element('read').disabled, false);
        assert.equal(element('write').disabled, true);

        element('read').click();
        assert.deepEqual(commands.map(([action]) => action), ['WriteNativeZone', 'ReadNativeZones']);
        editor.reply({status: 'reported', revision: 'r2', zones: [{...zone, enabled: false}]});
        assert.equal(element('enabled').disabled, false);
        assert.equal(element('enabled').checked, false);
        assert.equal(element('discard').disabled, true, 'A matching report resolves the draft');
    });
}

test('a free native zone offers activation only after drawing an area', () => {
    const {element, commands} = openEditor();
    const zoneButtons = element('zones').children;
    zoneButtons[1].click();
    assert.equal(element('enabled').disabled, true);
    assert.equal(element('zoneEnabledField').hidden, true);
    assert.equal(element('discard').disabled, true);
    assert.equal(zoneButtons[0].disabled, false);

    element('plan').handlers.click({detail: 0});
    assert.equal(element('zoneEnabledField').hidden, false);
    assert.equal(element('enabled').disabled, false);
    element('enabled').checked = false;
    element('enabled').handlers.change();
    element('undo').click();
    assert.equal(element('enabled').checked, true);
    assert.equal(element('discard').disabled, true);
    assert.equal(zoneButtons[0].disabled, false);

    element('plan').handlers.click({detail: 0});
    element('label').value = 'Dusche';
    element('label').handlers.input();
    element('enabled').checked = false;
    element('enabled').handlers.change();
    element('undo').click();
    assert.equal(element('label').value, 'Dusche');
    assert.equal(element('write').disabled, true);

    element('plan').handlers.click({detail: 0});
    element('enabled').checked = false;
    element('enabled').handlers.change();
    element('write').click();
    assert.equal(commands[0][0], 'WriteNativeZone');
    assert.equal(commands[0][1].zone_id, 2);
    assert.equal(commands[0][1].enabled, false);
    assert.equal(commands[0][1].label, 'Dusche');
});

test('rereading an old native zone after a timeout preserves the draft for a retry', () => {
    const {element, commands, reply, zone} = openEditor();
    element('label').value = 'Dusche';
    element('enabled').checked = false;
    element('plan').handlers.click({detail: 0});
    element('write').click();
    const originalWrite = commands[0][1];
    assert.notEqual(originalWrite.mask_hex, zone.mask_hex);
    assert.equal(originalWrite.enabled, false);
    assert.equal(originalWrite.label, 'Dusche');

    reply({status: 'unconfirmed', revision: null});
    element('read').click();
    reply({status: 'unconfirmed', revision: null});
    assert.equal(element('read').disabled, false);
    assert.equal(element('write').disabled, true);
    assert.equal(element('label').value, 'Dusche');

    element('read').click();
    reply({status: 'reported', revision: 'r2', zones: [zone, {...zone, zone_id: 2}]});
    assert.deepEqual(commands.map(([action]) => action), ['WriteNativeZone', 'ReadNativeZones', 'ReadNativeZones']);
    assert.equal(element('label').value, 'Dusche');
    assert.equal(element('enabled').checked, false);
    assert.equal(element('undo').disabled, false);
    assert.equal(element('write').disabled, false);

    element('write').click();
    assert.deepEqual(commands[3], ['WriteNativeZone', {...originalWrite, revision: 'r2'}]);
    reply({status: 'reported', revision: 'r3', labels: {1: 'Dusche'},
        zones: [{...zone, mask_hex: originalWrite.mask_hex, enabled: false}]});
    assert.equal(element('discard').disabled, true);
});

test('software polls redraw for occupancy and count changes even with the same revision', () => {
    const software = {revision: 's1', zones: [{
        zone_id: 1, rectangle: {x_min: 0, x_max: 50, y_min: 100, y_max: 150}, occupancy: false, count: 0
    }]};
    const {element, reply} = openEditor(software);
    let renders = 0;
    Object.defineProperty(element('device'), 'textContent', {set() { ++renders; }});
    const poll = fields => reply({statusMode: 'software_poll', software: {
        ...software, zones: [{...software.zones[0], ...fields}]
    }});
    poll({});
    assert.equal(renders, 0);
    poll({occupancy: true});
    poll({occupancy: true, count: 2});
    poll({occupancy: true, count: 2});
    assert.equal(renders, 2);
});

test('software-zone removal lists references in the tile before confirmation', () => {
    const software = {revision: 's1', zones: [1, 2].map(zone_id => ({
        zone_id, rectangle: {x_min: 0, x_max: 50, y_min: 100, y_max: 150}
    }))};
    const {element, commands, reply} = openEditor(software);
    const target = {scope: 'device', zone_id: 1, revision: 's1'};
    const report = {statusMode: 'software_removal_preview', softwareRemoval: {zone: 1, last: 2, references: [
        {zone: 2, field: 'count', id: 43210, path: 'Bathroom\\Light', type: 'flow', use: 'condition', line: null}
    ]}};

    element('remove').click();
    assert.deepEqual(commands, [['PreviewSoftwareZoneRemoval', target]]);
    assert.equal(element('remove').disabled, true);
    reply(report);
    assert.equal(element('softwareRemoval').open, true);
    assert.equal(element('removalMove').textContent, 'Zone 2 becomes zone 1.');
    assert.equal(element('removalSummary').textContent, 'One reference found.');
    assert.equal(element('removalReferences').children[0].children[0].textContent, 'Bathroom\\Light');
    assert.equal(element('removalReferences').children[0].children[1].textContent, 'Flow script · #43210 · Condition · Zone 2 · Target count');
    element('cancelSoftwareRemoval').click();
    assert.equal(element('softwareRemoval').open, false);
    assert.equal(commands.length, 1);

    element('remove').click();
    reply(report);
    element('confirmSoftwareRemoval').click();
    assert.deepEqual(commands.slice(1), [
        ['PreviewSoftwareZoneRemoval', target],
        ['RemoveSoftwareZone', {...target, confirm_shift: true}]
    ]);
});

test('preview of the last software zone shows an empty search without a renumbering notice', () => {
    const software = {revision: 's1', zones: [{zone_id: 1, rectangle: {x_min: 0, x_max: 50, y_min: 100, y_max: 150}}]};
    const {element, reply} = openEditor(software);
    element('remove').click();
    reply({statusMode: 'software_removal_preview', softwareRemoval: {zone: 1, last: 1, references: []}});
    assert.equal(element('softwareRemoval').open, true);
    assert.equal(element('removalMove').hidden, true);
    assert.equal(element('removalSummary').textContent, 'No direct references found.');
});

test('an extended backup cannot silently fall back to a zone-only snapshot', () => {
    const {openBackups, element, reply, zone} = openEditor(null, areaState);
    openBackups();
    element('backupAreas').checked = true;
    element('startBackup').click();
    reply({status: 'backup_ready', backup: {token: 't', zones: [zone]}});
    assert.equal(element('saveBackup').disabled, true);
    assert.match(element('backupStatus').textContent, /6\.19/);
});

test('area backup preview is opt-in and separate from the legacy zone list', () => {
    const {openBackups, element, commands, reply, zone} = openEditor(null, areaState);
    openBackups();
    assert.equal(element('backupAreasField').hidden, false);
    assert.equal(element('backupAreas').checked, false);
    element('backupAreas').checked = true;
    element('startBackup').click();
    assert.equal(commands[0][0], 'PreviewNativeZoneBackup');
    assert.equal(commands[0][1].areas, true);
    reply({status: 'backup_ready', backup: {token: 't', version: 2, zones: [zone], areas: areaState.areas}});
    const items = element('backupZones').children;
    assert.equal(items.length, 4);
    assert.match(items.find(item => item.textContent.startsWith('Excluded boundary')).textContent, /cells/);
    element('closeBackup').click();
    openBackups();
    element('startBackup').click();
    assert.equal('areas' in commands.at(-1)[1], false);
});

test('reviewing a fully marked boundary warns that no cells would be monitored', () => {
    const {openBackups, element, commands, reply} = openEditor(null, areaState);
    const created = '2026-01-01T10:00:00Z';
    openBackups([{valid: true, version: 2, id: 'one', digest: 'exact', created, count: 0}]);
    const radio = element('backupList').children[0].children[0];
    radio.checked = true;
    radio.handlers.change();
    element('compareBackup').click();
    reply({requestId: commands.pop()[1].requestId, statusMode: 'backups', status: 'comparison_ready', comparison: {
        token: 'selection', created, checked: created, mountingChanges: [], mountingUnknown: [], rows: [
            {zone_id: 'edge_mask_hex', saved: {mask_hex: 'f'.repeat(80)}, current: {mask_hex: '0'.repeat(80)}, changes: ['mask']}
        ]
    }});
    const check = element('comparisonRows').children[0].children[0].children[0].children[0];
    check.checked = true;
    check.handlers.change();
    element('reviewRestore').click();
    assert.match(element('restoreWarning').textContent, /entire grid/);
    assert.equal(element('restoreWarning').hidden, false);
});

test('area comparison keeps masks out of bulk selection and confirms clearing separately', () => {
    const {openBackups, element, commands, reply, zone} = openEditor(null, areaState);
    const created = '2026-01-01T10:00:00Z';
    openBackups([{valid: true, version: 2, id: 'one', digest: 'exact', created, count: 1}]);
    const [radio, caption] = element('backupList').children[0].children;
    assert.match(caption.textContent, /three area masks/);
    radio.checked = true;
    radio.handlers.change();
    element('compareBackup').click();
    const empty = {mask_hex: '0'.repeat(80)};
    const one = {mask_hex: zone.mask_hex};
    reply({requestId: commands.pop()[1].requestId, statusMode: 'backups', status: 'comparison_ready', comparison: {
        token: 'selection', created, checked: created, mountingChanges: [], mountingUnknown: [], rows: [
            {zone_id: 1, saved: zone, current: null, changes: ['missing']},
            {zone_id: 'edge_mask_hex', saved: empty, current: one, changes: ['mask']},
            {zone_id: 'entry_exit_mask_hex', saved: one, current: empty, changes: ['mask']},
            {zone_id: 'interference_mask_hex', saved: empty, current: empty, changes: []}
        ]
    }});
    const rows = element('comparisonRows').children;
    const checks = rows.map(row => row.children[0].children[0].children[0]);
    element('selectChanged').click();
    assert.deepEqual(Array.from(checks, box => box.checked), [true, false, false, false]);
    assert.equal(checks[3].disabled, true);
    element('clearComparison').click();
    rows[1].children[3].children[0].click();
    assert.equal(element('comparisonGrid').children[319].dataset.cell, 'removed');
    assert.match(element('comparisonZone').textContent, /Excluded boundary/);
    assert.doesNotMatch(rows[1].children[1].textContent, /Inactive/);
    checks[1].checked = true;
    checks[1].handlers.change();
    element('reviewRestore').click();
    assert.equal(element('restoreLabelsField').hidden, true);
    assert.match(element('restoreSummary').textContent, /Clear mask/);
    assert.equal(element('confirmRestore').disabled, true);
    element('restoreClearAreas').checked = true;
    element('restoreClearAreas').handlers.change();
    element('confirmRestore').click();
    const [action, fields] = commands.pop();
    assert.equal(action, 'RestoreNativeZones');
    assert.deepEqual(fields.zones, ['edge_mask_hex']);
    assert.equal(fields.confirmClearAreas, true);
    assert.equal(fields.labels, false);
    reply({requestId: fields.requestId, statusMode: 'backups', status: 'restore_finished',
        phase: 'done', zones: {edge_mask_hex: 'restored'}});
    assert.match(element('restoreSteps').children[0].textContent, /Excluded boundary/);
    assert.match(element('restoreResult').textContent, /area masks verified/);
});

test('import preview shows empty masks and never treats them as missing data', async () => {
    const {openBackups, element, commands, reply} = openEditor(null, areaState);
    openBackups();
    const file = element('backupFile');
    file.files = [{size: 2, arrayBuffer: async () => Buffer.from('{}')}];
    await file.handlers.change();
    reply({statusMode: 'backups', status: 'import_ready', requestId: commands[0][1].requestId,
        preview: {token: 't', device: {name: 'Old', ieee: 'other'}, zones: [], version: 2, areas: areaState.areas,
            foreign: true, created: '2026-01-01T10:00:00Z'}});
    assert.match(element('importSummary').textContent, /three area masks/);
    assert.equal(element('importZones').children.length, 3);
    assert.match(element('importZones').children[0].textContent, /Entry and exit · 0 cells/);
    assert.equal(element('confirmImportBackup').disabled, true);
    assert.equal(commands.length, 1);
});

test('mixed restore preserves both ID types and shows moved cells even for equal counts', () => {
    const {openBackups, element, commands, reply, zone} = openEditor(null, areaState);
    const created = '2026-01-01T10:00:00Z';
    openBackups([{valid: true, version: 2, id: 'one', digest: 'exact', created, count: 1}]);
    const radio = element('backupList').children[0].children[0];
    radio.checked = true;
    radio.handlers.change();
    element('compareBackup').click();
    reply({requestId: commands.pop()[1].requestId, statusMode: 'backups', status: 'comparison_ready', comparison: {
        token: 'selection', created, checked: created, mountingChanges: [], mountingUnknown: [], rows: [
            {zone_id: 1, saved: {...zone, label: 'Desk'}, current: zone, changes: ['label']},
            {zone_id: 'edge_mask_hex', saved: {mask_hex: '4' + '0'.repeat(79)}, current: {mask_hex: zone.mask_hex}, changes: ['mask']}
        ]
    }});
    const edge = element('comparisonRows').children[1].children[0].children[0].children[0];
    edge.checked = true;
    edge.handlers.change();
    element('selectChanged').click();
    element('reviewRestore').click();
    assert.equal(element('restoreClearField').hidden, true);
    assert.match(element('restoreSummary').textContent, /Names to change · 1/);
    assert.match(element('restoreSummary').textContent, /Excluded boundary · Mask changed · \+1 \/ −1/);
    element('confirmRestore').click();
    const [, fields] = commands.pop();
    assert.deepEqual(fields.zones, [1, 'edge_mask_hex']);
    assert.equal('confirmClearAreas' in fields, false);
    reply({requestId: fields.requestId, statusMode: 'backups', status: 'restore_finished',
        phase: 'stopped', error: 'area_changed', zones: {1: 'restored', edge_mask_hex: 'unverified'}});
    assert.equal(element('restoreProgress').value, 1);
    assert.equal(element('restoreProgress').max, 2);
    assert.match(element('restoreResult').textContent, /area masks changed/);
    assert.match(element('restoreSteps').children[1].textContent, /Excluded boundary · Not confirmed/);
});

test('area comparison timeout names the required extension and does not retry', () => {
    const {openBackups, element, commands, expire} = openEditor(null, areaState);
    openBackups([{valid: true, version: 2, id: 'one', digest: 'exact', created: '2026-01-01T10:00:00Z', count: 0}]);
    const radio = element('backupList').children[0].children[0];
    radio.checked = true;
    radio.handlers.change();
    element('compareBackup').click();
    expire();
    assert.match(element('backupFileStatus').textContent, /Extension 6\.19/);
    assert.equal(commands.length, 1);
    assert.equal(element('comparison').hidden, true);
});
