const test = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const {runInNewContext} = require('node:vm');

const source = ['grid.js', 'editor.js'].map(file =>
    readFileSync(join(__dirname, '../FP400ZoneEditor', file), 'utf8')).join('\n');

function openEditor(software = null) {
    const zone = {zone_id: 1, mask_hex: '80' + '00'.repeat(39), enabled: true};
    const state = {
        scope: 'device', media: 0, native: software === null, software, revision: 'r1',
        pending: false, labels: {}, mounting: {}, zones: [zone]
    };
    const elements = new Map();
    const commands = [];
    let responseTimeout;
    const canvasContext = new Proxy({
        getTransform: () => ({transformPoint: point => point}),
        measureText: text => ({width: text.length})
    }, {get: (target, key) => target[key] ?? (() => {})});
    const makeElement = () => ({
        handlers: {}, dataset: {}, style: {setProperty() {}}, value: '', textContent: '',
        disabled: false, checked: false, width: 480, height: 600, clientWidth: 480, clientHeight: 600,
        append(...children) { this.children = (this.children ?? []).concat(children); },
        replaceChildren(...children) { this.children = children; },
        setAttribute() {}, closest() { return this; },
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
        setInterval() {}
    };
    sandbox.window = sandbox;
    runInNewContext(source, sandbox);

    return {
        element, commands, zone,
        reply: fields => sandbox.handleMessage({...state, ...fields}),
        expire: () => responseTimeout()
    };
}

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
